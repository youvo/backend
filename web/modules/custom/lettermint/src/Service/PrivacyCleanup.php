<?php

namespace Drupal\lettermint\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Removes the personal data from Lettermint messages and events.
 *
 * Messages lose their user, email, bounce reason and idempotency key, which
 * may name the user. Processed events lose their recipient, user agent,
 * payload and destination URL, which may carry a personal token. Everything
 * else stays for the metrics.
 * Unprocessed events keep their payload, because processing still needs it.
 */
class PrivacyCleanup {

  /**
   * The seconds personal data is kept after a message was accepted.
   */
  const int RETENTION = 2592000;

  /**
   * The number of IDs anonymized in one query.
   */
  const int BATCH_SIZE = 500;

  /**
   * The maximum number of batches in one run.
   */
  const int MAX_BATCHES = 20;

  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Anonymizes all messages of a user and their processed events.
   */
  public function anonymizeUser(int $uid): void {

    $message_ids = $this->database
      ->select('lettermint_message', 'm')
      ->fields('m', ['id'])
      ->condition('m.user', $uid)
      ->execute()
      ->fetchCol();
    if (empty($message_ids)) {
      return;
    }

    $event_ids = $this->database
      ->select('lettermint_event', 'e')
      ->fields('e', ['id'])
      ->condition('e.message', $message_ids, 'IN')
      ->condition('e.processed', 1)
      ->execute()
      ->fetchCol();

    $this->anonymizeMessages($message_ids);
    $this->anonymizeEvents($event_ids);
  }

  /**
   * Anonymizes the messages and processed events past the retention.
   *
   * A message expires by its acceptance, or by its creation when it was never
   * accepted. An event expires with its message, as soon as its message is
   * anonymized, or by its occurrence when it has no message. Messages and
   * events share the batch limit; the next run continues.
   *
   * @param int $now
   *   The current time.
   *
   * @return int
   *   The number of changed rows.
   */
  public function run(int $now): int {

    $cutoff = $now - static::RETENTION;
    $changed = 0;
    $batches = 0;

    while ($batches < static::MAX_BATCHES) {
      $ids = $this->expiredMessageIds($cutoff);
      if (empty($ids)) {
        break;
      }
      $changed += $this->anonymizeMessages($ids);
      $batches++;
    }

    while ($batches < static::MAX_BATCHES) {
      $ids = $this->expiredEventIds($cutoff);
      if (empty($ids)) {
        break;
      }
      $changed += $this->anonymizeEvents($ids);
      $batches++;
    }

    return $changed;
  }

  /**
   * Removes the user, email, bounce reason and idempotency key from messages.
   *
   * @param list<int|string> $ids
   *   The message IDs.
   *
   * @return int
   *   The number of changed rows.
   */
  protected function anonymizeMessages(array $ids): int {

    $changed = $this->database
      ->update('lettermint_message')
      ->fields([
        'user' => NULL,
        'email' => NULL,
        'bounce_reason' => NULL,
        'idempotency_key' => NULL,
      ])
      ->condition('id', $ids, 'IN')
      ->execute();
    $this->entityTypeManager
      ->getStorage('lettermint_message')
      ->resetCache($ids);

    return (int) $changed;
  }

  /**
   * Removes the recipient, user agent, payload and destination URL from events.
   *
   * @param list<int|string> $ids
   *   The event IDs.
   *
   * @return int
   *   The number of changed rows.
   */
  protected function anonymizeEvents(array $ids): int {

    if (empty($ids)) {
      return 0;
    }

    $changed = $this->database
      ->update('lettermint_event')
      ->fields([
        'recipient' => NULL,
        'user_agent' => NULL,
        'payload' => NULL,
        'destination_url' => NULL,
      ])
      ->condition('id', $ids, 'IN')
      ->execute();
    $this->entityTypeManager->getStorage('lettermint_event')->resetCache($ids);

    return (int) $changed;
  }

  /**
   * Gets a batch of expired messages that still hold personal data.
   *
   * @return list<int|string>
   *   The message IDs.
   */
  protected function expiredMessageIds(int $cutoff): array {

    $query = $this->database->select('lettermint_message', 'm');
    $personal = $query->orConditionGroup()
      ->isNotNull('m.user')
      ->isNotNull('m.email')
      ->isNotNull('m.bounce_reason')
      ->isNotNull('m.idempotency_key');
    $expired = 'COALESCE([m].[accepted_at], [m].[created]) < :cutoff';

    return $query
      ->fields('m', ['id'])
      ->condition($personal)
      ->where($expired, [':cutoff' => $cutoff])
      ->orderBy('m.id')
      ->range(0, static::BATCH_SIZE)
      ->execute()
      ->fetchCol();
  }

  /**
   * Gets a batch of expired processed events that still hold personal data.
   *
   * @return list<int|string>
   *   The event IDs.
   */
  protected function expiredEventIds(int $cutoff): array {

    $query = $this->database->select('lettermint_event', 'e');
    $query->leftJoin('lettermint_message', 'm', '[m].[id] = [e].[message]');
    $personal = $query->orConditionGroup()
      ->isNotNull('e.recipient')
      ->isNotNull('e.user_agent')
      ->isNotNull('e.payload')
      ->isNotNull('e.destination_url');
    // An anonymized message has no email; its later events expire at once.
    $anonymized_message = $query->andConditionGroup()
      ->isNotNull('m.id')
      ->isNull('m.email');
    $retention_over = 'COALESCE([m].[accepted_at], [m].[created],'
      . ' [e].[occurred_at]) < :cutoff';
    $expired = $query->orConditionGroup()
      ->where($retention_over, [':cutoff' => $cutoff])
      ->condition($anonymized_message);

    return $query
      ->fields('e', ['id'])
      ->condition('e.processed', 1)
      ->condition($personal)
      ->condition($expired)
      ->orderBy('e.id')
      ->range(0, static::BATCH_SIZE)
      ->execute()
      ->fetchCol();
  }

}
