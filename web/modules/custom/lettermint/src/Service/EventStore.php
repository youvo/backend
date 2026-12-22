<?php

namespace Drupal\lettermint\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\lettermint\Entity\LettermintEventInterface;
use Psr\Log\LoggerInterface;

/**
 * Stores each verified Lettermint webhook envelope once.
 */
class EventStore {

  /**
   * The length of the event ID column.
   */
  const int EVENT_ID_LENGTH = 64;

  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LoggerInterface $logger,
    protected TimeInterface $time,
  ) {}

  /**
   * Stores an envelope unless its ID was stored before.
   *
   * The unique key on the event ID decides, not a lookup, so two concurrent
   * deliveries of one envelope can't both be stored.
   *
   * @param array<string, mixed> $envelope
   *   The verified webhook envelope.
   *
   * @return \Drupal\lettermint\Entity\LettermintEventInterface|null
   *   The stored event, or NULL for a repeated or unusable envelope.
   */
  public function storeOnce(array $envelope): ?LettermintEventInterface {

    // A NULL never collides in the unique key, so it would not dedupe.
    $event_id = $envelope['id'] ?? NULL;
    if (!is_string($event_id) || $event_id === '') {
      $this->logger
        ->warning('Dropped a @type Lettermint event without an ID.', [
          '@type' => $envelope['event'] ?? 'untyped',
        ]);
      return NULL;
    }
    // A truncated ID could collide with another envelope.
    if (mb_strlen($event_id) > static::EVENT_ID_LENGTH) {
      $this->logger
        ->warning('Dropped the Lettermint event @id: the ID is longer than @length characters.', [
          '@id' => $event_id,
          '@length' => static::EVENT_ID_LENGTH,
        ]);
      return NULL;
    }

    /** @var \Drupal\lettermint\Entity\LettermintEventInterface $stored_event */
    $stored_event = $this->entityTypeManager
      ->getStorage('lettermint_event')
      ->create($this->extract($envelope));
    try {
      $stored_event->save();
    }
    catch (EntityStorageException $e) {
      if ($e->getPrevious() instanceof IntegrityConstraintViolationException) {
        $this->logger
          ->debug('Skipped the repeated Lettermint event @id.', [
            '@id' => $event_id,
          ]);
        return NULL;
      }
      throw $e;
    }
    return $stored_event;
  }

  /**
   * Gets the time the latest webhook event was stored.
   *
   * @return int|null
   *   The time, or NULL when no event was stored yet.
   */
  public function lastReceivedAt(): ?int {
    $created = $this->database
      ->select('lettermint_event', 'e')
      ->orderBy('e.id', 'DESC')
      ->fields('e', ['created'])
      ->range(0, 1)
      ->execute()
      ->fetchField();
    return $created === FALSE ? NULL : (int) $created;
  }

  /* Envelope. */

  /**
   * Extracts the column values from an envelope.
   *
   * Values longer than their column are cut, so that an unexpected value
   * can't make the insert fail and Lettermint retry forever.
   *
   * @param array<string, mixed> $envelope
   *   The webhook envelope.
   *
   * @return array<string, mixed>
   *   The field values of the event.
   */
  protected function extract(array $envelope): array {

    $data = is_array($envelope['data'] ?? NULL) ? $envelope['data'] : [];
    $bot = is_array($data['bot'] ?? NULL) ? $data['bot'] : [];

    // A suppression of an email address names the address as its value.
    $recipient = $data['recipient'] ?? NULL;
    $type = $this->string($envelope['event'] ?? NULL, 64);
    if (str_starts_with((string) $type, 'suppression.') && ($data['type'] ?? NULL) === 'email') {
      $recipient = $data['value'] ?? NULL;
    }

    return [
      'event_id' => $envelope['id'],
      'type' => $type,
      'message_id' => $this->string($data['message_id'] ?? NULL, 64),
      'recipient' => $this->string($recipient, 254),
      'occurred_at' => $this->occurredAt($envelope, $data),
      'tracking_event_id' => $this->string($data['tracking_event_id'] ?? NULL, 64),
      'classification_revision' => $this->integer($data['classification_revision'] ?? NULL),
      'classification' => $this->string($bot['classification'] ?? NULL, 32),
      'counts_for_metrics' => $this->boolean($bot['counts_for_metrics'] ?? NULL) ?? TRUE,
      'destination_url' => $this->string($data['destination_url'] ?? NULL),
      'link_index' => $this->integer($data['link_index'] ?? NULL),
      'anchor_text' => $this->string($data['anchor_text'] ?? NULL, 255),
      'first_click' => $this->boolean($data['first_click'] ?? NULL),
      'device_type' => $this->string($data['device_type'] ?? NULL, 64),
      'client_name' => $this->string($data['client_name'] ?? NULL, 64),
      'user_agent' => $this->string($data['user_agent'] ?? NULL),
      'payload' => Json::encode($envelope),
      'processed' => FALSE,
    ];
  }

  /**
   * Gets the time the event occurred.
   *
   * Engagement events name their time in the data (opened_at, clicked_at,
   * unsubscribed_at); every other event takes the envelope time, then the
   * request time.
   *
   * @param array<string, mixed> $envelope
   *   The webhook envelope.
   * @param array<mixed> $data
   *   The data of the envelope.
   */
  protected function occurredAt(array $envelope, array $data): int {

    $key = match ($envelope['event'] ?? NULL) {
      'message.opened' => 'opened_at',
      'message.clicked' => 'clicked_at',
      'message.unsubscribed' => 'unsubscribed_at',
      default => NULL,
    };
    $time = $key === NULL ? NULL : $this->parseTime($data[$key] ?? NULL);
    if ($time !== NULL) {
      return $time;
    }

    $timestamp = $envelope['timestamp'] ?? NULL;
    if (is_int($timestamp)) {
      return $timestamp;
    }
    return $this->parseTime($timestamp) ?? $this->time->getRequestTime();
  }

  /**
   * Parses an ISO 8601 time to a Unix timestamp.
   */
  protected function parseTime(mixed $value): ?int {
    // Only ISO 8601 dates, since the parser also accepts words like "now".
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T/', $value)) {
      return NULL;
    }
    try {
      return (new \DateTimeImmutable($value))->getTimestamp();
    }
    catch (\Exception) {
      return NULL;
    }
  }

  /* Values. */

  /**
   * Converts a value to a string, cut to a length.
   */
  protected function string(mixed $value, ?int $length = NULL): ?string {
    if (!is_string($value) && !is_int($value) && !is_float($value)) {
      return NULL;
    }
    $value = (string) $value;
    return $length === NULL ? $value : mb_substr($value, 0, $length);
  }

  /**
   * Converts a value to an integer.
   */
  protected function integer(mixed $value): ?int {
    return is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value)) ? (int) $value : NULL;
  }

  /**
   * Converts a value to a boolean.
   */
  protected function boolean(mixed $value): ?bool {
    return $value === NULL ? NULL : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
  }

}
