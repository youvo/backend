<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.auto_replied webhook event.
 */
class MessageAutoRepliedEvent extends WebhookEventBase {

  use PersonEventTrait;

}
