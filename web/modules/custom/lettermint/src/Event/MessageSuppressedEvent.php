<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.suppressed webhook event.
 */
class MessageSuppressedEvent extends WebhookEventBase {

  use PersonEventTrait;

}
