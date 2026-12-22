<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.spam_complaint webhook event.
 */
class MessageSpamComplaintEvent extends WebhookEventBase {

  use PersonEventTrait;

}
