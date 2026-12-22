<?php

namespace Drupal\lettermint\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\ConditionInterface;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\user\UserInterface;

/**
 * Removes the personal data from Lettermint messages and events.
 *
 * Messages lose their user, email, bounce reason and idempotency key, which
 * may name the user. Events lose their recipient, user agent, payload,
 * destination URL, which may carry a personal token, and anchor text, which
 * may be personalized. Everything else stays for the metrics. An event that
 * still waits for its processing keeps its data until the retention is over;
 * then it counts as failed, because nothing is left to process.
 */
class PrivacyCleanup {

  /**
   * The seconds personal data is kept after a message was accepted.
   */
  const int RETENTION = 30 * 86400;

  /**
   * The number of IDs anonymized in one query.
   */
  const int BATCH_SIZE = 500;

  /**
   * The seconds one run may take, as long as expired rows are left.
   *
   * Like the time core's cron gives a queue. A run stops after the batch
   * that passes it.
   */
  const int TIME_LIMIT = 15;

  /**
   * The error of an event whose data expired before it was processed.
   */
  const string EXPIRED_ERROR = 'The data expired before the event was processed.';

  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TimeInterface $time,
  ) {}

  /**
   * Anonymizes all messages of a user and their settled events.
   *
   * Settled events are processed or failed. One that still waits for its
   * processing is anonymized by a later run().
   *
   * Events without a message, such as suppression events or events of mail
   * sent without our metadata, are found by the user's addresses: the
   * account's and those of their messages.
   */
  public function anonymizeUser(UserInterface $account): void {

    $messages = $this->database
      ->select('lettermint_message', 'm')
      ->fields('m', ['id', 'email'])
      ->condition('m.user', $account->id())
      ->execute()
      ->fetchAllKeyed();
    $message_ids = array_keys($messages);
    // As given and lowercased: not every database compares case-insensitively.
    $addresses = [];
    foreach ([$account->getEmail(), ...array_values($messages)] as $address) {
      if ($address) {
        $addresses[$address] = $address;
        $addresses[mb_strtolower($address)] = mb_strtolower($address);
      }
    }
    $addresses = array_values($addresses);
    if ($message_ids === [] && $addresses === []) {
      return;
    }

    $query = $this->database->select('lettermint_event', 'e');
    $owned = $query->orConditionGroup();
    if ($message_ids !== []) {
      $owned->condition('e.message', $message_ids, 'IN');
    }
    if ($addresses !== []) {
      $unlinked = $query->andConditionGroup()
        ->isNull('e.message')
        ->condition('e.recipient', $addresses, 'IN');
      $owned->condition($unlinked);
    }
    $event_ids = $query
      ->fields('e', ['id'])
      ->condition($this->settledCondition($query))
      ->condition($owned)
      ->execute()
      ->fetchCol();

    $this->anonymizeMessages($message_ids);
    $this->anonymizeEvents($event_ids);
  }

  /**
   * Anonymizes the messages and events past the retention.
   *
   * A message expires by its acceptance, or by its creation when it was never
   * accepted. An event expires with its message, as soon as its message is
   * anonymized, or by its occurrence when it has no message. A run works in
   * batches until nothing expired is left or TIME_LIMIT is used up; messages
   * go first, and the next run continues.
   *
   * @param int $now
   *   The current time.
   *
   * @return bool
   *   TRUE when nothing expired is left, FALSE when the time ran out.
   */
  public function run(int $now): bool {

    $cutoff = $now - static::RETENTION;
    $deadline = $this->time->getCurrentMicroTime() + static::TIME_LIMIT;
    do {
      $message_ids = $this->expiredMessageIds($cutoff);
      $event_ids = $message_ids === [] ? $this->expiredEventIds($cutoff) : [];
      if ($message_ids === [] && $event_ids === []) {
        return TRUE;
      }
      $this->anonymizeMessages($message_ids);
      $this->anonymizeEvents($event_ids);
    } while ($this->time->getCurrentMicroTime() < $deadline);

    return FALSE;
  }

  /* Anonymization. */

  /**
   * Removes the user, email, bounce reason and idempotency key from messages.
   *
   * @param list<int|string> $ids
   *   The message IDs.
   */
  protected function anonymizeMessages(array $ids): void {

    if ($ids === []) {
      return;
    }

    $this->database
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
  }

  /**
   * Removes the recipient, user agent, payload, link URL and text from events.
   *
   * An event that still waited for its processing gets an error, so it shows
   * as failed instead of being processed without its data.
   *
   * @param list<int|string> $ids
   *   The event IDs.
   */
  protected function anonymizeEvents(array $ids): void {

    if ($ids === []) {
      return;
    }

    $this->database
      ->update('lettermint_event')
      ->fields(['error' => static::EXPIRED_ERROR])
      ->condition('id', $ids, 'IN')
      ->condition('processed', 0)
      ->isNull('error')
      ->execute();
    $this->database
      ->update('lettermint_event')
      ->fields([
        'recipient' => NULL,
        'user_agent' => NULL,
        'payload' => NULL,
        'destination_url' => NULL,
        'anchor_text' => NULL,
      ])
      ->condition('id', $ids, 'IN')
      ->execute();
    $this->entityTypeManager->getStorage('lettermint_event')->resetCache($ids);
  }

  /* Expired rows. */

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
   * Gets a batch of expired events that still hold personal data.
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
      ->isNotNull('e.destination_url')
      ->isNotNull('e.anchor_text');
    // An anonymized message has no email; its later events expire at once.
    $anonymized_message = $query->andConditionGroup()
      ->isNotNull('m.id')
      ->isNull('m.email')
      ->condition($this->settledCondition($query));
    $retention_over = 'COALESCE([m].[accepted_at], [m].[created],'
      . ' [e].[occurred_at]) < :cutoff';
    $expired = $query->orConditionGroup()
      ->where($retention_over, [':cutoff' => $cutoff])
      ->condition($anonymized_message);

    return $query
      ->fields('e', ['id'])
      ->condition($personal)
      ->condition($expired)
      ->orderBy('e.id')
      ->range(0, static::BATCH_SIZE)
      ->execute()
      ->fetchCol();
  }

  /**
   * Builds the condition for events that no processing waits for.
   *
   * A failed event stays unprocessed, but is never retried.
   */
  protected function settledCondition(SelectInterface $query): ConditionInterface {
    return $query->orConditionGroup()
      ->condition('e.processed', 1)
      ->isNotNull('e.error');
  }

}
