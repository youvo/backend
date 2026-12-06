<?php

namespace Drupal\lettermint_broadcast\Service;

use Drupal\Core\Queue\QueueFactory;

/**
 * Puts the messages of a broadcast into the queue in batches.
 *
 * Each queue item holds the data:
 * - messages: The IDs of at most BATCH_SIZE Lettermint messages.
 * - builder: The ID of the broadcast builder plugin that renders them.
 * - attempt: The number of send attempts so far.
 * - first_attempt: The timestamp of the first send attempt, or NULL.
 * - not_before: The timestamp before which the item is not processed again.
 */
class BroadcastQueue {

  /**
   * The maximum number of messages in one queue item and one batch.
   */
  const int BATCH_SIZE = 500;

  /**
   * The name of the queue and of its worker.
   */
  const string QUEUE = 'lettermint_broadcast';

  public function __construct(
    protected QueueFactory $queueFactory,
  ) {}

  /**
   * Enqueues messages for sending, in items of at most BATCH_SIZE.
   *
   * A broadcast's owner passes only the messages and the builder. The worker
   * also passes the attempt fields when it queues open messages again.
   *
   * @param int[] $message_ids
   *   The IDs of the Lettermint messages; none enqueues nothing.
   * @param string $builder_id
   *   The ID of the broadcast builder plugin.
   * @param int $attempt
   *   The number of send attempts so far.
   * @param int|null $first_attempt
   *   The timestamp of the first send attempt, or NULL.
   * @param int $not_before
   *   The timestamp before which the items are not processed.
   */
  public function enqueue(array $message_ids, string $builder_id, int $attempt = 0, ?int $first_attempt = NULL, int $not_before = 0): void {
    $queue = $this->queueFactory->get(static::QUEUE);
    foreach (array_chunk($message_ids, static::BATCH_SIZE) as $batch) {
      $queue->createItem([
        'messages' => $batch,
        'builder' => $builder_id,
        'attempt' => $attempt,
        'first_attempt' => $first_attempt,
        'not_before' => $not_before,
      ]);
    }
  }

}
