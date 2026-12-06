<?php

namespace Drupal\lettermint_broadcast\Plugin\QueueWorker;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint_broadcast\BroadcastBatchOutcome;
use Drupal\lettermint_broadcast\BroadcastBuilderManager;
use Drupal\lettermint_broadcast\Plugin\BroadcastBuilder\BroadcastBuilderInterface;
use Drupal\lettermint_broadcast\Service\BroadcastPayloads;
use Drupal\lettermint_broadcast\Service\BroadcastQueue;
use Lettermint\Exceptions\LettermintException;
use Lettermint\Lettermint;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sends a batch of queued broadcast messages through Lettermint.
 *
 * Each message is built once, and its batch item is stored before the first
 * send attempt. Every later attempt resends the stored item with the same
 * idempotency key, so Lettermint sends a message at most once.
 *
 * A failed send settles what its BroadcastBatchOutcome proves: accepted,
 * failed and unknown messages lose their payloads. Its queue action decides
 * about the open ones: they are retried after 1, 5, 15 and then every 60
 * minutes, queued again at once, left in the suspended queue or delayed.
 * A message whose first attempt was UNKNOWN_AFTER seconds ago becomes
 * outcome_unknown instead of backing off again.
 *
 * @see \Drupal\lettermint_broadcast\Service\BroadcastQueue
 */
#[QueueWorker(
  id: 'lettermint_broadcast',
  title: new TranslatableMarkup('Lettermint broadcasts'),
  cron: ['time' => 60],
)]
class BroadcastWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * The seconds before a retry of an unknown outcome, per earlier retries.
   *
   * Retries beyond the list wait as long as the last entry.
   */
  const array RETRY_DELAYS = [60, 300, 900, 3600];

  /**
   * The seconds after a message's first attempt when its outcome stays unknown.
   *
   * It ends retries an hour before the stored payloads and the idempotency
   * window of Lettermint expire.
   */
  const int UNKNOWN_AFTER = 82800;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected BroadcastQueue $broadcastQueue,
    protected BroadcastBuilderManager $builderManager,
    protected LettermintClientFactory $clientFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LoggerInterface $logger,
    protected BroadcastPayloads $payloads,
    protected TimeInterface $time,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * Creates the worker.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('lettermint_broadcast.queue'),
      $container->get('plugin.manager.lettermint_broadcast_builder'),
      $container->get('lettermint.client_factory'),
      $container->get('entity_type.manager'),
      $container->get('logger.channel.lettermint'),
      $container->get('lettermint_broadcast.payloads'),
      $container->get('datetime.time'),
    );
  }

  /**
   * Sends the messages of a queue item.
   *
   * A failure other than the queue's own exceptions is logged without its
   * message, which can hold the recipient or the mail, and thrown again as a
   * plain exception, so the item is retried.
   *
   * @param array{messages: int[], builder: string, attempt: int, not_before: int} $data
   *   The item data, as BroadcastQueue documents it.
   */
  public function processItem($data): void {

    try {
      // Only a site with a sending token sends. Elsewhere the items wait.
      $client = $this->clientFactory->get();
      if ($client === NULL || !$this->clientFactory->hasSendingToken()) {
        throw new SuspendQueueException('Lettermint broadcasts need a sending token.');
      }

      $request_time = $this->time->getRequestTime();
      if ($data['not_before'] > $request_time) {
        throw new DelayedRequeueException($data['not_before'] - $request_time);
      }

      $batch = $this->prepareBatch($data['messages'], $data['builder']);
      if ($batch !== []) {
        $outcome = $this->send($client, $batch);
        $this->settle($batch, $data, $outcome);
      }
    }
    catch (SuspendQueueException | DelayedRequeueException $e) {
      throw $e;
    }
    catch (\Throwable $e) {
      $this->logItemFailure($data['messages'], $e);
      throw new \RuntimeException('Processing a Lettermint broadcast item failed; the Lettermint log has the details.');
    }
  }

  /* Prepare. */

  /**
   * Gets the batch items of the messages that are still to be sent.
   *
   * A message is sent while it is queued and has a recipient. Others were
   * canceled or settled by an earlier attempt: they are skipped, and a
   * payload they still have is deleted. A queued message without recipient
   * was anonymized: it is canceled, so it doesn't wait forever.
   *
   * A message without a stored item is built, but only before its first
   * attempt. Afterwards it may have been accepted already, and a rebuilt
   * item could differ from the one sent: it becomes outcome_unknown.
   *
   * @param int[] $message_ids
   *   The IDs of the messages.
   * @param string $builder_id
   *   The ID of the builder plugin for messages without a stored item.
   *
   * @return list<array{message: \Drupal\lettermint\Entity\LettermintMessageInterface, item: array<string, mixed>}>
   *   The messages with their batch items, in the order of the IDs.
   */
  protected function prepareBatch(array $message_ids, string $builder_id): array {

    /** @var \Drupal\lettermint\Entity\LettermintMessageInterface[] $messages */
    $messages = $this->entityTypeManager
      ->getStorage('lettermint_message')
      ->loadMultiple($message_ids);
    $sendable_messages = [];
    $skipped_uuids = [];
    foreach ($messages as $message) {
      $queued = $message->getStatus() === LettermintMessageInterface::STATUS_QUEUED;
      if ($queued && $message->getEmail() !== NULL) {
        $sendable_messages[$message->uuid()] = $message;
        continue;
      }
      if ($queued) {
        $message->set('status', LettermintMessageInterface::STATUS_CANCELED)
          ->save();
      }
      $skipped_uuids[] = $message->uuid();
    }
    if ($skipped_uuids !== []) {
      $this->payloads->delete($skipped_uuids);
    }
    if ($sendable_messages === []) {
      return [];
    }

    $items = $this->payloads->getMultiple(array_keys($sendable_messages));
    $request_time = $this->time->getRequestTime();
    $builder = NULL;
    $lost_ids = [];
    foreach (array_diff_key($sendable_messages, $items) as $uuid => $message) {
      if ($message->getAttemptedAt() !== NULL) {
        $message->markOutcomeUnknown($request_time)->save();
        $lost_ids[] = $message->id();
        continue;
      }
      /** @var \Drupal\lettermint_broadcast\Plugin\BroadcastBuilder\BroadcastBuilderInterface $builder */
      $builder ??= $this->builderManager->createInstance($builder_id);
      $item = $this->build($message, $builder);
      if ($item !== NULL) {
        $items[$uuid] = $item;
      }
    }
    if ($lost_ids !== []) {
      $this->logger
        ->error('The broadcast messages @ids have no stored payload after a send attempt; their outcome is unknown.', [
          '@ids' => implode(', ', $lost_ids),
        ]);
    }

    $batch = [];
    foreach ($sendable_messages as $uuid => $message) {
      if (isset($items[$uuid])) {
        $batch[] = ['message' => $message, 'item' => $items[$uuid]];
      }
    }
    return $batch;
  }

  /**
   * Builds and stores the batch item of a message.
   *
   * A builder that throws fails only this message.
   *
   * @return array<string, mixed>|null
   *   The batch item, or NULL when the builder failed.
   */
  protected function build(LettermintMessageInterface $message, BroadcastBuilderInterface $builder): ?array {

    if ($message->getIdempotencyKey() === NULL) {
      $message->set('idempotency_key', 'message-' . $message->uuid());
    }

    try {
      $content = $builder->build($message);
    }
    catch (\Throwable $e) {
      $message->markFailedToSend()->save();
      $this->logFailure($message, $e);
      return NULL;
    }

    // Saves the key and the tags the builder added before the first attempt.
    $message->save();
    $item = [
      'idempotency_key' => $message->getIdempotencyKey(),
      'route' => $message->getRouteId(),
      'from' => $content->from,
      'to' => [$message->getEmail()],
      'subject' => $content->subject,
      'html' => $content->html,
      'text' => $content->text,
      'metadata' => ['message' => $message->uuid()],
      'tags' => $message->getTags(),
      'settings' => [
        'track_opens' => $message->tracksOpens(),
        'track_clicks' => $message->tracksClicks(),
      ],
    ];
    if ($content->text === NULL) {
      unset($item['text']);
    }
    $this->payloads->set($message->uuid(), $item);
    return $item;
  }

  /* Send and settle. */

  /**
   * Sends a batch and tells what its result proves about each message.
   *
   * Records the first attempt on every message right before the request.
   *
   * @param \Lettermint\Lettermint $client
   *   The client with the sending token.
   * @param list<array{message: \Drupal\lettermint\Entity\LettermintMessageInterface, item: array<string, mixed>}> $batch
   *   The messages with their batch items.
   */
  protected function send(Lettermint $client, array $batch): BroadcastBatchOutcome {

    $request_time = $this->time->getRequestTime();
    foreach ($batch as $entry) {
      $entry['message']->markAttempted($request_time)->save();
    }

    $items = array_column($batch, 'item');
    try {
      $responses = $client->emails->sendBatch($items);
    }
    catch (LettermintException $e) {
      return BroadcastBatchOutcome::fromException($e, array_column($items, 'idempotency_key'));
    }

    return BroadcastBatchOutcome::fromResponses($responses);
  }

  /**
   * Settles the messages of a batch by its outcome and runs its queue action.
   *
   * Accepted, failed and unknown messages are saved and lose their payloads.
   * QUEUE_DELAY and QUEUE_SUSPEND throw after that and leave the open ones in
   * the item.
   *
   * @param list<array{message: \Drupal\lettermint\Entity\LettermintMessageInterface, item: array<string, mixed>}> $batch
   *   The messages with their batch items.
   * @param array{messages: int[], builder: string, attempt: int, not_before: int} $data
   *   The item data.
   * @param \Drupal\lettermint_broadcast\BroadcastBatchOutcome $outcome
   *   What the result of the send proves.
   */
  protected function settle(array $batch, array $data, BroadcastBatchOutcome $outcome): void {

    $request_time = $this->time->getRequestTime();
    $backoff = $outcome->queueAction === BroadcastBatchOutcome::QUEUE_BACKOFF;

    $counts = ['accepted' => 0, 'failed' => 0, 'unknown' => 0];
    $settled_uuids = [];
    $open_ids = [];
    foreach ($batch as $index => $entry) {
      $message = $entry['message'];
      if (array_key_exists($index, $outcome->accepted)) {
        $message->markAccepted($outcome->accepted[$index], $request_time);
        $counts['accepted']++;
      }
      elseif (in_array($index, $outcome->failed, TRUE)) {
        $message->markFailedToSend();
        $counts['failed']++;
      }
      elseif (in_array($index, $outcome->unknown, TRUE) || ($backoff && $this->isGivenUp($message, $request_time))) {
        $message->markOutcomeUnknown($request_time);
        $counts['unknown']++;
      }
      else {
        $open_ids[] = (int) $message->id();
        continue;
      }
      $message->save();
      $settled_uuids[] = $message->uuid();
    }
    $this->payloads->delete($settled_uuids);

    if ($outcome->exception !== NULL && $outcome->queueAction !== BroadcastBatchOutcome::QUEUE_DELAY) {
      $pure_backoff = $backoff && count($open_ids) === count($batch);
      $level = $pure_backoff ? LogLevel::WARNING : LogLevel::ERROR;
      $this->logOutcome($batch, $outcome, $counts, count($open_ids), $level);
    }

    if ($outcome->queueAction === BroadcastBatchOutcome::QUEUE_BACKOFF) {
      $last_delay = count(static::RETRY_DELAYS) - 1;
      $delay = static::RETRY_DELAYS[min($data['attempt'], $last_delay)];
      $this->broadcastQueue
        ->enqueue($open_ids, $data['builder'], $data['attempt'] + 1, $request_time + $delay);
    }
    elseif ($outcome->queueAction === BroadcastBatchOutcome::QUEUE_REQUEUE) {
      $this->broadcastQueue
        ->enqueue($open_ids, $data['builder'], $data['attempt']);
    }
    elseif ($outcome->queueAction === BroadcastBatchOutcome::QUEUE_DELAY) {
      throw new DelayedRequeueException($outcome->delay);
    }
    elseif ($outcome->queueAction === BroadcastBatchOutcome::QUEUE_SUSPEND) {
      throw new SuspendQueueException('Lettermint rejected a broadcast batch.');
    }
  }

  /**
   * Checks whether a message's outcome stays unknown instead of backing off.
   *
   * Retries end UNKNOWN_AFTER seconds after the message's first attempt.
   */
  protected function isGivenUp(LettermintMessageInterface $message, int $request_time): bool {
    return $request_time - (int) $message->getAttemptedAt() > static::UNKNOWN_AFTER;
  }

  /* Logging. */

  /**
   * Logs a builder failure.
   *
   * Leaves out the exception message, which may contain the recipient or the
   * mail content.
   */
  protected function logFailure(LettermintMessageInterface $message, \Throwable $e): void {
    $this->logger
      ->error('Building the broadcast message @id failed: @class in @file:@line.', [
        '@id' => $message->id(),
        '@class' => $e::class,
        '@file' => $e->getFile(),
        '@line' => $e->getLine(),
      ]);
  }

  /**
   * Logs a failure of a queue item.
   *
   * Leaves out the exception message: a failed save or store lists its
   * arguments, and those include the recipient or the mail content.
   *
   * @param int[] $message_ids
   *   The IDs of the item's messages.
   * @param \Throwable $e
   *   The exception.
   */
  protected function logItemFailure(array $message_ids, \Throwable $e): void {
    $this->logger
      ->error('Processing the broadcast messages @ids failed: @class in @file:@line.', [
        '@ids' => implode(', ', $message_ids),
        '@class' => $e::class,
        '@file' => $e->getFile(),
        '@line' => $e->getLine(),
      ]);
  }

  /**
   * Logs the outcome of a failed send.
   *
   * Leaves out the exception message and the details of the response: an
   * API error can echo the recipient or the mail content.
   *
   * @param list<array{message: \Drupal\lettermint\Entity\LettermintMessageInterface, item: array<string, mixed>}> $batch
   *   The messages with their batch items.
   * @param \Drupal\lettermint_broadcast\BroadcastBatchOutcome $outcome
   *   What the result of the send proves.
   * @param array{accepted: int, failed: int, unknown: int} $counts
   *   The numbers of messages settled per group.
   * @param int $open_count
   *   The number of messages left open for the queue action.
   * @param string $level
   *   The log level.
   */
  protected function logOutcome(array $batch, BroadcastBatchOutcome $outcome, array $counts, int $open_count, string $level): void {

    $message_ids = [];
    foreach ($batch as $entry) {
      $message_ids[] = $entry['message']->id();
    }
    $status = $outcome->status();
    $response = $status === NULL ? 'no response' : 'HTTP ' . $status . ', error code ' . ($outcome->errorCode() ?? 'none');

    $this->logger
      ->log($level, 'Sending a broadcast batch of @count messages failed: @class (@response). Accepted @accepted, failed @failed, unknown @unknown, @open open, queue action @action. Messages: @ids.', [
        '@count' => count($batch),
        '@class' => $outcome->exception ? $outcome->exception::class : 'none',
        '@response' => $response,
        '@accepted' => $counts['accepted'],
        '@failed' => $counts['failed'],
        '@unknown' => $counts['unknown'],
        '@open' => $open_count,
        '@action' => $outcome->queueAction ?? 'none',
        '@ids' => implode(', ', $message_ids),
      ]);
  }

}
