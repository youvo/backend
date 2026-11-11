<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.spam_complaint webhook.
 */
class MessageSpamComplaintEvent extends LettermintWebhookEventBase {

  use PersonEventTrait;

}
