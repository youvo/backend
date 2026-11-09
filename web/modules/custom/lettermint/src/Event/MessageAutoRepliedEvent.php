<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.auto_replied webhook.
 */
class MessageAutoRepliedEvent extends LettermintWebhookEventBase {

  use PersonEventTrait;

}
