<?php

namespace Drupal\lettermint\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\StringTranslation\TranslationManager;
use Drupal\Core\Theme\ActiveTheme;
use Drupal\Core\Theme\ThemeInitializationInterface;
use Drupal\Core\Theme\ThemeManagerInterface;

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
 */
class MailRenderContext {

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected LanguageManagerInterface $languageManager,
    protected ThemeInitializationInterface $themeInitialization,
    protected ThemeManagerInterface $themeManager,
    protected TranslationInterface $translation,
  ) {}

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

}
