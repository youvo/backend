<?php

namespace Drupal\lettermint_checks\Plugin\LettermintCheckScenario;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint_checks\Attribute\LettermintCheckScenario;

/**
 * Sends a mail of the site to the test address that is delivered.
 */
#[LettermintCheckScenario(
  id: 'transactional_delivered',
  label: new TranslatableMarkup('Transactional: delivered'),
  description: new TranslatableMarkup('Sends a mail through the mailer of the site to ok@lettermint.dev. Passes once Lettermint reports it created and delivered.'),
  weight: 0,
)]
class TransactionalDelivered extends TransactionalScenarioBase {

  /**
   * Gets the test address the scenario sends to.
   */
  protected function recipient(): string {
    return static::OK;
  }

}
