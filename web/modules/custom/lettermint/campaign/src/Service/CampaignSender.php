<?php

namespace Drupal\lettermint_campaign\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Drupal\Core\Lock\LockAcquiringException;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Session\AccountInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRouteInterface;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint\Service\TrackingPolicy;
use Drupal\lettermint_broadcast\Service\BroadcastQueue;
use Drupal\lettermint_campaign\CampaignAudienceManager;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Plugin\CampaignAudience\CampaignAudienceInterface;

/**
 * Changes the status of campaigns: schedules, starts, settles and cancels.
 *
 * It also finishes the chunks of a sending campaign.
 *
 * It also sends tests of a campaign that is a draft or scheduled.
 *
 * Starting puts the audience's user IDs into the recipients queue in chunks
 * of CHUNK_SIZE; that is the snapshot. The recipients worker turns each chunk
 * into queued broadcast messages. A key-value entry per sending campaign
 * tracks the chunks:
 * - chunks: The number of chunks.
 * - done: The numbers of the chunks whose messages are saved and enqueued.
 *
 * Every status change, and finishing a chunk, runs under a lock per
 * campaign on a freshly loaded campaign, so staff and cron never overwrite
 * each other's status. The edit form saves a loaded copy without the lock;
 * its validation refuses a campaign that is no longer a draft or scheduled.
 *
 * @see \Drupal\lettermint_campaign\Plugin\QueueWorker\CampaignRecipientsWorker
 */
class CampaignSender {

  /**
   * The name of the recipients queue and of its worker.
   */
  const string QUEUE = 'lettermint_campaign_recipients';

  /**
   * The key-value collection of the sending campaigns' chunks.
   */
  const string SENDING_COLLECTION = 'lettermint_campaign.sending';

  /**
   * The number of user IDs in one recipients item.
   */
  const int CHUNK_SIZE = 500;

  /**
   * The ID of the broadcast builder plugin of campaign messages.
   */
  const string BUILDER = 'lettermint_campaign';

  /**
   * The seconds a lock is held at most; starting a large audience takes long.
   */
  const float LOCK_TIMEOUT = 300.0;

  /**
   * The seconds before a recipients item waiting for a lock is retried.
   */
  const int LOCK_RETRY_DELAY = 60;

  /**
   * The number of messages canceled in one update.
   */
  const int CANCEL_BATCH_SIZE = 1000;

  public function __construct(
    protected CampaignAudienceManager $audienceManager,
    protected BroadcastQueue $broadcastQueue,
    protected LettermintClientFactory $clientFactory,
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected KeyValueFactoryInterface $keyValueFactory,
    protected LockBackendInterface $lock,
    protected QueueFactory $queueFactory,
    protected TimeInterface $time,
    protected TrackingPolicy $trackingPolicy,
  ) {}

  /**
   * Schedules a draft campaign.
   *
   * @return bool
   *   TRUE when the campaign was scheduled, FALSE when it is gone.
   *
   * @throws \LogicException
   *   When the campaign is no longer a draft.
   * @throws \Drupal\Core\Lock\LockAcquiringException
   *   When the campaign's lock stays taken.
   */
  public function schedule(CampaignInterface $campaign, int $at): bool {

    $lock_name = static::lockName($campaign);
    if (!$this->waitForLock($lock_name)) {
      throw new LockAcquiringException(sprintf('The lock %s stays taken.', $lock_name));
    }

    try {
      $stored_campaign = $this->loadFresh($campaign);
      if ($stored_campaign === NULL) {
        return FALSE;
      }
      $stored_campaign->schedule($at)->save();
      return TRUE;
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Takes a scheduled campaign back to a draft.
   *
   * @return bool
   *   TRUE when the campaign was unscheduled, FALSE when it is gone.
   *
   * @throws \LogicException
   *   When the campaign is no longer scheduled; cron may have started it.
   * @throws \Drupal\Core\Lock\LockAcquiringException
   *   When the campaign's lock stays taken.
   */
  public function unschedule(CampaignInterface $campaign): bool {

    $lock_name = static::lockName($campaign);
    if (!$this->waitForLock($lock_name)) {
      throw new LockAcquiringException(sprintf('The lock %s stays taken.', $lock_name));
    }

    try {
      $stored_campaign = $this->loadFresh($campaign);
      if ($stored_campaign === NULL) {
        return FALSE;
      }
      $stored_campaign->unschedule()->save();
      return TRUE;
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Starts sending a campaign that is due.
   *
   * Works on a fresh copy: a campaign that is no longer scheduled or not yet
   * due is skipped, as is one whose lock another process holds. The status,
   * the queue items and the key-value entry are written in one transaction,
   * which is committed before the lock is released.
   *
   * @return bool
   *   TRUE when the campaign started sending.
   */
  public function start(CampaignInterface $campaign): bool {

    $lock_name = static::lockName($campaign);
    if (!$this->lock->acquire($lock_name, static::LOCK_TIMEOUT)) {
      return FALSE;
    }

    try {
      $stored_campaign = $this->loadFresh($campaign);
      $request_time = $this->time->getRequestTime();
      $due = $stored_campaign?->getStatus() === CampaignInterface::STATUS_SCHEDULED
        && $stored_campaign->getScheduledAt() <= $request_time;
      if (!$due) {
        return FALSE;
      }

      $audience = $this->audienceManager->createInstance(
        $stored_campaign->getAudienceId(),
        $stored_campaign->getAudienceSettings(),
      );
      if (!$audience instanceof CampaignAudienceInterface) {
        return FALSE;
      }

      $transaction = $this->database->startTransaction();
      try {
        $stored_campaign->startSending($request_time)->save();
        $chunks = $this->enqueueRecipients($stored_campaign, $audience);
        // An entry left from an earlier run is stale: its done chunks could
        // skip people of this snapshot.
        $key = (string) $stored_campaign->id();
        $this->sending()->set($key, ['chunks' => $chunks, 'done' => []]);
        $transaction->commitOrRelease();
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        throw $e;
      }
      return TRUE;
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Enqueues the messages of a chunk and marks the chunk done.
   *
   * The recipients worker calls it after it saved the chunk's messages. When
   * the campaign was canceled meanwhile, the messages are canceled instead:
   * the cancel didn't see the ones created after it. So are the messages of
   * users who left the topic since the worker checked their consent: the
   * unsubscribe didn't see them either.
   *
   * @param \Drupal\lettermint_campaign\Entity\CampaignInterface $campaign
   *   The campaign.
   * @param int $chunk
   *   The number of the chunk.
   * @param int[] $message_ids
   *   The IDs of the chunk's queued messages that were never attempted.
   *
   * @throws \Drupal\Core\Queue\DelayedRequeueException
   *   When the campaign's lock stays taken; the item is retried later.
   */
  public function completeChunk(CampaignInterface $campaign, int $chunk, array $message_ids): void {

    $lock_name = static::lockName($campaign);
    if (!$this->waitForLock($lock_name)) {
      throw new DelayedRequeueException(static::LOCK_RETRY_DELAY);
    }

    try {
      $stored_campaign = $this->loadFresh($campaign);
      if ($stored_campaign?->getStatus() !== CampaignInterface::STATUS_SENDING) {
        $this->cancelMessages($message_ids);
        return;
      }

      $topic_id = $stored_campaign->getTopicId();
      $subscribed_ids = $this->subscribedMessageIds($message_ids, $topic_id);
      $this->cancelMessages(array_values(array_diff($message_ids, $subscribed_ids)));
      $this->broadcastQueue->enqueue($subscribed_ids, static::BUILDER);
      $key = (string) $stored_campaign->id();
      $entry = $this->sending()->get($key);
      if (is_array($entry) && !in_array($chunk, $entry['done'], TRUE)) {
        $entry['done'][] = $chunk;
        $this->sending()->set($key, $entry);
      }
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Marks a sending campaign as sent once nothing of it is left to send.
   *
   * That is when every chunk is done and no non-test message of it is queued,
   * whether attempted or not: an attempted one may still be retried. A
   * campaign whose lock another process holds is skipped.
   *
   * @return bool
   *   TRUE when the campaign became sent.
   */
  public function settle(CampaignInterface $campaign): bool {

    $lock_name = static::lockName($campaign);
    if (!$this->lock->acquire($lock_name, static::LOCK_TIMEOUT)) {
      return FALSE;
    }

    try {
      $stored_campaign = $this->loadFresh($campaign);
      if ($stored_campaign?->getStatus() !== CampaignInterface::STATUS_SENDING) {
        return FALSE;
      }
      $key = (string) $stored_campaign->id();
      $entry = $this->sending()->get($key);
      if (!is_array($entry) || count($entry['done']) < $entry['chunks']) {
        return FALSE;
      }

      $query = $this->queuedMessagesQuery((int) $stored_campaign->id());
      if ($query->range(0, 1)->execute()->fetchField() !== FALSE) {
        return FALSE;
      }

      $stored_campaign->markSent($this->time->getRequestTime())->save();
      $this->sending()->delete($key);
      return TRUE;
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Cancels non-test messages that are still queued and never attempted.
   *
   * A conditional update instead of an entity save: the broadcast worker may
   * attempt a message at the same time, and saving a loaded copy would
   * overwrite its attempted_at. Messages have no changed field and no hook
   * reacts to their saves.
   *
   * @param int[] $message_ids
   *   The IDs of the messages.
   */
  public function cancelMessages(array $message_ids): void {
    $storage = $this->entityTypeManager->getStorage('lettermint_message');
    foreach (array_chunk($message_ids, static::CANCEL_BATCH_SIZE) as $batch) {
      $this->database
        ->update('lettermint_message')
        ->fields(['status' => LettermintMessageInterface::STATUS_CANCELED])
        ->condition('id', $batch, 'IN')
        ->condition('status', LettermintMessageInterface::STATUS_QUEUED)
        ->isNull('attempted_at')
        ->condition('test', 0)
        ->execute();
      $storage->resetCache($batch);
    }
  }

  /**
   * Cancels a campaign and, when it is sending, its unsent messages.
   *
   * Only queued non-test messages that were never attempted are canceled
   * (invariant A): an attempted one may already be accepted at Lettermint,
   * and the broadcast worker retries its stored payload. The remaining
   * recipients items are dropped by the worker.
   *
   * @return bool
   *   TRUE when the campaign was canceled, FALSE when it is gone.
   *
   * @throws \LogicException
   *   When the campaign is sent, closed or canceled already.
   * @throws \Drupal\Core\Lock\LockAcquiringException
   *   When the campaign's lock stays taken.
   */
  public function cancel(CampaignInterface $campaign): bool {

    $lock_name = static::lockName($campaign);
    if (!$this->waitForLock($lock_name)) {
      throw new LockAcquiringException(sprintf('The lock %s stays taken.', $lock_name));
    }

    try {
      // The caller's copy can be stale: cron may have started it meanwhile.
      $stored_campaign = $this->loadFresh($campaign);
      if ($stored_campaign === NULL) {
        return FALSE;
      }
      $sending = $stored_campaign->getStatus() === CampaignInterface::STATUS_SENDING;
      $stored_campaign->cancel()->save();
      if ($sending) {
        $query = $this->queuedMessagesQuery((int) $stored_campaign->id());
        $query->isNull('m.attempted_at');
        $message_ids = array_map('intval', $query->execute()->fetchCol());
        $this->cancelMessages($message_ids);
        $this->sending()->delete((string) $stored_campaign->id());
      }
      return TRUE;
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Cancels a user's unsent messages of a topic's campaigns.
   *
   * Called when the user leaves the topic, so a message created before the
   * unsubscribe isn't sent after it. Attempted messages stay, as in cancel().
   */
  public function cancelForUnsubscribe(int $uid, string $topic_id): void {

    $tag = $this->database->select('lettermint_message__tags', 't');
    $tag->addExpression('1');
    $tag->where('[t].[entity_id] = [m].[id]');
    $tag->condition('t.tags_name', 'topic')
      ->condition('t.tags_value', $topic_id);

    $query = $this->database->select('lettermint_message', 'm');
    $query->addField('m', 'id');
    $query->condition('m.user', $uid)
      ->condition('m.status', LettermintMessageInterface::STATUS_QUEUED)
      ->isNull('m.attempted_at')
      ->condition('m.test', 0)
      ->exists($tag);
    $message_ids = array_map('intval', $query->execute()->fetchCol());
    $this->cancelMessages($message_ids);
  }

  /**
   * Creates and enqueues test messages of a campaign that isn't sent yet.
   *
   * The allowed addresses are the sender's own and the check recipients;
   * they are compared case-insensitively and stored as listed. Each chosen
   * address gets one test message, linked to the sender only for their own
   * address. The key holds the message's UUID, so it never collides with a
   * recipient's real key. The recipient alter hook isn't invoked: it is for
   * the campaign's real recipients. The campaign itself stays unchanged.
   *
   * @param \Drupal\lettermint_campaign\Entity\CampaignInterface $campaign
   *   The campaign.
   * @param \Drupal\Core\Session\AccountInterface $sender
   *   The staff member who sends the test.
   * @param string[] $addresses
   *   The chosen addresses.
   *
   * @return int[]
   *   The IDs of the test messages.
   *
   * @throws \LogicException
   *   When the campaign is gone, not a draft or scheduled, or without topic.
   * @throws \InvalidArgumentException
   *   When an address is not allowed; then nothing is created.
   */
  public function sendTest(CampaignInterface $campaign, AccountInterface $sender, array $addresses): array {

    $stored_campaign = $this->loadFresh($campaign);
    $status = $stored_campaign?->getStatus();
    $testable = $status === CampaignInterface::STATUS_DRAFT
      || $status === CampaignInterface::STATUS_SCHEDULED;
    $topic = $stored_campaign?->getTopic();
    if (!$testable || !$topic instanceof TopicInterface) {
      throw new \LogicException(sprintf('The campaign %s can not be tested.', $campaign->id()));
    }

    $allowed_addresses = $this->testAddresses($sender);
    $chosen_addresses = [];
    foreach ($addresses as $address) {
      $normalized = mb_strtolower($address);
      if (!isset($allowed_addresses[$normalized])) {
        throw new \InvalidArgumentException('A test address is not allowed.');
      }
      $chosen_addresses[$normalized] = $allowed_addresses[$normalized];
    }

    $message_storage = $this->entityTypeManager
      ->getStorage('lettermint_message');
    $sender_address = mb_strtolower((string) $sender->getEmail());
    $message_ids = [];
    foreach ($chosen_addresses as $normalized => $address) {
      $message = $message_storage->create([
        'message_type' => LettermintRouteInterface::ROUTE_TYPE_BROADCAST,
        'route' => $topic->getRouteId(),
        'user' => $normalized === $sender_address ? $sender->id() : NULL,
        'email' => $address,
        'status' => LettermintMessageInterface::STATUS_QUEUED,
        'test' => TRUE,
      ]);
      if (!$message instanceof LettermintMessageInterface) {
        continue;
      }
      $key = 'campaign-' . $stored_campaign->id() . '-test-' . $message->uuid();
      $message->set('idempotency_key', $key)
        ->setTracking($this->trackingPolicy->decide($message))
        ->addTag('campaign', (string) $stored_campaign->id())
        ->addTag('topic', (string) $topic->id())
        ->save();
      $message_ids[] = (int) $message->id();
    }

    $this->broadcastQueue->enqueue($message_ids, static::BUILDER);
    return $message_ids;
  }

  /**
   * Checks whether a chunk of a sending campaign is done.
   */
  public function isChunkDone(int $campaign_id, int $chunk): bool {
    $entry = $this->sending()->get((string) $campaign_id);
    return is_array($entry) && in_array($chunk, $entry['done'], TRUE);
  }

  /**
   * Gets the addresses a staff member may send a test to.
   *
   * @return array<string, string>
   *   The sender's own address and the check recipients, as listed, keyed by
   *   their lowercase form.
   */
  public function testAddresses(AccountInterface $sender): array {

    $addresses = [];
    foreach ($this->clientFactory->getCheckRecipients() as $address) {
      if ($address !== '') {
        $addresses[mb_strtolower($address)] = $address;
      }
    }

    // The sender's own address comes first, and wins over a check
    // recipient's spelling of it.
    $sender_address = (string) $sender->getEmail();
    if ($sender_address !== '') {
      $addresses = [mb_strtolower($sender_address) => $sender_address] + $addresses;
    }
    return $addresses;
  }

  /* Recipients. */

  /**
   * Puts the audience's user IDs into the recipients queue in chunks.
   *
   * @return int
   *   The number of chunks.
   */
  protected function enqueueRecipients(CampaignInterface $campaign, CampaignAudienceInterface $audience): int {

    $queue = $this->queueFactory->get(static::QUEUE);
    $campaign_id = (int) $campaign->id();
    $chunk = 0;
    $uids = [];
    foreach ($audience->recipients($campaign) as $uid) {
      $uids[] = $uid;
      if (count($uids) === static::CHUNK_SIZE) {
        $queue->createItem([
          'campaign' => $campaign_id,
          'chunk' => $chunk++,
          'uids' => $uids,
        ]);
        $uids = [];
      }
    }

    if ($uids !== []) {
      $queue->createItem([
        'campaign' => $campaign_id,
        'chunk' => $chunk++,
        'uids' => $uids,
      ]);
    }
    return $chunk;
  }

  /* Messages. */

  /**
   * Filters messages to those whose user is subscribed to a topic now.
   *
   * @param int[] $message_ids
   *   The IDs of the messages.
   * @param string $topic_id
   *   The ID of the topic.
   *
   * @return int[]
   *   The IDs of the messages whose user is subscribed.
   */
  protected function subscribedMessageIds(array $message_ids, string $topic_id): array {

    if ($message_ids === []) {
      return [];
    }

    $query = $this->database->select('lettermint_message', 'm');
    $query->join('lettermint_subscription', 's', '[s].[user] = [m].[user]');
    $query->addField('m', 'id');
    $query->condition('m.id', $message_ids, 'IN')
      ->condition('s.topic', $topic_id)
      ->condition('s.status', SubscriptionInterface::STATUS_SUBSCRIBED);
    return array_map('intval', $query->execute()->fetchCol());
  }

  /**
   * Builds the query for the IDs of a campaign's queued non-test messages.
   *
   * The tag is matched in a subquery, so name and value come from the same
   * tag.
   */
  protected function queuedMessagesQuery(int $campaign_id): SelectInterface {

    $tag = $this->database->select('lettermint_message__tags', 't');
    $tag->addExpression('1');
    $tag->where('[t].[entity_id] = [m].[id]');
    $tag->condition('t.tags_name', 'campaign')
      ->condition('t.tags_value', (string) $campaign_id);

    $query = $this->database->select('lettermint_message', 'm');
    $query->addField('m', 'id');
    $query->condition('m.status', LettermintMessageInterface::STATUS_QUEUED)
      ->condition('m.test', 0)
      ->exists($tag)
      ->orderBy('m.id');
    return $query;
  }

  /* Campaigns and locks. */

  /**
   * Loads the stored state of a campaign, bypassing the entity cache.
   */
  protected function loadFresh(CampaignInterface $campaign): ?CampaignInterface {
    $stored_campaign = $this->entityTypeManager
      ->getStorage('lettermint_campaign')
      ->loadUnchanged($campaign->id());
    return $stored_campaign instanceof CampaignInterface ? $stored_campaign : NULL;
  }

  /**
   * Acquires a lock, waiting once for another holder to release it.
   *
   * @return bool
   *   TRUE when the lock was acquired.
   */
  protected function waitForLock(string $lock_name): bool {

    $timeout = static::LOCK_TIMEOUT;
    if ($this->lock->acquire($lock_name, $timeout)) {
      return TRUE;
    }

    $still_locked = $this->lock->wait($lock_name);
    return !$still_locked && $this->lock->acquire($lock_name, $timeout);
  }

  /**
   * Gets the name of a campaign's lock.
   */
  protected static function lockName(CampaignInterface $campaign): string {
    return 'lettermint_campaign:' . $campaign->id();
  }

  /**
   * Gets the key-value store of the sending campaigns' chunks.
   */
  protected function sending(): KeyValueStoreInterface {
    return $this->keyValueFactory->get(static::SENDING_COLLECTION);
  }

}
