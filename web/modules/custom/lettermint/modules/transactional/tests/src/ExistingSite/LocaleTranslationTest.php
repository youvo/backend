<?php

namespace Drupal\Tests\lettermint_transactional\ExistingSite;

use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests that locale finds the module's German translations.
 */
#[Group('lettermint_transactional')]
class LocaleTranslationTest extends ExistingSiteBase {

  /**
   * Tests that the server pattern points at the shipped German .po file.
   */
  public function testServerPatternFindsGermanFile(): void {

    $projects = ['lettermint_transactional' => ['info' => []]];
    \Drupal::moduleHandler()->alter('locale_translation_projects', $projects);

    $pattern = $projects['lettermint_transactional']['info']['interface translation server pattern'];
    $file = strtr($pattern, [
      '%project' => 'lettermint_transactional',
      '%language' => 'de',
    ]);
    $this->assertFileIsReadable(DRUPAL_ROOT . '/' . $file);
    $this->assertStringContainsString('msgid "Lettermint (tracked SMTP)"', file_get_contents(DRUPAL_ROOT . '/' . $file));
  }

}
