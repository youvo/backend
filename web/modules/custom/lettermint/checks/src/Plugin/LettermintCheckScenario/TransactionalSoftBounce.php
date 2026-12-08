<?php

namespace Drupal\lettermint_checks\Plugin\LettermintCheckScenario;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint_checks\Attribute\LettermintCheckScenario;

/**
 * Sends a mail of the site to the test address that soft bounces.
 */
#[LettermintCheckScenario(
  id: 'transactional_soft_bounce',
  label: new TranslatableMarkup('Transactional: soft bounce'),
  description: new TranslatableMarkup('Sends a mail through the mailer of the site to softbounce@lettermint.dev. Passes once Lettermint reports the soft bounce.'),
  weight: 2,
)]
class TransactionalSoftBounce extends TransactionalScenarioBase {

  /**
   * Gets the test address the scenario sends to.
   */
  protected function recipient(): string {
    return static::SOFT_BOUNCE;
  }

}
