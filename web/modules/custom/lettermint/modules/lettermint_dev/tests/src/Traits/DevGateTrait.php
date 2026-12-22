<?php

namespace Drupal\Tests\lettermint_dev\Traits;

use Drupal\Core\Site\Settings;

/**
 * Turns the development gate on or off in ExistingSite tests.
 *
 * The using class also uses LettermintWebhookTrait, whose restoreSettings()
 * restores the settings after each test.
 */
trait DevGateTrait {

  /**
   * Turns the dev gate on or off, keeping the other settings.
   *
   * Call it after setWebhookSecret(), which rebuilds the settings from the
   * original ones and so drops the gate.
   */
  protected function setGate(bool $gate): void {
    $this->originalSettings ??= Settings::getAll();
    $settings = Settings::getAll();
    $settings['lettermint_dev'] = $gate;
    new Settings($settings);
  }

}
