<?php

namespace Drupal\Tests\youvo_lettermint\ExistingSite;

use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests that locale finds the module's German translations.
 */
#[Group('youvo_lettermint')]
class LocaleTranslationTest extends ExistingSiteBase {

  /**
   * Tests that the server pattern points at the shipped German .po file.
   */
  public function testServerPatternFindsGermanFile(): void {

    $projects = ['youvo_lettermint' => ['info' => []]];
    \Drupal::moduleHandler()->alter('locale_translation_projects', $projects);

    $pattern = $projects['youvo_lettermint']['info']['interface translation server pattern'];
    $file = strtr($pattern, [
      '%project' => 'youvo_lettermint',
      '%language' => 'de',
    ]);
    $this->assertFileIsReadable(DRUPAL_ROOT . '/' . $file);
    $this->assertStringContainsString('msgid "How the projects are chosen"', file_get_contents(DRUPAL_ROOT . '/' . $file));
  }

}
