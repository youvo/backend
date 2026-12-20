<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a suppression.removed webhook.
 *
 * The data holds the suppression; its scope and route are in the envelope
 * context, and the envelope time is the time it was removed.
 */
class SuppressionRemovedEvent extends LettermintWebhookEventBase {

  use PersonEventTrait;

  /**
   * Gets what is suppressed: an email address, a domain or an extension.
   */
  public function getSuppressionType(): ?string {
    return $this->getDataString('type');
  }

  /**
   * Gets the suppressed address, domain or extension.
   */
  public function getValue(): ?string {
    return $this->getDataString('value');
  }

  /**
   * Gets the suppressed email address, if an address is suppressed.
   */
  public function getEmail(): ?string {
    return $this->getSuppressionType() === 'email' ? $this->getValue() : NULL;
  }

  /**
   * Gets what the suppression applies to.
   */
  public function getAppliesTo(): ?string {
    return $this->getDataString('applies_to');
  }

  /**
   * Gets the reason of the suppression.
   */
  public function getReason(): ?string {
    return $this->getDataString('reason');
  }

  /**
   * Gets the ID of the suppression at Lettermint.
   */
  public function getSuppressionId(): ?string {
    return $this->getDataString('suppression_id');
  }

  /**
   * Gets a string value of the event data.
   */
  protected function getDataString(string $key): ?string {
    $value = $this->getData()[$key] ?? NULL;
    return is_scalar($value) ? (string) $value : NULL;
  }

}
