<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.delivered webhook.
 */
class MessageDeliveredEvent extends LettermintWebhookEventBase {

  use PersonEventTrait;

}
