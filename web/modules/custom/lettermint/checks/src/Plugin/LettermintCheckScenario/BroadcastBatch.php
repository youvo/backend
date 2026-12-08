<?php

namespace Drupal\lettermint_checks\Plugin\LettermintCheckScenario;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint_checks\Attribute\LettermintCheckScenario;

/**
 * Sends a broadcast batch to all Lettermint test addresses.
 */
#[LettermintCheckScenario(
  id: 'broadcast_batch',
  label: new TranslatableMarkup('Broadcast: mixed batch'),
  description: new TranslatableMarkup('Sends one broadcast batch through the chosen route to all five Lettermint test addresses. Passes once each address reports its outcome, as in the transactional checks.'),
  weight: 10,
)]
class BroadcastBatch extends BroadcastScenarioBase {

  /**
   * Lists the Lettermint test addresses.
   *
   * @param array<string, mixed> $options
   *   The options of the run.
   *
   * @return string[]
   *   The recipient addresses.
   */
  public function recipients(array $options): array {
    return static::TEST_ADDRESSES;
  }

}
