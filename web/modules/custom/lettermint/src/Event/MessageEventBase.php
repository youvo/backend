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
   * @return array<string, mixed>
   *   The data part of the envelope.
   */
  /**
   * The override only widens the visibility.
   */
  // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found
  public function getData(): array {
    return parent::getData();
  }

  /**
   * Gets the stored webhook event.
   */
  /**
   * The override only widens the visibility.
   */
  // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found
  public function getStoredEvent(): LettermintEventInterface {
    return parent::getStoredEvent();
  }

  /**
   * Gets the recipient address.
   */
  public function getRecipient(): ?string {
    return $this->storedEvent->get('recipient')->value;
  }

}
