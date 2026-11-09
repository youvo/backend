<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a suppression.removed webhook.
 */
class SuppressionRemovedEvent extends LettermintWebhookEventBase {

  use PersonEventTrait;

  /**
   * Gets the suppressed email address.
   */
  public function getEmail(): ?string {
    return $this->getDataString('email');
  }

  /**
   * Gets the scope of the suppression.
   */
  public function getScope(): ?string {
    return $this->getDataString('scope');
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
    return $this->getDataString('id');
  }

  /**
   * Gets a string value of the event data.
   */
  protected function getDataString(string $key): ?string {
    $value = $this->getData()[$key] ?? NULL;
    return is_scalar($value) ? (string) $value : NULL;
  }

}
