<?php

namespace Drupal\Tests\lettermint_symfony_mailer\ExistingSite;

use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests that locale finds the module's German translations.
 */
#[Group('lettermint_symfony_mailer')]
class LocaleTranslationTest extends ExistingSiteBase {

  /**
   * Tests that the server pattern points at the shipped German .po file.
   */
  public function testServerPatternFindsGermanFile(): void {

    $projects = ['lettermint_symfony_mailer' => ['info' => []]];
    \Drupal::moduleHandler()->alter('locale_translation_projects', $projects);

    $pattern = $projects['lettermint_symfony_mailer']['info']['interface translation server pattern'];
    $file = strtr($pattern, [
      '%project' => 'lettermint_symfony_mailer',
      '%language' => 'de',
    ]);
    $this->assertFileIsReadable(DRUPAL_ROOT . '/' . $file);
    $this->assertStringContainsString('msgid "Reminder to confirm"', file_get_contents(DRUPAL_ROOT . '/' . $file));
  }

}
