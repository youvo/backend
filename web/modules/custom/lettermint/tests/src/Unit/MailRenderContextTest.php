<?php

namespace Drupal\Tests\lettermint\Unit;

use Drupal\Core\Language\Language;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Routing\RequestContext;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\TranslationManager;
use Drupal\Core\Theme\ActiveTheme;
use Drupal\Core\Theme\ThemeInitializationInterface;
use Drupal\Core\Theme\ThemeManagerInterface;
use Drupal\lettermint\Service\MailRenderContext;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests that the render context restores what it switched, also on failure.
 */
#[CoversClass(MailRenderContext::class)]
#[Group('lettermint')]
class MailRenderContextTest extends UnitTestCase {

  /**
   * Tests that a callback that throws still restores what it found.
   */
  public function testThrowingCallbackRestores(): void {

    $admin_theme = new ActiveTheme(['name' => 'admin_theme']);
    $front_theme = new ActiveTheme(['name' => 'front_theme']);
    $english = new Language(['id' => 'en']);
    $german = new Language(['id' => 'de']);

    $theme_initialization = $this->createMock(ThemeInitializationInterface::class);
    $theme_initialization->method('getActiveThemeByName')
      ->with('front_theme')
      ->willReturn($front_theme);
    $theme_manager = $this->createMock(ThemeManagerInterface::class);
    $theme_manager->method('hasActiveTheme')->willReturn(TRUE);
    $theme_manager->method('getActiveTheme')->willReturn($admin_theme);
    $set_themes = [];
    $theme_manager->method('setActiveTheme')
      ->willReturnCallback(static function (ActiveTheme $theme) use (&$set_themes, $theme_manager) {
        $set_themes[] = $theme->getName();
        return $theme_manager;
      });
    $theme_manager->expects($this->exactly(2))->method('resetActiveTheme');

    $language_manager = $this->createMock(LanguageManagerInterface::class);
    $language_manager->method('getLanguage')->with('de')->willReturn($german);
    $language_manager->method('getConfigOverrideLanguage')
      ->willReturn($english);
    $language_manager->method('getCurrentLanguage')->willReturn($english);
    $overrides = [];
    $language_manager->method('setConfigOverrideLanguage')
      ->willReturnCallback(static function ($language) use (&$overrides, $language_manager) {
        $overrides[] = $language?->getId();
        return $language_manager;
      });
    $translation = $this->createMock(TranslationManager::class);
    $default_langcodes = [];
    $translation->method('setDefaultLangcode')
      ->willReturnCallback(static function (string $langcode) use (&$default_langcodes): void {
        $default_langcodes[] = $langcode;
      });

    $config_factory = $this->getConfigFactoryStub([
      'system.theme' => ['default' => 'front_theme'],
    ]);
    $render_context = new MailRenderContext(
      $config_factory,
      $language_manager,
      $this->createMock(LoggerInterface::class),
      new RequestContext(),
      new RequestStack(),
      $theme_initialization,
      $theme_manager,
      $translation,
    );

    try {
      $render_context->run('de', static function (): never {
        throw new \RuntimeException('The render fails.');
      });
    }
    catch (\RuntimeException $e) {
      $this->assertSame('The render fails.', $e->getMessage());
    }

    $this->assertSame(['front_theme', 'admin_theme'], $set_themes);
    $this->assertSame(['de', 'en'], $overrides);
    $this->assertSame(['de', 'en'], $default_langcodes);
  }

  /**
   * Tests that the URLs follow the base URL and the request comes back.
   *
   * Routed URLs read the request context, unrouted ones the current request.
   * Without a base URL, a process with Drush's fallback host warns once.
   */
  public function testBaseUrl(): void {

    new Settings(['trusted_host_patterns' => ['.*']]);
    $previous = Request::create('http://default/');
    $request_stack = new RequestStack();
    $request_stack->push($previous);
    $request_context = new RequestContext();
    $request_context->fromRequest($previous);
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())
      ->method('warning')
      ->with($this->stringContains('--uri'));
    $render_context = new MailRenderContext(
      $this->getConfigFactoryStub(),
      $this->createMock(LanguageManagerInterface::class),
      $logger,
      $request_context,
      $request_stack,
      $this->createMock(ThemeInitializationInterface::class),
      $this->createMock(ThemeManagerInterface::class),
      $this->createMock(TranslationManager::class),
    );
    $this->assertNull($render_context->currentBaseUrl());

    $seen = [];
    try {
      $render_context->withBaseUrl('https://Mail.example.test:8443/sub/', static function () use ($request_context, $request_stack, $render_context, &$seen): never {
        $request = $request_stack->getCurrentRequest();
        $seen = [
          $request_context->getScheme(),
          $request_context->getHost(),
          $request_context->getHttpsPort(),
          $request_context->getBaseUrl(),
          $request?->getSchemeAndHttpHost() . $request?->getBasePath(),
          $render_context->currentBaseUrl(),
          // A nested call without a base URL keeps this one.
          $render_context->withBaseUrl(NULL, static fn () => $request_context->getHost()),
        ];
        throw new \RuntimeException('The render fails.');
      });
    }
    catch (\RuntimeException $e) {
      $this->assertSame('The render fails.', $e->getMessage());
    }
    $base_url = 'https://mail.example.test:8443/sub';
    $this->assertSame(['https', 'mail.example.test', 8443, '/sub', $base_url, $base_url, 'mail.example.test'], $seen);
    $this->assertSame($previous, $request_stack->getCurrentRequest());
    $this->assertSame('default', $request_context->getHost());
    $this->assertSame('http', $request_context->getScheme());
    $this->assertSame('', $request_context->getBaseUrl());

    // Without a base URL the callback runs as it is, with one warning.
    $this->assertSame('default', $render_context->withBaseUrl(NULL, static fn () => $request_context->getHost()));
    $this->assertSame('default', $render_context->withBaseUrl('ftp://example.test', static fn () => $request_context->getHost()));

    // Without trusted_host_patterns, a request's host may be forged.
    $request_stack->push(Request::create('https://example.test/'));
    $this->assertSame('https://example.test', $render_context->currentBaseUrl());
    new Settings([]);
    $this->assertNull($render_context->currentBaseUrl());

    // A base URL outside the trusted hosts fails, and leaves nothing behind.
    $request_stack->pop();
    Request::setTrustedHosts(['^default$']);
    try {
      $render_context->withBaseUrl('https://untrusted.test', static fn () => NULL);
      $this->fail('An untrusted host renders.');
    }
    catch (SuspiciousOperationException) {
      $this->assertSame($previous, $request_stack->getCurrentRequest());
      $this->assertSame('default', $request_context->getHost());
    }
    finally {
      Request::setTrustedHosts([]);
    }
  }

}
