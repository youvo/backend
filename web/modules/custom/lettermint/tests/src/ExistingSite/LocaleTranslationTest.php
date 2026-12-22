<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests that locale finds the module's German translations.
 */
#[Group('lettermint')]
class LocaleTranslationTest extends ExistingSiteBase {

  /**
   * Tests that the server pattern points at the shipped German .po file.
   */
  public function testServerPatternFindsGermanFile(): void {

    $projects = ['lettermint' => ['info' => []]];
    \Drupal::moduleHandler()->alter('locale_translation_projects', $projects);

    $pattern = $projects['lettermint']['info']['interface translation server pattern'];
    $file = strtr($pattern, [
      '%project' => 'lettermint',
      '%language' => 'de',
    ]);
    $this->assertFileIsReadable(DRUPAL_ROOT . '/' . $file);
    $this->assertStringContainsString('msgid "Run health check"', file_get_contents(DRUPAL_ROOT . '/' . $file));
  }

}
