<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.suppressed webhook.
 */
class MessageSuppressedEvent extends LettermintWebhookEventBase {

  use PersonEventTrait;

}
