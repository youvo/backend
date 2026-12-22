<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.created webhook event.
 */
class MessageCreatedEvent extends WebhookEventBase {

  use PersonEventTrait;

}
