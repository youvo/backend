<?php

namespace Drupal\lettermint_checks\Plugin\LettermintCheckScenario;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Event\LettermintWebhook;
use Drupal\lettermint_checks\Attribute\LettermintCheckScenario;
use Drupal\lettermint_checks\CheckExpectation;

/**
 * Sends a broadcast to a staff inbox, where staff open it and click.
 *
 * Opens and clicks are reported only when the tracking policy tracks them
 * on the chosen route. Staff don't use the unsubscribe link: Lettermint's
 * link would add a real route suppression for the staff inbox, which checks
 * must not cause and can't undo.
 */
#[LettermintCheckScenario(
  id: 'broadcast_engagement',
  label: new TranslatableMarkup('Broadcast: engagement'),
  description: new TranslatableMarkup('Sends a broadcast through the chosen route to the chosen staff inbox. Open the mail and click its link. The run lists the events as they arrive.'),
  weight: 12,
  manual: TRUE,
)]
class BroadcastEngagement extends BroadcastScenarioBase {

  /**
   * Lists the chosen staff inbox, if any.
   *
   * @param array<string, mixed> $options
   *   The options of the run: the staff inbox in "recipient".
   *
   * @return string[]
   *   The recipient address, or none.
   */
  public function recipients(array $options): array {
    return isset($options['recipient']) ? [$options['recipient']] : [];
  }

  /**
   * Gets the open and the click that staff cause by hand.
   */
  public function expectation(LettermintMessageInterface $message): CheckExpectation {
    return CheckExpectation::events([
      LettermintWebhook::MessageOpened,
      LettermintWebhook::MessageClicked,
    ]);
  }

}
