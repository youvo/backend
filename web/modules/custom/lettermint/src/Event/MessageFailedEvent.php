<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.failed webhook event.
 */
class MessageFailedEvent extends WebhookEventBase {

  use PersonEventTrait;

}
