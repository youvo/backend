<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.policy_rejected webhook.
 */
class MessagePolicyRejectedEvent extends LettermintWebhookEventBase {

  use PersonEventTrait;

}
