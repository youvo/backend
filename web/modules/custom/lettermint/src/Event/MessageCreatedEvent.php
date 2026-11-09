<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.created webhook.
 */
class MessageCreatedEvent extends LettermintWebhookEventBase {

  use PersonEventTrait;

}
