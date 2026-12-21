<?php

namespace Drupal\lettermint_checks\Plugin\LettermintCheckScenario;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint_checks\Attribute\LettermintCheckScenario;

/**
 * Sends a mail of the site to the test address that bounces after delivery.
 */
#[LettermintCheckScenario(
  id: 'transactional_out_of_band_bounce',
  label: new TranslatableMarkup('Transactional: out-of-band bounce'),
  description: new TranslatableMarkup('Sends a mail through the mailer of the site to dsn@lettermint.dev. Passes once Lettermint reports the hard bounce that follows the delivery, or on "suppressed" when an earlier run suppressed the address.'),
  weight: 3,
)]
class TransactionalOutOfBandBounce extends TransactionalScenarioBase {

  /**
   * Gets the test address the scenario sends to.
   */
  protected function recipient(): string {
    return static::DSN;
  }

}
