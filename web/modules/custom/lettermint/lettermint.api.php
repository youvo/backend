<?php

/**
 * @file
 * Hooks provided by the Lettermint module.
 */

use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintMessageLinkInterface;

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alters whether opens and clicks of a message are tracked.
 *
 * Runs at send time, on the finished message with its tags and after the
 * sending module's own message alter hooks (for transactional mail,
 * hook_lettermint_transactional_message_alter()), and again when engagement
 * events arrive, so switching tracking off here also drops engagement on
 * messages already sent.
 *
 * @param array{opens: bool, clicks: bool} $tracking
 *   Whether opens and clicks are tracked.
 * @param \Drupal\lettermint\Entity\LettermintMessageInterface $message
 *   The message.
 */
function hook_lettermint_message_tracking_alter(array &$tracking, LettermintMessageInterface $message): void {
  if ($message->getTag('topic') === 'security') {
    $tracking = ['opens' => FALSE, 'clicks' => FALSE];
  }
}

/**
 * Resolves a clicked URL to a link of the message.
 *
 * Called when no link of the message matches the URL exactly.
 *
 * @param \Drupal\lettermint\Entity\LettermintMessageInterface $message
 *   The message the click came from.
 * @param string $url
 *   The clicked destination URL.
 *
 * @return \Drupal\lettermint\Entity\LettermintMessageLinkInterface|null
 *   A link of this message, or NULL if the URL is unknown to the module.
 */
function hook_lettermint_message_link_resolve(LettermintMessageInterface $message, string $url): ?LettermintMessageLinkInterface {
  $links = \Drupal::entityTypeManager()
    ->getStorage('lettermint_message_link')
    ->loadByProperties([
      'message' => $message->id(),
      'destination_url' => strtok($url, '?'),
    ]);
  $link = reset($links);
  return $link instanceof LettermintMessageLinkInterface ? $link : NULL;
}

/**
 * Lists the webhook events a module requires.
 *
 * Required events are always sent: the settings form shows them checked and
 * locked, and only events no module requires can be switched off.
 *
 * @return string[]
 *   The Lettermint webhook event types, such as "message.opened".
 */
function hook_lettermint_required_webhook_events(): array {
  return ['message.opened', 'message.clicked'];
}

/**
 * Adds problems to the hourly webhook health check.
 *
 * Runs after the core checks, also when the Lettermint API failed. Each
 * problem is a sentence that starts with a fixed prefix and stays the same
 * while the situation is unchanged: the check dispatches a
 * WebhookHealthEvent only when the problems differ from the check before.
 *
 * @param string[] $problems
 *   The problems found so far.
 * @param int $now
 *   The time of the check.
 */
function hook_lettermint_health_problems_alter(array &$problems, int $now): void {
  if (\Drupal::queue('mymodule_export')->numberOfItems() > 1000) {
    $problems[] = 'Export stalled: more than 1000 items wait for export.';
  }
}

/**
 * @} End of "addtogroup hooks".
 */

/**
 * Events dispatched by the Lettermint module, besides the webhook events.
 *
 * - \Drupal\lettermint\Event\WebhookHealthEvent: the hourly webhook health
 *   check found problems that differ from those of the check before,
 *   including when they were resolved. getProblems() returns sentences that
 *   start with a fixed prefix ("Webhook disabled", "Webhook events differ:",
 *   "Webhook URL differs:", "Webhook scope differs:", "Webhook delivery mode
 *   differs:", "No webhook call since:", "Failed deliveries:", "Stuck
 *   events:", "Lettermint API error:", and those other modules add, such as
 *   lettermint_broadcast's "Broadcast stalled:"), and getFailedDeliveries()
 *   the failed deliveries since the check before.
 */
