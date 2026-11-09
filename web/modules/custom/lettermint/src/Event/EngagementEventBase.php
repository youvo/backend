<?php

namespace Drupal\lettermint\Event;

/**
 * Base class of the anonymous engagement events (opens and clicks).
 *
 * It deliberately has no method that returns the message, the user, the email
 * or the recipient, so that no subscriber can link engagement to a person.
 */
abstract class EngagementEventBase extends LettermintWebhookEventBase {

  /**
   * Gets the ID of the Lettermint message entity.
   */
  public function getMessageEntityId(): ?int {
    return $this->message?->id() === NULL ? NULL : (int) $this->message->id();
  }

  /**
   * Gets the tracking event ID that ties repeated opens or clicks together.
   */
  public function getTrackingEventId(): ?string {
    return $this->storedEvent->getTrackingEventId();
  }

  /**
   * Gets the revision of the bot classification.
   */
  public function getClassificationRevision(): int {
    return $this->storedEvent->getClassificationRevision();
  }

  /**
   * Gets the bot classification.
   */
  public function getClassification(): ?string {
    return $this->storedEvent->get('classification')->value;
  }

  /**
   * Checks whether the event counts for engagement metrics.
   */
  public function countsForMetrics(): bool {
    return $this->storedEvent->countsForMetrics();
  }

  /**
   * Checks whether a privacy proxy, such as Apple's, caused the event.
   */
  public function isPrivacyProxy(): bool {
    return $this->getClassification() === 'privacy_proxy';
  }

  /**
   * Checks whether an earlier revision of the same event was stored.
   */
  public function isRevision(): bool {
    return $this->storedEvent->hasEarlierRevision();
  }

}
