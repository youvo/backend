<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.soft_bounced webhook event.
 */
class MessageSoftBouncedEvent extends WebhookEventBase {

  use PersonEventTrait;

}
