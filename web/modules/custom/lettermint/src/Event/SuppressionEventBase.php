<?php

namespace Drupal\lettermint\Event;

use Drupal\lettermint\Entity\LettermintEventInterface;

/**
 * Base class of the suppression events.
 */
abstract class SuppressionEventBase extends LettermintWebhookEventBase {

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
   * Gets the suppressed email address.
   */
  public function getEmail(): ?string {
    return $this->getString('email');
  }

  /**
   * Gets the scope of the suppression.
   */
  public function getScope(): ?string {
    return $this->getString('scope');
  }

  /**
   * Gets what the suppression applies to.
   */
  public function getAppliesTo(): ?string {
    return $this->getString('applies_to');
  }

  /**
   * Gets the reason of the suppression.
   */
  public function getReason(): ?string {
    return $this->getString('reason');
  }

  /**
   * Gets the ID of the suppression at Lettermint.
   */
  public function getSuppressionId(): ?string {
    return $this->getString('id');
  }

  /**
   * Gets a string value of the event data.
   */
  protected function getString(string $key): ?string {
    $value = $this->getData()[$key] ?? NULL;
    return is_scalar($value) ? (string) $value : NULL;
  }

}
