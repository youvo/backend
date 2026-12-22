<?php

namespace Drupal\lettermint\Service;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Routing\RequestContext;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\StringTranslation\TranslationManager;
use Drupal\Core\Theme\ActiveTheme;
use Drupal\Core\Theme\ThemeInitializationInterface;
use Drupal\Core\Theme\ThemeManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Runs mail rendering in the site's default theme and a given language.
 *
 * A mail rendered in cron would otherwise get the theme and the language of
 * whatever process runs cron: the admin theme after an admin page with
 * automated_cron, the language of the request that triggered it. Inside run()
 * the templates come from the default front-end theme, and template strings
 * and config translations follow the language.
 *
 * URLs and content translations don't follow it: callers pass the language
 * to them, as a "language" URL option and to getTranslationFromContext().
 * The negotiated language is not changed, so the rendered elements must not
 * carry #cache keys: they would be cached under the process's language.
 *
 * The site's URL is a context of its own, see withBaseUrl(): cron has no
 * request of the site, so the caller passes the base URL the mail belongs
 * to, taken from the request of the editor or the subscriber.
 */
class MailRenderContext {

  /**
   * The host of a process without a request of the site: Drush's default.
   */
  const string FALLBACK_HOST = 'default';

  /**
   * Whether a mail was rendered with a fallback host in this process.
   */
  protected bool $fallbackLogged = FALSE;

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected LanguageManagerInterface $languageManager,
    protected LoggerInterface $logger,
    protected RequestContext $requestContext,
    protected RequestStack $requestStack,
    protected ThemeInitializationInterface $themeInitialization,
    protected ThemeManagerInterface $themeManager,
    protected TranslationInterface $translation,
  ) {}

  /**
   * Runs a callback with the URLs of a base URL, then restores the request.
   *
   * Absolute URLs come from the router's request context (routed URLs) and
   * from the current request (unrouted ones such as base: URIs). For the
   * callback, a request of the base URL is the current one and the request
   * context follows it; the session stays the one of the process. Calls
   * nest: a NULL base URL leaves the current one, and so does the base URL
   * of the current request.
   *
   * Without a base URL, a process with Drush's fallback host "default" logs
   * one warning: its mails would link to that host. Public
   * file URLs don't follow the base URL; core's file_public_base_url setting
   * sets theirs. URL language negotiation by domain sets its own base URL.
   *
   * @param string|null $base_url
   *   The scheme, host, port and base path, such as https://example.com/sub,
   *   or NULL for the current request's.
   * @param \Closure(): T $callback
   *   The callback.
   *
   * @return T
   *   The callback's result.
   *
   * @template T
   */
  public function withBaseUrl(?string $base_url, \Closure $callback): mixed {

    $previous = $this->requestStack->getCurrentRequest();
    if ($base_url === NULL || !static::isValidBaseUrl($base_url)) {
      $this->logFallbackHost($previous);
      return $callback();
    }
    $base_url = rtrim($base_url, '/');
    if ($previous !== NULL && static::baseUrlOf($previous) === $base_url) {
      return $callback();
    }

    $base_path = (string) parse_url($base_url, PHP_URL_PATH);
    $request = Request::create($base_url . '/', 'GET', [], [], [], [
      'SCRIPT_NAME' => $base_path . '/index.php',
      'SCRIPT_FILENAME' => 'index.php',
    ]);
    if ($previous?->hasSession()) {
      $request->setSession($previous->getSession());
    }
    $context = clone $this->requestContext;
    $this->requestStack->push($request);
    try {
      // Reading the host throws for one outside trusted_host_patterns.
      $this->requestContext->fromRequest($request);
      return $callback();
    }
    finally {
      $this->requestStack->pop();
      $this->restoreRequestContext($context);
    }
  }

  /**
   * Gets the base URL of the current request, if it is one of the site.
   *
   * Only a site with trusted_host_patterns has one: core then refuses a
   * request with another Host header before it gets here, so a forged host
   * can't be stored for later mails.
   *
   * @return string|null
   *   The scheme, host, port and base path, or NULL without a request,
   *   with Drush's fallback host "default" or without trusted_host_patterns.
   */
  public function currentBaseUrl(): ?string {
    $request = $this->requestStack->getCurrentRequest();
    if ($request === NULL || Settings::get('trusted_host_patterns', []) === []) {
      return NULL;
    }
    if ($request->getHost() === static::FALLBACK_HOST) {
      return NULL;
    }
    return static::baseUrlOf($request);
  }

  /**
   * Checks whether a string is an absolute http(s) URL without query.
   */
  public static function isValidBaseUrl(string $base_url): bool {
    $scheme = parse_url($base_url, PHP_URL_SCHEME);
    return UrlHelper::isValid($base_url, TRUE)
      && in_array($scheme, ['http', 'https'], TRUE)
      && !str_contains($base_url, '?')
      && !str_contains($base_url, '#');
  }

  /**
   * Runs a callback in the default theme and a language, then restores both.
   *
   * A langcode that is not a configured language, or is a locked one such as
   * "und", falls back to the site's default language.
   *
   * @param string $langcode
   *   The langcode to render in.
   * @param \Closure(\Drupal\Core\Language\LanguageInterface): T $callback
   *   The callback, which gets the language.
   *
   * @return T
   *   The callback's result.
   *
   * @template T
   */
  public function run(string $langcode, \Closure $callback): mixed {

    $language = $this->languageManager->getLanguage($langcode);
    if ($language === NULL || $language->isLocked()) {
      $language = $this->languageManager->getDefaultLanguage();
    }
    $previous_theme = NULL;
    if ($this->themeManager->hasActiveTheme()) {
      $previous_theme = $this->themeManager->getActiveTheme();
    }
    $previous_override = $this->languageManager->getConfigOverrideLanguage();
    // There is no getter for the translation default (core #3029003); the
    // request subscriber sets it to the negotiated language.
    $previous_langcode = $this->languageManager->getCurrentLanguage()->getId();

    $theme_name = (string) $this->configFactory
      ->get('system.theme')
      ->get('default');
    $theme = $this->themeInitialization->getActiveThemeByName($theme_name);
    $this->switchTo($theme, $language, $language->getId());
    try {
      return $callback($language);
    }
    finally {
      $this->switchTo($previous_theme, $previous_override, $previous_langcode);
    }
  }

  /* Theme and language. */

  /**
   * Sets the active theme, the config override and the string language.
   *
   * Without a theme, later code negotiates the theme as it would have.
   */
  protected function switchTo(?ActiveTheme $theme, ?LanguageInterface $override, string $langcode): void {
    // Resetting first also drops the cached default template variables, such
    // as the theme's directory.
    $this->themeManager->resetActiveTheme();
    if ($theme !== NULL) {
      $this->themeManager->setActiveTheme($theme);
    }
    $this->languageManager->setConfigOverrideLanguage($override);
    // setDefaultLangcode() is not on TranslationInterface (core #3029003).
    if ($this->translation instanceof TranslationManager) {
      $this->translation->setDefaultLangcode($langcode);
    }
  }

  /* Base URL. */

  /**
   * Sets the request context back to the values of a copy.
   */
  protected function restoreRequestContext(RequestContext $context): void {
    $this->requestContext->setBaseUrl($context->getBaseUrl());
    $this->requestContext->setPathInfo($context->getPathInfo());
    $this->requestContext->setMethod($context->getMethod());
    $this->requestContext->setHost($context->getHost());
    $this->requestContext->setScheme($context->getScheme());
    $this->requestContext->setHttpPort($context->getHttpPort());
    $this->requestContext->setHttpsPort($context->getHttpsPort());
    $this->requestContext->setQueryString($context->getQueryString());
    $this->requestContext->setParameters($context->getParameters());
    $this->requestContext->setCompleteBaseUrl($context->getCompleteBaseUrl());
  }

  /**
   * Gets the scheme, host, port and base path of a request.
   */
  protected static function baseUrlOf(Request $request): string {
    return $request->getSchemeAndHttpHost() . $request->getBasePath();
  }

  /**
   * Logs once per process that a mail links to a fallback host.
   */
  protected function logFallbackHost(?Request $request): void {
    if ($this->fallbackLogged || $this->currentBaseUrl() !== NULL) {
      return;
    }
    $this->fallbackLogged = TRUE;
    $this->logger
      ->warning('A mail was rendered without a base URL in a process with the host "@host", so its links point there. Run cron with drush --uri, or save the campaign or the subscription in the browser.', [
        '@host' => $request?->getHost() ?? '',
      ]);
  }

}
