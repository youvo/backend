<?php

namespace Drupal\lettermint_checks\Plugin\LettermintCheckScenario;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint_checks\Attribute\LettermintCheckScenario;

/**
 * Sends a mail of the site to the test address that hard bounces.
 */
#[LettermintCheckScenario(
  id: 'transactional_hard_bounce',
  label: new TranslatableMarkup('Transactional: hard bounce'),
  description: new TranslatableMarkup('Sends a mail through the mailer of the site to hardbounce@lettermint.dev. Passes on the hard bounce and its suppression, or on "suppressed" when an earlier run suppressed the address.'),
  weight: 1,
)]
class TransactionalHardBounce extends TransactionalScenarioBase {

  /**
   * Gets the test address the scenario sends to.
   */
  protected function recipient(): string {
    return static::HARD_BOUNCE;
  }

}
