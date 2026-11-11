<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.hard_bounced webhook.
 */
class MessageHardBouncedEvent extends LettermintWebhookEventBase {

  use PersonEventTrait;

}
