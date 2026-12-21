<?php

namespace Drupal\Tests\lettermint\Unit;

use Drupal\Core\Language\Language;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\StringTranslation\TranslationManager;
use Drupal\Core\Theme\ActiveTheme;
use Drupal\Core\Theme\ThemeInitializationInterface;
use Drupal\Core\Theme\ThemeManagerInterface;
use Drupal\lettermint\Service\MailRenderContext;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the render context restores the theme and language on failure.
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

}
