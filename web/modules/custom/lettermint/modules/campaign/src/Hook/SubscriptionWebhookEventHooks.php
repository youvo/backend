<?php

namespace Drupal\lettermint_campaign\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Hook implementations for the webhook events the topics follow.
 */
class SubscriptionWebhookEventHooks {

  /**
   * Implements hook_lettermint_required_webhook_events().
   *
   * Lettermint's hosted unsubscribe and spam complaints end subscriptions.
   */
  #[Hook('lettermint_required_webhook_events')]
  public function lettermintRequiredWebhookEvents(): array {
    return [
      'message.unsubscribed',
      'message.spam_complaint',
    ];
  }

}
