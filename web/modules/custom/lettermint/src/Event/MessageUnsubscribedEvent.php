<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.unsubscribed webhook event.
 */
class MessageUnsubscribedEvent extends WebhookEventBase {

  use PersonEventTrait;

}
