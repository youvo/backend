<?php

namespace Drupal\lettermint\Entity;

use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Provides an interface for Lettermint messages.
 */
interface LettermintMessageInterface extends ContentEntityInterface {

  /**
   * The send state of a message before it is sent.
   */
  const string STATUS_QUEUED = 'queued';

  /**
   * The send state of a message Lettermint accepted.
   */
  const string STATUS_ACCEPTED = 'accepted';

  /**
   * The send state of a message the transport rejected.
   */
  const string STATUS_FAILED_TO_SEND = 'failed_to_send';

  /**
   * The send state of a message Lettermint may or may not have accepted.
   */
  const string STATUS_OUTCOME_UNKNOWN = 'outcome_unknown';

  /**
   * The send state of a message that was withdrawn before it was sent.
   */
  const string STATUS_CANCELED = 'canceled';

  /**
   * The maximum number of tags of a message, as Lettermint allows.
   */
  const int TAGS_MAX_COUNT = 20;

  /**
   * Gets the message type, transactional or broadcast.
   */
  public function getMessageType(): string;

  /**
   * Gets the ID of the route.
   */
  public function getRouteId(): string;

  /**
   * Gets the route.
   */
  public function getRoute(): ?LettermintRouteInterface;

  /**
   * Gets the ID of the recipient user.
   */
  public function getUserId(): ?int;

  /**
   * Gets the recipient address.
   */
  public function getEmail(): ?string;

  /**
   * Gets the Lettermint message ID.
   */
  public function getMessageId(): ?string;

  /**
   * Sets the Lettermint message ID.
   */
  public function setMessageId(string $message_id): static;

  /**
   * Gets the idempotency key.
   */
  public function getIdempotencyKey(): ?string;

  /**
   * Gets the send state.
   */
  public function getStatus(): string;

  /**
   * Gets the last known delivery outcome.
   */
  public function getDeliveryStatus(): ?string;

  /**
   * Checks whether opens are tracked.
   */
  public function tracksOpens(): bool;

  /**
   * Checks whether clicks are tracked.
   */
  public function tracksClicks(): bool;

  /**
   * Sets whether opens and clicks are tracked.
   *
   * @param array{opens: bool, clicks: bool} $tracking
   *   The tracking settings, as the tracking policy returns them.
   */
  public function setTracking(array $tracking): static;

  /**
   * Checks whether this is a test send.
   */
  public function isTest(): bool;

  /**
   * Gets the tags in the format of the Lettermint API.
   *
   * @return list<array{name: string, value: string}>
   *   The tags in delta order.
   */
  public function getTags(): array;

  /**
   * Gets the value of a tag.
   */
  public function getTag(string $name): ?string;

  /**
   * Adds a tag, replacing the value of an existing tag with that name.
   *
   * @throws \InvalidArgumentException
   *   When the tag breaks Lettermint's rules: a name of 1 to 32 and a value of
   *   1 to 64 characters from [A-Za-z0-9_-], a name not starting with
   *   "__lettermint", and at most TAGS_MAX_COUNT tags.
   */
  public function addTag(string $name, string $value): static;

  /**
   * Gets the time of the first send attempt, or NULL before it.
   */
  public function getAttemptedAt(): ?int;

  /**
   * Records the time of a send attempt.
   *
   * Keeps the first attempt time. The caller saves the message.
   */
  public function markAttempted(int $time): static;

  /**
   * Marks the message as accepted by Lettermint.
   *
   * Keeps the first acceptance time. A NULL message ID, as with SMTP, leaves
   * the stored ID untouched. The caller saves the message.
   */
  public function markAccepted(?string $message_id, int $time): static;

  /**
   * Marks the message as rejected by the transport.
   *
   * The caller saves the message.
   */
  public function markFailedToSend(): static;

  /**
   * Marks the message as possibly, but not provably accepted by Lettermint.
   *
   * Records the time it became unknown. The caller saves the message.
   */
  public function markOutcomeUnknown(int $time): static;

}
