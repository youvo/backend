<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.delivered webhook event.
 */
class MessageDeliveredEvent extends WebhookEventBase {

  use PersonEventTrait;

}
