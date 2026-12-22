<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.sent webhook event.
 */
class MessageSentEvent extends WebhookEventBase {

  use PersonEventTrait;

}
