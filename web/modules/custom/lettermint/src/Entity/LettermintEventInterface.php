<?php

namespace Drupal\lettermint\Entity;

use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Provides an interface for stored Lettermint webhook events.
 */
interface LettermintEventInterface extends ContentEntityInterface {

  /**
   * Gets the ID of the webhook envelope.
   */
  public function getEventId(): string;

  /**
   * Gets the event type, such as message.delivered.
   */
  public function getType(): string;

  /**
   * Gets the decoded webhook envelope.
   *
   * @return array<string, mixed>
   *   The envelope as Lettermint sent it, or an empty array once the event
   *   was anonymized.
   */
  public function getPayload(): array;

  /**
   * Gets the data of the webhook envelope.
   *
   * @return array<string, mixed>
   *   The data part of the envelope.
   */
  public function getData(): array;

  /**
   * Gets the ID of the Lettermint message entity.
   */
  public function getMessageEntityId(): ?int;

  /**
   * Gets the ID of the Lettermint message link entity.
   */
  public function getLinkId(): ?int;

  /**
   * Sets the ID of the Lettermint message entity.
   */
  public function setMessageEntityId(?int $id): static;

  /**
   * Sets the ID of the Lettermint message link entity.
   */
  public function setLinkId(?int $id): static;

  /**
   * Gets the tracking event ID that ties repeated opens or clicks together.
   */
  public function getTrackingEventId(): ?string;

  /**
   * Gets the revision of the bot classification.
   */
  public function getClassificationRevision(): int;

  /**
   * Checks whether an earlier revision of this event was stored.
   *
   * Revisions share the tracking event ID and the Lettermint message ID, and
   * the earlier one has a lower classification revision.
   */
  public function hasEarlierRevision(): bool;

  /**
   * Checks whether the event counts for engagement metrics.
   */
  public function countsForMetrics(): bool;

  /**
   * Gets the time the event occurred at Lettermint.
   */
  public function getOccurredAt(): int;

  /**
   * Checks whether the event was processed.
   */
  public function isProcessed(): bool;

  /**
   * Sets whether the event was processed.
   */
  public function setProcessed(bool $processed): static;

  /**
   * Gets the error that stopped the processing, or NULL.
   */
  public function getError(): ?string;

  /**
   * Sets the error that stopped the processing.
   */
  public function setError(?string $error): static;

}
