<?php

namespace Drupal\lettermint\Event;

use Drupal\lettermint\Entity\LettermintEventInterface;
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
   * Gets the data of the webhook envelope.
   *
   * Only person-level events offer it; engagement events stay anonymous.
   *
   * @return array<string, mixed>
   *   The data part of the envelope.
   */
  public function getData(): array {
    return $this->storedEvent->getData();
  }

  /**
   * Gets the stored webhook event.
   */
  public function getStoredEvent(): LettermintEventInterface {
    return $this->storedEvent;
  }

  /**
   * Gets the recipient address.
   */
  public function getRecipient(): ?string {
    return $this->storedEvent->get('recipient')->value;
  }

}
