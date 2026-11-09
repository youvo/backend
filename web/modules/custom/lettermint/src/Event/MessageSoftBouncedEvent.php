<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.soft_bounced webhook.
 */
class MessageSoftBouncedEvent extends LettermintWebhookEventBase {

  use PersonEventTrait;

}
