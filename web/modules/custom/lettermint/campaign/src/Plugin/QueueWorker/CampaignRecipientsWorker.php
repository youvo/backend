<?php

namespace Drupal\lettermint_campaign\Plugin\QueueWorker;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRouteInterface;
use Drupal\lettermint\Service\TrackingPolicy;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Service\CampaignSender;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Creates the broadcast messages of a chunk of a campaign's recipients.
 *
 * Each item holds the data:
 * - campaign: The ID of the campaign.
 * - chunk: The number of the chunk.
 * - uids: The IDs of at most CampaignSender::CHUNK_SIZE users.
 *
 * Creation is resumable (invariant B): right before each insert, a user who
 * already has a non-test message with the campaign's key gets no second one.
 * Such a message that is still queued and was never attempted is enqueued
 * again, in case an earlier run saved it but stopped before enqueueing; when
 * its user is no longer a recipient, it is canceled instead. A lock per
 * chunk keeps two runners from passing the check at the same time.
 *
 * A recipient whose message can't be created fails the whole item, which is
 * retried; that blocks its chunk until the cause is fixed, instead of
 * skipping people.
 *
 * @see \Drupal\lettermint_campaign\Service\CampaignSender
 */
#[QueueWorker(
  id: 'lettermint_campaign_recipients',
  title: new TranslatableMarkup('Lettermint campaign recipients'),
  cron: ['time' => 60],
)]
class CampaignRecipientsWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * The seconds a chunk's lock is held at most; longer than a chunk takes.
   */
  const float CHUNK_LOCK_TIMEOUT = 600.0;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected CampaignSender $campaignSender,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LockBackendInterface $lock,
    protected LoggerInterface $logger,
    protected ModuleHandlerInterface $moduleHandler,
    protected TrackingPolicy $trackingPolicy,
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
      $container->get('lettermint_campaign.sender'),
      $container->get('entity_type.manager'),
      $container->get('lock'),
      $container->get('logger.channel.lettermint'),
      $container->get('module_handler'),
      $container->get('lettermint.tracking_policy'),
    );
  }

  /**
   * Creates and enqueues the messages of a chunk.
   *
   * The chunk runs under its own lock. While it or the campaign's lock is
   * taken, the item is delayed. Any other failure is logged without its
   * message, which can hold an address, and thrown again as a plain
   * exception, so the item is retried.
   *
   * @param array{campaign: int, chunk: int, uids: int[]} $data
   *   The item data.
   */
  public function processItem($data): void {

    $lock_name = 'lettermint_campaign:' . $data['campaign'] . ':chunk:' . $data['chunk'];
    if (!$this->lock->acquire($lock_name, static::CHUNK_LOCK_TIMEOUT)) {
      throw new DelayedRequeueException(CampaignSender::LOCK_RETRY_DELAY);
    }

    try {
      $this->processChunk($data);
    }
    catch (DelayedRequeueException $e) {
      throw $e;
    }
    catch (\Throwable $e) {
      $this->logItemFailure($data, $e);
      throw new \RuntimeException('Processing a Lettermint campaign recipients item failed; the Lettermint log has the details.');
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /* Create. */

  /**
   * Creates and enqueues the messages of a chunk.
   *
   * An item of a campaign that is gone or no longer sending is dropped, as is
   * a chunk that is done already.
   *
   * @param array{campaign: int, chunk: int, uids: int[]} $data
   *   The item data.
   */
  protected function processChunk(array $data): void {

    $campaign = $this->entityTypeManager
      ->getStorage('lettermint_campaign')
      ->load($data['campaign']);
    if (!$campaign instanceof CampaignInterface || $campaign->getStatus() !== CampaignInterface::STATUS_SENDING) {
      return;
    }
    $topic = $campaign->getTopic();
    $chunk_done = $this->campaignSender
      ->isChunkDone((int) $campaign->id(), $data['chunk']);
    if (!$topic instanceof TopicInterface || $chunk_done) {
      return;
    }

    $message_ids = $this->createMessages($campaign, $topic, $data['uids']);
    $this->campaignSender
      ->completeChunk($campaign, $data['chunk'], $message_ids);
  }

  /**
   * Creates the messages of the users who are still recipients.
   *
   * Skips users who are no longer subscribed to the topic, blocked, deleted
   * and address-less users, and users who have their message already. The
   * audience is a snapshot from the start, and a chunk can run hours later:
   * consent is checked again right before the messages are created. A
   * skipped user's unsent message from an earlier run is canceled, so the
   * campaign doesn't wait for it.
   *
   * @param \Drupal\lettermint_campaign\Entity\CampaignInterface $campaign
   *   The campaign.
   * @param \Drupal\lettermint_campaign\Entity\TopicInterface $topic
   *   The campaign's topic.
   * @param int[] $uids
   *   The user IDs.
   *
   * @return int[]
   *   The IDs of the new messages and of earlier ones still to enqueue.
   */
  protected function createMessages(CampaignInterface $campaign, TopicInterface $topic, array $uids): array {

    $message_storage = $this->entityTypeManager
      ->getStorage('lettermint_message');
    $users = $this->entityTypeManager->getStorage('user')->loadMultiple($uids);
    $subscribed = $this->subscribedUids($topic, $uids);

    $message_ids = [];
    $skipped_uids = [];
    foreach ($uids as $uid) {
      $user = $users[$uid] ?? NULL;
      $eligible = isset($subscribed[$uid])
        && $user instanceof UserInterface
        && $user->isActive()
        && (string) $user->getEmail() !== '';
      if (!$eligible) {
        $skipped_uids[] = $uid;
        continue;
      }

      $key = 'campaign-' . $campaign->id() . '-' . $uid;
      $existing_message = $this->findMessage($uid, $key);
      if ($existing_message !== NULL) {
        $unsent = $existing_message->getStatus() === LettermintMessageInterface::STATUS_QUEUED
          && $existing_message->getAttemptedAt() === NULL;
        if ($unsent) {
          $message_ids[] = (int) $existing_message->id();
        }
        continue;
      }

      $message = $message_storage->create([
        'message_type' => LettermintRouteInterface::ROUTE_TYPE_BROADCAST,
        'route' => $topic->getRouteId(),
        'user' => $uid,
        'email' => $user->getEmail(),
        'idempotency_key' => $key,
        'status' => LettermintMessageInterface::STATUS_QUEUED,
        'test' => FALSE,
      ]);
      if (!$message instanceof LettermintMessageInterface) {
        continue;
      }
      $message->setTracking($this->trackingPolicy->decide($message))
        ->addTag('campaign', (string) $campaign->id())
        ->addTag('topic', (string) $topic->id());
      $this->moduleHandler
        ->alter('lettermint_campaign_recipient', $message, $campaign, $user);
      $message->save();
      $message_ids[] = (int) $message->id();
    }

    $this->cancelSkippedMessages($campaign, $skipped_uids);
    return $message_ids;
  }

  /**
   * Cancels the unsent messages of the campaign of users who were skipped.
   *
   * Matched by key alone, which names the user: a deleted user's message no
   * longer has one.
   *
   * @param \Drupal\lettermint_campaign\Entity\CampaignInterface $campaign
   *   The campaign.
   * @param int[] $uids
   *   The IDs of the skipped users.
   */
  protected function cancelSkippedMessages(CampaignInterface $campaign, array $uids): void {

    if ($uids === []) {
      return;
    }

    $keys = [];
    foreach ($uids as $uid) {
      $keys[] = 'campaign-' . $campaign->id() . '-' . $uid;
    }
    $message_ids = $this->entityTypeManager
      ->getStorage('lettermint_message')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('idempotency_key', $keys, 'IN')
      ->condition('test', FALSE)
      ->execute();
    $this->campaignSender
      ->cancelMessages(array_map('intval', array_values($message_ids)));
  }

  /**
   * Gets which of the users are subscribed to the topic now.
   *
   * @param \Drupal\lettermint_campaign\Entity\TopicInterface $topic
   *   The topic.
   * @param int[] $uids
   *   The user IDs.
   *
   * @return array<int, true>
   *   The subscribed user IDs, as keys.
   */
  protected function subscribedUids(TopicInterface $topic, array $uids): array {

    $subscription_storage = $this->entityTypeManager
      ->getStorage('lettermint_subscription');
    $ids = $subscription_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('topic', $topic->id())
      ->condition('status', SubscriptionInterface::STATUS_SUBSCRIBED)
      ->condition('user', $uids, 'IN')
      ->execute();

    $subscribed = [];
    foreach ($subscription_storage->loadMultiple($ids) as $subscription) {
      if ($subscription instanceof SubscriptionInterface) {
        $subscribed[$subscription->getUserId()] = TRUE;
      }
    }
    return $subscribed;
  }

  /**
   * Finds a user's non-test message with a key.
   *
   * Queries by user first, which is indexed, and without access checks.
   */
  protected function findMessage(int $uid, string $key): ?LettermintMessageInterface {

    $message_storage = $this->entityTypeManager
      ->getStorage('lettermint_message');
    $ids = $message_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('user', $uid)
      ->condition('idempotency_key', $key)
      ->condition('test', FALSE)
      ->range(0, 1)
      ->execute();
    if ($ids === []) {
      return NULL;
    }

    $message = $message_storage->load(reset($ids));
    return $message instanceof LettermintMessageInterface ? $message : NULL;
  }

  /* Logging. */

  /**
   * Logs a failure of an item.
   *
   * Leaves out the exception message: a failed save lists its arguments, and
   * those include the recipient's address.
   *
   * @param array{campaign: int, chunk: int, uids: int[]} $data
   *   The item data.
   * @param \Throwable $e
   *   The exception.
   */
  protected function logItemFailure(array $data, \Throwable $e): void {
    $this->logger
      ->error('Creating the messages of chunk @chunk of the campaign @campaign failed: @class in @file:@line.', [
        '@chunk' => $data['chunk'],
        '@campaign' => $data['campaign'],
        '@class' => $e::class,
        '@file' => $e->getFile(),
        '@line' => $e->getLine(),
      ]);
  }

}
