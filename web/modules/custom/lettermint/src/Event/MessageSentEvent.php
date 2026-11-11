<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.sent webhook.
 */
class MessageSentEvent extends LettermintWebhookEventBase {

  use PersonEventTrait;

}
