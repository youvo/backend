<?php

namespace Drupal\lettermint\Event;

use Drupal\lettermint\Entity\LettermintMessageInterface;

/**
 * Base class of the person-level message events.
 */
abstract class MessageEventBase extends LettermintWebhookEventBase {

  /**
   * Gets the message, or NULL when Drupal did not send it.
   */
  public function getMessage(): ?LettermintMessageInterface {
    return $this->message;
  }

  /**
   * Gets the recipient address.
   */
  public function getRecipient(): ?string {
    return $this->storedEvent->get('recipient')->value;
  }

}
