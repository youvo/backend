<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.policy_rejected webhook event.
 */
class MessagePolicyRejectedEvent extends WebhookEventBase {

  use PersonEventTrait;

}
