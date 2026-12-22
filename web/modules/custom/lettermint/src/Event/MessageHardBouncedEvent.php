<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.hard_bounced webhook event.
 */
class MessageHardBouncedEvent extends WebhookEventBase {

  use PersonEventTrait;

}
