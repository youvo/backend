<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.unsubscribed webhook.
 */
class MessageUnsubscribedEvent extends LettermintWebhookEventBase {

  use PersonEventTrait;

}
