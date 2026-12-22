<?php

namespace Drupal\lettermint_checks\Plugin\CheckScenario;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint_checks\Attribute\CheckScenario;

/**
 * Sends a broadcast to the test address that complains.
 */
#[CheckScenario(
  id: 'broadcast_spam_complaint',
  label: new TranslatableMarkup('Broadcast: spam complaint'),
  description: new TranslatableMarkup('Sends a broadcast through the chosen route to spamcomplaint@lettermint.dev. Passes on the delivery and the spam complaint, or on "suppressed" when an earlier run suppressed the address.'),
  weight: 11,
)]
class BroadcastSpamComplaint extends BroadcastScenarioBase {

  /**
   * Lists the test address that complains.
   *
   * @param array<string, mixed> $options
   *   The options of the run.
   *
   * @return string[]
   *   The recipient address.
   */
  public function recipients(array $options): array {
    return [static::SPAM_COMPLAINT];
  }

}
