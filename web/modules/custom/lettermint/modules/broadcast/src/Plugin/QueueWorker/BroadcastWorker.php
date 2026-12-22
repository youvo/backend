<?php

namespace Drupal\lettermint_broadcast\Plugin\QueueWorker;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint\Service\MessageLock;
use Drupal\lettermint_broadcast\BroadcastBatchOutcome;
use Drupal\lettermint_broadcast\BroadcastBuilderManager;
use Drupal\lettermint_broadcast\Plugin\BroadcastBuilder\BroadcastBuilderInterface;
use Drupal\lettermint_broadcast\Service\BroadcastPayloads;
use Drupal\lettermint_broadcast\Service\BroadcastQueue;
use Drupal\lettermint_broadcast\Service\LocalTestMailerInterface;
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
 * A cancel and an account deletion change a message with a database update
 * at any time. So the worker checks the stored row again before it saves a
 * loaded copy, marks first attempts with a conditional update, and settles
 * fresh, locked copies after the request.
 *
 * A failed send settles what its BroadcastBatchOutcome proves: accepted,
 * failed and unknown messages lose their payloads. Its queue action decides
 * about the open ones: they are retried after 1, 5, 15 and then every 60
 * minutes, queued again at once, left in the suspended queue or delayed.
 * A message whose first attempt was UNKNOWN_AFTER seconds ago becomes
 * outcome_unknown instead of backing off again. An attempt that suspends
 * the queue (401, 403, missing route) was refused and doesn't count as the
 * first.
 *
 * A site without a sending token sends nothing. A development site may set
 * $settings['lettermint']['deliver_tests_locally'] = TRUE: test messages then
 * go through the site's mailer, e.g. to Mailpit, and other items wait.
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
  const int UNKNOWN_AFTER = 23 * 3600;

  /**
   * The seconds an item of real messages waits on a site that delivers tests.
   */
  const int LOCAL_DELAY = 3600;

  /**
   * The seconds an item waits while another runner sends its messages.
   */
  const int OTHER_RUNNER_DELAY = 60;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected BroadcastQueue $broadcastQueue,
    protected BroadcastBuilderManager $builderManager,
    protected LettermintClientFactory $clientFactory,
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LocalTestMailerInterface $localTestMailer,
    protected LoggerInterface $logger,
    protected MessageLock $messageLock,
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
      $container->get('database'),
      $container->get('entity_type.manager'),
      $container->get('lettermint_broadcast.local_test_mailer'),
      $container->get('logger.channel.lettermint'),
      $container->get('lettermint.message_lock'),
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
        $settings = Settings::get('lettermint', []);
        if (!empty($settings['deliver_tests_locally'])) {
          $this->deliverLocally($data);
          return;
        }
        throw new SuspendQueueException('Lettermint broadcasts need a sending token.');
      }

      $request_time = $this->time->getRequestTime();
      if ($data['not_before'] > $request_time) {
        throw new DelayedRequeueException($data['not_before'] - $request_time);
      }

      $batch = $this->prepareBatch($data['messages'], $data['builder']);
      $batch = $this->recordFirstAttempts($batch, $request_time);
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
   * item could differ from the one sent: it becomes outcome_unknown, or
   * accepted when Lettermint reported its message ID.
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
    $unbuilt_messages = array_diff_key($sendable_messages, $items);
    $request_time = $this->time->getRequestTime();
    $lost_ids = [];
    // Saved before any build, while the loaded copies are fresh.
    foreach ($unbuilt_messages as $uuid => $message) {
      if ($message->getAttemptedAt() !== NULL) {
        if ($this->markUnconfirmed($message, $request_time) === 'unknown') {
          $lost_ids[] = $message->id();
        }
        $message->save();
        unset($unbuilt_messages[$uuid]);
      }
    }
    if ($lost_ids !== []) {
      $this->logger
        ->error('The broadcast messages @ids have no stored payload after a send attempt; their outcome is unknown.', [
          '@ids' => implode(', ', $lost_ids),
        ]);
    }

    $builder = NULL;
    foreach ($unbuilt_messages as $uuid => $message) {
      /** @var \Drupal\lettermint_broadcast\Plugin\BroadcastBuilder\BroadcastBuilderInterface $builder */
      $builder ??= $this->builderManager->createInstance($builder_id);
      $item = $this->build($message, $builder);
      if ($item !== NULL) {
        $items[$uuid] = $item;
      }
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
   * A builder that throws fails only this message. A message that was
   * canceled or anonymized while it was built is dropped unsaved.
   *
   * @return array<string, mixed>|null
   *   The batch item, or NULL when the builder failed or the message was
   *   dropped.
   */
  protected function build(LettermintMessageInterface $message, BroadcastBuilderInterface $builder): ?array {

    if ($message->getIdempotencyKey() === NULL) {
      $message->set('idempotency_key', 'message-' . $message->uuid());
    }

    try {
      $content = $builder->build($message);
    }
    catch (\Throwable $e) {
      $this->logBuildFailure($message, $e);
      $content = NULL;
    }

    // Saves the key and the tags the builder added before the first attempt.
    $saved = $this->saveIfSendable($message, $content === NULL);
    if (!$saved || $content === NULL) {
      return NULL;
    }
    $item = [
      'idempotency_key' => $message->getIdempotencyKey(),
      'route' => $message->getRouteSlug(),
      'from' => $content->from,
      'to' => [$message->getEmail()],
      'subject' => $content->subject,
      'html' => $content->html,
      'text' => $content->text,
      'headers' => $content->headers,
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
    // Lettermint expects an object; an empty array would be a list.
    if ($content->headers === []) {
      unset($item['headers']);
    }
    $this->payloads->set($message->uuid(), $item);
    return $item;
  }

  /**
   * Saves a built message unless its stored row changed meanwhile.
   *
   * A cancel or an account deletion while the message was built changed the
   * row with a database update, and saving the loaded copy would undo it.
   * The row stays locked from the check to the save, so such an update waits
   * for the save. A message that lost its recipient is canceled, so it
   * doesn't wait forever; one that another runner attempted is left to it.
   *
   * @param \Drupal\lettermint\Entity\LettermintMessageInterface $message
   *   The message.
   * @param bool $build_failed
   *   Whether the builder failed; then the message is saved as failed.
   *
   * @return bool
   *   TRUE when the message was saved.
   */
  protected function saveIfSendable(LettermintMessageInterface $message, bool $build_failed): bool {

    $transaction = $this->database->startTransaction();
    try {
      $query = $this->database->select('lettermint_message', 'm');
      $query->fields('m', ['status', 'email', 'attempted_at'])
        ->condition('m.id', $message->id());
      // Core types forUpdate() as returning a condition, so it ends no chain.
      $query->forUpdate();
      $stored_row = $query->execute()->fetchObject();
      $unsent = $stored_row !== FALSE
        && $stored_row->status === LettermintMessageInterface::STATUS_QUEUED
        && $stored_row->attempted_at === NULL;
      $sendable = $unsent && $stored_row->email !== NULL;
      if ($sendable && $build_failed) {
        $message->markFailedToSend()->save();
      }
      elseif ($sendable) {
        $message->save();
      }
      elseif ($unsent) {
        $this->cancelWithoutRecipient([(int) $message->id()]);
      }
      $transaction->commitOrRelease();
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }

    return $sendable;
  }

  /**
   * Cancels messages that are still queued but lost their recipient.
   *
   * A conditional update, so a row that changed otherwise stays as it is.
   *
   * @param int[] $message_ids
   *   The IDs of the messages.
   */
  protected function cancelWithoutRecipient(array $message_ids): void {
    $this->database
      ->update('lettermint_message')
      ->fields(['status' => LettermintMessageInterface::STATUS_CANCELED])
      ->condition('id', $message_ids, 'IN')
      ->condition('status', LettermintMessageInterface::STATUS_QUEUED)
      ->isNull('email')
      ->execute();
    $this->entityTypeManager
      ->getStorage('lettermint_message')
      ->resetCache($message_ids);
  }

  /* Send and settle. */

  /**
   * Marks the first attempt of the messages that are still to be sent.
   *
   * One conditional update sets attempted_at on the messages that are still
   * queued with a recipient and were never attempted. A message it misses was
   * canceled or anonymized since it was built: it leaves the batch and loses
   * its payload, and one without recipient is canceled. Messages attempted
   * before are retries and stay. The loaded copies keep their old
   * attempted_at; settle() reloads them.
   *
   * A missed message that is still queued was just attempted by another
   * runner, which claimed the item again after its lease ended. That runner
   * needs the stored payload for a retry, and the item in case it fails, so
   * the payload stays and the item is delayed. The messages this run marked
   * are not sent then, so they lose the mark and can still be canceled.
   *
   * @param list<array{message: \Drupal\lettermint\Entity\LettermintMessageInterface, item: array<string, mixed>}> $batch
   *   The messages with their batch items.
   * @param int $request_time
   *   The time of the attempt.
   *
   * @return list<array{message: \Drupal\lettermint\Entity\LettermintMessageInterface, item: array<string, mixed>}>
   *   The messages to send, with their batch items.
   */
  protected function recordFirstAttempts(array $batch, int $request_time): array {

    $first_attempt_ids = [];
    foreach ($batch as $entry) {
      if ($entry['message']->getAttemptedAt() === NULL) {
        $first_attempt_ids[] = (int) $entry['message']->id();
      }
    }
    if ($first_attempt_ids === []) {
      return $batch;
    }

    $this->database
      ->update('lettermint_message')
      ->fields(['attempted_at' => $request_time])
      ->condition('id', $first_attempt_ids, 'IN')
      ->condition('status', LettermintMessageInterface::STATUS_QUEUED)
      ->isNotNull('email')
      ->isNull('attempted_at')
      ->execute();
    $attempted_ids = $this->database
      ->select('lettermint_message', 'm')
      ->fields('m', ['id'])
      ->condition('m.id', $first_attempt_ids, 'IN')
      ->condition('m.attempted_at', $request_time)
      ->execute()
      ->fetchCol();
    $attempted_ids = array_map('intval', $attempted_ids);
    $this->entityTypeManager
      ->getStorage('lettermint_message')
      ->resetCache($first_attempt_ids);

    $sendable_batch = [];
    $dropped_ids = [];
    $dropped_uuids = [];
    foreach ($batch as $entry) {
      $message = $entry['message'];
      $message_id = (int) $message->id();
      $dropped = in_array($message_id, $first_attempt_ids, TRUE)
        && !in_array($message_id, $attempted_ids, TRUE);
      if ($dropped) {
        $dropped_ids[] = $message_id;
        $dropped_uuids[] = $message->uuid();
        continue;
      }
      $sendable_batch[] = $entry;
    }
    if ($dropped_ids !== []) {
      $this->cancelWithoutRecipient($dropped_ids);
      $attempted_elsewhere = $this->database
        ->select('lettermint_message', 'm')
        ->fields('m', ['uuid'])
        ->condition('m.id', $dropped_ids, 'IN')
        ->condition('m.status', LettermintMessageInterface::STATUS_QUEUED)
        ->execute()
        ->fetchCol();
      $this->payloads
        ->delete(array_diff($dropped_uuids, $attempted_elsewhere));
      if ($attempted_elsewhere !== []) {
        $this->forgetAttempts($attempted_ids, $request_time);
        throw new DelayedRequeueException(static::OTHER_RUNNER_DELAY);
      }
    }
    return $sendable_batch;
  }

  /**
   * Sends a batch and tells what its result proves about each message.
   *
   * The first attempts are marked already, by recordFirstAttempts().
   *
   * @param \Lettermint\Lettermint $client
   *   The client with the sending token.
   * @param list<array{message: \Drupal\lettermint\Entity\LettermintMessageInterface, item: array<string, mixed>}> $batch
   *   The messages with their batch items.
   */
  protected function send(Lettermint $client, array $batch): BroadcastBatchOutcome {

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
   * Each message is loaded again with its row locked: an account deletion or
   * a webhook event during the request changed the row, and saving the copy
   * from before would undo that. A cancel no longer applies to attempted
   * messages.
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
      $message_id = (int) $entry['message']->id();
      $settle = fn (LettermintMessageInterface $message): string => $this->settleMessage($message, $index, $outcome, $request_time);
      $result = $this->messageLock->withMessage($message_id, $settle);
      if ($result === 'open') {
        $open_ids[] = $message_id;
      }
      elseif ($result !== NULL) {
        $counts[$result]++;
        $settled_uuids[] = $entry['message']->uuid();
      }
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
      $this->forgetAttempts($open_ids, $request_time);
      throw new SuspendQueueException('Lettermint refused a broadcast batch.');
    }
  }

  /**
   * Settles one message of a batch, unless it stays open.
   *
   * @param \Drupal\lettermint\Entity\LettermintMessageInterface $message
   *   The stored message.
   * @param int $index
   *   The index of the message in the batch.
   * @param \Drupal\lettermint_broadcast\BroadcastBatchOutcome $outcome
   *   What the result of the send proves.
   * @param int $request_time
   *   The time of this attempt.
   *
   * @return 'accepted'|'failed'|'unknown'|'open'
   *   What became of the message.
   */
  protected function settleMessage(LettermintMessageInterface $message, int $index, BroadcastBatchOutcome $outcome, int $request_time): string {

    $given_up = $outcome->queueAction === BroadcastBatchOutcome::QUEUE_BACKOFF
      && $this->isGivenUp($message, $request_time);
    if (array_key_exists($index, $outcome->accepted)) {
      $message->markAccepted($outcome->accepted[$index], $request_time);
      $result = 'accepted';
    }
    elseif (in_array($index, $outcome->failed, TRUE)) {
      $message->markFailedToSend();
      $result = 'failed';
    }
    elseif (in_array($index, $outcome->unknown, TRUE) || $given_up) {
      $result = $this->markUnconfirmed($message, $request_time);
    }
    else {
      return 'open';
    }

    $message->save();
    return $result;
  }

  /**
   * Marks a message whose send result doesn't tell whether it was accepted.
   *
   * A webhook event may have stored the Lettermint message ID meanwhile,
   * which proves that it was. The caller saves the message.
   *
   * @return 'accepted'|'unknown'
   *   The new state.
   */
  protected function markUnconfirmed(LettermintMessageInterface $message, int $request_time): string {
    if (!empty($message->getMessageId())) {
      $message->markAccepted(NULL, $request_time);
      return 'accepted';
    }
    $message->markOutcomeUnknown($request_time);
    return 'unknown';
  }

  /**
   * Checks whether a message's outcome stays unknown instead of backing off.
   *
   * Retries end UNKNOWN_AFTER seconds after the message's first attempt.
   */
  protected function isGivenUp(LettermintMessageInterface $message, int $request_time): bool {
    return $request_time - (int) $message->getAttemptedAt() > static::UNKNOWN_AFTER;
  }

  /**
   * Clears the first attempt of messages that Lettermint can't have accepted.
   *
   * Either the item was delayed before its request, or the request was
   * refused: a suspending outcome (401, 403 or a missing route) proves that
   * Lettermint refused the open messages. So an open message first
   * attempted by this request counts as never attempted: its retries don't
   * run out after UNKNOWN_AFTER, and once its payload expires it is built
   * again instead of becoming outcome_unknown. Messages attempted before
   * keep their time: an earlier attempt may have been accepted.
   *
   * @param int[] $message_ids
   *   The IDs of the open messages.
   * @param int $request_time
   *   The time of this attempt.
   */
  protected function forgetAttempts(array $message_ids, int $request_time): void {
    if ($message_ids === []) {
      return;
    }
    $this->database
      ->update('lettermint_message')
      ->fields(['attempted_at' => NULL])
      ->condition('id', $message_ids, 'IN')
      ->condition('attempted_at', $request_time)
      ->execute();
    $this->entityTypeManager
      ->getStorage('lettermint_message')
      ->resetCache($message_ids);
  }

  /* Local delivery. */

  /**
   * Delivers the test messages of an item through the site's mailer.
   *
   * The messages are built and settled as for Lettermint, so the mail shows
   * what a real send would. An item with other messages waits.
   *
   * @param array{messages: int[], builder: string, attempt: int, not_before: int} $data
   *   The item data.
   */
  protected function deliverLocally(array $data): void {

    $real_count = $this->database
      ->select('lettermint_message', 'm')
      ->condition('m.id', $data['messages'], 'IN')
      ->condition('m.test', 0)
      ->countQuery()
      ->execute()
      ->fetchField();
    if ((int) $real_count > 0) {
      throw new DelayedRequeueException(static::LOCAL_DELAY);
    }

    $request_time = $this->time->getRequestTime();
    $batch = $this->prepareBatch($data['messages'], $data['builder']);
    $batch = $this->recordFirstAttempts($batch, $request_time);
    $accepted = [];
    foreach ($batch as $index => $entry) {
      $item = $entry['item'];
      $this->localTestMailer
        ->send($item['from'], $item['to'], $item['subject'], $item['html'], $item['text'] ?? NULL);
      $accepted[$index] = NULL;
    }
    if ($batch !== []) {
      $this->settle($batch, $data, new BroadcastBatchOutcome(accepted: $accepted));
    }
  }

  /* Logging. */

  /**
   * Logs a builder failure.
   *
   * Leaves out the exception message, which may contain the recipient or the
   * mail content.
   */
  protected function logBuildFailure(LettermintMessageInterface $message, \Throwable $e): void {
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
