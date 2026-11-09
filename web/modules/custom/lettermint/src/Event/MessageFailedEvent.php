<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.failed webhook.
 */
class MessageFailedEvent extends LettermintWebhookEventBase {

  use PersonEventTrait;

}
