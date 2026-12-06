<?php

namespace Drupal\Tests\lettermint_campaign\ExistingSite;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Queue\Memory;
use Drupal\Core\Queue\QueueFactory;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint\Service\TrackingPolicy;
use Drupal\lettermint_campaign\CampaignAudienceManager;
use Drupal\lettermint_campaign\Entity\Campaign;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Plugin\CampaignAudience\CampaignAudienceInterface;
use Drupal\lettermint_campaign\Plugin\QueueWorker\CampaignRecipientsWorker;
use Drupal\lettermint_campaign\Service\CampaignSender;
use Drupal\lettermint_campaign\Service\SubscriptionManager;
use Drupal\Tests\lettermint_broadcast\Traits\BroadcastTestTrait;
use Drupal\Tests\lettermint_campaign\Traits\CampaignTestTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests starting, creating the messages of, settling and canceling campaigns.
 *
 * The queue factory hands out in-memory queues and the broadcast queue
 * records its items, so the site's real queues are never touched. The cron
 * hooks are not called: they would start or settle every due campaign of the
 * site.
 */
#[Group('lettermint_campaign')]
class CampaignSenderTest extends ExistingSiteBase {

  use BroadcastTestTrait;
  use CampaignTestTrait;

  /**
   * The topic of the campaigns.
   */
  protected TopicInterface $topic;

  /**
   * The in-memory queues of the queue factory double, keyed by name.
   *
   * @var \Drupal\Core\Queue\Memory[]
   */
  protected array $queues = [];

  /**
   * The IDs of the campaigns the test created.
   *
   * @var int[]
   */
  protected array $campaignIds = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {

    parent::setUp();

    $this->topic = $this->createCampaignTopic();
    $route = LettermintRoute::load($this->topic->getRouteId());
    $this->assertInstanceOf(LettermintRoute::class, $route);
    $route->set('track_opens', TRUE)->save();

    $queue = fn (string $name): Memory => $this->queues[$name] ??= new Memory($name);
    $queue_factory = $this->createMock(QueueFactory::class);
    $queue_factory->method('get')->willReturnCallback($queue);
    $this->container->set('queue', $queue_factory);
    $this->useRecordingQueue();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {

    $key_value = $this->container
      ->get('keyvalue')
      ->get(CampaignSender::SENDING_COLLECTION);
    $storage = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_message');
    foreach ($this->campaignIds as $campaign_id) {
      $key_value->delete((string) $campaign_id);
      $storage->delete($storage->loadMultiple($this->messageIds($campaign_id)));
    }

    $this->deleteCampaignTopics();
    parent::tearDown();
  }

  /**
   * Tests that starting turns a 501-user audience into items of 500 and 1.
   */
  public function testStartCreatesChunks(): void {

    $base = random_int(900000000, 990000000);
    $uids = range($base, $base + 500);
    $this->useAudience($uids);
    $campaign = $this->createScheduledCampaign();
    // A stale entry, whose done chunk would skip people of the new snapshot.
    $this->setSendingEntry($campaign, ['chunks' => 1, 'done' => [0]]);

    $sender = $this->container->get(CampaignSender::class);
    $this->assertTrue($sender->start($campaign));

    $stored_campaign = $this->reloadCampaign($campaign);
    $this->assertSame(CampaignInterface::STATUS_SENDING, $stored_campaign->getStatus());
    $this->assertNotNull($stored_campaign->getSendingStartedAt());

    $items = $this->claimRecipientItems();
    $this->assertCount(2, $items);
    $claimed_uids = [];
    foreach ($items as $index => $data) {
      $this->assertSame((int) $campaign->id(), $data['campaign']);
      $this->assertSame($index, $data['chunk']);
      array_push($claimed_uids, ...$data['uids']);
    }
    $this->assertCount(500, $items[0]['uids']);
    $this->assertCount(1, $items[1]['uids']);
    $this->assertSame($uids, $claimed_uids);
    $this->assertSame(['chunks' => 2, 'done' => []], $this->sendingEntry($campaign));

    // A second start finds the campaign sending and creates nothing.
    $this->assertFalse($sender->start($campaign));
    $this->assertSame([], $this->claimRecipientItems());
  }

  /**
   * Tests that start skips a campaign canceled after cron loaded it.
   */
  public function testStartSkipsCampaignCanceledMeanwhile(): void {

    $this->useAudience([1]);
    $stale_campaign = $this->createScheduledCampaign();
    $this->reloadCampaign($stale_campaign)->cancel()->save();

    $sender = $this->container->get(CampaignSender::class);
    $this->assertFalse($sender->start($stale_campaign));

    $stored_campaign = $this->reloadCampaign($stale_campaign);
    $this->assertSame(CampaignInterface::STATUS_CANCELED, $stored_campaign->getStatus());
    $this->assertSame([], $this->claimRecipientItems());
    $this->assertNull($this->sendingEntry($stale_campaign));
  }

  /**
   * Tests that the worker creates and enqueues the messages of its chunk.
   */
  public function testWorkerCreatesMessages(): void {

    $first = $this->createSubscriber();
    $mixed_case_mail = 'MIXED.Case+' . $this->randomMachineName() . '@Example.ORG';
    $second = $this->createSubscriber(['mail' => $mixed_case_mail]);
    $blocked = $this->createSubscriber(['status' => 0]);
    $without_mail = $this->createSubscriber(['mail' => NULL]);
    $deleted_uid = random_int(900000000, 990000000);

    $campaign = $this->createSendingCampaign(1);
    $this->processRecipients($campaign, 0, [
      (int) $first->id(),
      (int) $blocked->id(),
      $deleted_uid,
      (int) $without_mail->id(),
      (int) $second->id(),
    ]);

    $messages = $this->campaignMessages($campaign);
    $this->assertCount(2, $messages);
    $expected = [
      (int) $first->id() => $first->getEmail(),
      (int) $second->id() => $mixed_case_mail,
    ];
    $message_ids = [];
    foreach ($messages as $message) {
      $uid = $message->getUserId();
      $this->assertArrayHasKey($uid, $expected);
      $this->assertSame($expected[$uid], $message->getEmail());
      $this->assertSame('broadcast', $message->getMessageType());
      $this->assertSame(LettermintMessageInterface::STATUS_QUEUED, $message->getStatus());
      $this->assertFalse($message->isTest());
      $this->assertSame($this->topic->getRouteId(), $message->getRouteId());
      $this->assertSame('campaign-' . $campaign->id() . '-' . $uid, $message->getIdempotencyKey());
      $this->assertSame((string) $campaign->id(), $message->getTag('campaign'));
      $this->assertSame($this->topic->id(), $message->getTag('topic'));
      $this->assertTrue($message->tracksOpens());
      $this->assertFalse($message->tracksClicks());
      $this->assertNull($message->getAttemptedAt());
      $message_ids[] = (int) $message->id();
    }

    $this->assertCount(1, $this->requeuedItems);
    $this->assertSame('lettermint_campaign', $this->requeuedItems[0]['builder']);
    $this->assertEqualsCanonicalizing($message_ids, $this->requeuedItems[0]['messages']);
    $this->assertSame(['chunks' => 1, 'done' => [0]], $this->sendingEntry($campaign));
  }

  /**
   * Tests that a repeated or resumed item creates each message once.
   */
  public function testCreationResumesWithoutDuplicates(): void {

    $resumed = $this->createSubscriber();
    $accepted = $this->createSubscriber();
    $new = $this->createSubscriber();
    $tester = $this->createSubscriber();
    $uids = [
      (int) $resumed->id(),
      (int) $accepted->id(),
      (int) $new->id(),
      (int) $tester->id(),
    ];
    $campaign = $this->createSendingCampaign(1);

    // A run that crashed saved a message without enqueueing it, and an earlier
    // run's message was accepted already. A test message with the same key
    // doesn't count.
    $key_prefix = 'campaign-' . $campaign->id() . '-';
    $resumed_message = $this->createCampaignMessage($campaign, [
      'user' => $resumed->id(),
      'idempotency_key' => $key_prefix . $resumed->id(),
    ]);
    $accepted_message = $this->createCampaignMessage($campaign, [
      'user' => $accepted->id(),
      'idempotency_key' => $key_prefix . $accepted->id(),
    ]);
    $accepted_message->markAttempted(time())
      ->markAccepted('lm-test-accepted', time())
      ->save();
    $this->createCampaignMessage($campaign, [
      'user' => $tester->id(),
      'idempotency_key' => $key_prefix . $tester->id(),
      'test' => TRUE,
    ]);

    $this->processRecipients($campaign, 0, $uids);
    $this->assertSame([1, 1, 1, 1], $this->realMessageCounts($campaign, $uids));
    $this->assertCount(1, $this->requeuedItems);
    $enqueued_ids = $this->requeuedItems[0]['messages'];
    $this->assertCount(3, $enqueued_ids);
    $this->assertContains((int) $resumed_message->id(), $enqueued_ids);
    $this->assertNotContains((int) $accepted_message->id(), $enqueued_ids);

    // The same item again is dropped, because its chunk is done.
    $this->processRecipients($campaign, 0, $uids);
    $this->assertCount(1, $this->requeuedItems);

    // Even when its chunk wasn't marked done, the duplicate check holds.
    $this->container
      ->get('keyvalue')
      ->get(CampaignSender::SENDING_COLLECTION)
      ->set((string) $campaign->id(), ['chunks' => 1, 'done' => []]);
    $this->processRecipients($campaign, 0, $uids);
    $this->assertSame([1, 1, 1, 1], $this->realMessageCounts($campaign, $uids));
    $this->assertSame(['chunks' => 1, 'done' => [0]], $this->sendingEntry($campaign));
  }

  /**
   * Tests that the worker drops items of campaigns that are not sending.
   */
  public function testWorkerDropsItemsOfStoppedCampaigns(): void {

    $user = $this->createAwkwardUser();
    $campaign = $this->createSendingCampaign(1);
    $this->reloadCampaign($campaign)->cancel()->save();

    $this->processRecipients($campaign, 0, [(int) $user->id()]);
    $missing_campaign = Campaign::create(['id' => random_int(900000000, 990000000)]);
    $this->processRecipients($missing_campaign, 0, [(int) $user->id()]);

    $this->assertSame([], $this->campaignMessages($campaign));
    $this->assertSame([], $this->requeuedItems);
  }

  /**
   * Tests that a chunk finished after a cancel cancels its new messages.
   */
  public function testChunkFinishedAfterCancel(): void {

    $user = $this->createAwkwardUser();
    $stale_campaign = $this->createSendingCampaign(1);
    $message = $this->createCampaignMessage($stale_campaign, ['user' => $user->id()]);
    $this->container
      ->get(CampaignSender::class)
      ->cancel($this->reloadCampaign($stale_campaign));

    $this->container
      ->get(CampaignSender::class)
      ->completeChunk($stale_campaign, 0, [(int) $message->id()]);

    $stored_message = $this->reloadMessage($message);
    $this->assertSame(LettermintMessageInterface::STATUS_CANCELED, $stored_message->getStatus());
    $this->assertSame([], $this->requeuedItems);
    $this->assertNull($this->sendingEntry($stale_campaign));
  }

  /**
   * Tests that finishing a chunk cancels the messages of users who left.
   *
   * A user can unsubscribe between the worker's consent check and the
   * enqueue; cancelForUnsubscribe() doesn't see a message saved after it.
   */
  public function testChunkCancelsMessagesOfUsersWhoLeft(): void {

    $subscriber = $this->createSubscriber();
    $left = $this->createAwkwardUser();
    $this->createSubscriptionRow($left, $this->topic, SubscriptionInterface::STATUS_UNSUBSCRIBED);
    $campaign = $this->createSendingCampaign(1);
    $kept_message = $this->createCampaignMessage($campaign, ['user' => $subscriber->id()]);
    $left_message = $this->createCampaignMessage($campaign, ['user' => $left->id()]);

    $this->container
      ->get(CampaignSender::class)
      ->completeChunk($campaign, 0, [(int) $kept_message->id(), (int) $left_message->id()]);

    $this->assertCount(1, $this->requeuedItems);
    $this->assertSame([(int) $kept_message->id()], $this->requeuedItems[0]['messages']);
    $stored_left = $this->reloadMessage($left_message);
    $this->assertSame(LettermintMessageInterface::STATUS_CANCELED, $stored_left->getStatus());
    $stored_kept = $this->reloadMessage($kept_message);
    $this->assertSame(LettermintMessageInterface::STATUS_QUEUED, $stored_kept->getStatus());
    $this->assertSame(['chunks' => 1, 'done' => [0]], $this->sendingEntry($campaign));
  }

  /**
   * Tests that a resumed chunk cancels the unsent messages of skipped users.
   *
   * An earlier run saved their messages but stopped before enqueueing; since
   * then one user unsubscribed, one was blocked and one deleted, which took
   * the user off their message. Settle would otherwise wait for their queued
   * messages forever.
   */
  public function testResumedChunkCancelsMessagesOfSkippedUsers(): void {

    $left = $this->createSubscriber();
    $blocked = $this->createSubscriber();
    $campaign = $this->createSendingCampaign(1);
    $key_prefix = 'campaign-' . $campaign->id() . '-';
    $left_message = $this->createCampaignMessage($campaign, [
      'user' => $left->id(),
      'idempotency_key' => $key_prefix . $left->id(),
    ]);
    $blocked_message = $this->createCampaignMessage($campaign, [
      'user' => $blocked->id(),
      'idempotency_key' => $key_prefix . $blocked->id(),
    ]);
    $this->container
      ->get(SubscriptionManager::class)
      ->unsubscribe($left, $this->topic, SubscriptionInterface::SOURCE_PREFERENCES);
    // The unsubscribe would cancel a message tagged with the topic; this one
    // was saved without the tag, so only the worker can catch it.
    $left_status = $this->reloadMessage($left_message)->getStatus();
    $this->assertSame(LettermintMessageInterface::STATUS_QUEUED, $left_status);
    $blocked->block()->save();
    $deleted_uid = random_int(900000000, 990000000);
    $deleted_message = $this->createCampaignMessage($campaign, [
      'user' => NULL,
      'idempotency_key' => $key_prefix . $deleted_uid,
    ]);

    $this->processRecipients($campaign, 0, [
      (int) $left->id(),
      (int) $blocked->id(),
      $deleted_uid,
    ]);

    $this->assertSame([], $this->requeuedItems);
    $stored_left = $this->reloadMessage($left_message);
    $this->assertSame(LettermintMessageInterface::STATUS_CANCELED, $stored_left->getStatus());
    $stored_blocked = $this->reloadMessage($blocked_message);
    $this->assertSame(LettermintMessageInterface::STATUS_CANCELED, $stored_blocked->getStatus());
    $stored_deleted = $this->reloadMessage($deleted_message);
    $this->assertSame(LettermintMessageInterface::STATUS_CANCELED, $stored_deleted->getStatus());
    $this->assertSame(['chunks' => 1, 'done' => [0]], $this->sendingEntry($campaign));
  }

  /**
   * Tests that settle waits for open chunks and queued real messages.
   */
  public function testSettle(): void {

    $this->useAudience([]);
    $campaign = $this->createSendingCampaign(2);
    $queued = $this->createCampaignMessage($campaign);
    $retried = $this->createCampaignMessage($campaign);
    $retried->markAttempted(time())->save();
    $test_message = $this->createCampaignMessage($campaign, ['test' => TRUE]);
    $sender = $this->container->get(CampaignSender::class);

    // Chunk 1 is still open.
    $this->setSendingEntry($campaign, ['chunks' => 2, 'done' => [0]]);
    $this->assertFalse($sender->settle($campaign));

    // A real message is still queued.
    $this->setSendingEntry($campaign, ['chunks' => 2, 'done' => [0, 1]]);
    $this->assertFalse($sender->settle($campaign));
    $stored_status = $this->reloadCampaign($campaign)->getStatus();
    $this->assertSame(CampaignInterface::STATUS_SENDING, $stored_status);

    // A queued message that was attempted is still pending: it is retried.
    $queued->markAttempted(time())
      ->markAccepted('lm-test-settle', time())
      ->save();
    $this->assertFalse($sender->settle($campaign));

    // The queued test message doesn't hold the campaign back.
    $retried->markAccepted('lm-test-retried', time())->save();
    $this->assertTrue($sender->settle($campaign));
    $stored_campaign = $this->reloadCampaign($campaign);
    $this->assertSame(CampaignInterface::STATUS_SENT, $stored_campaign->getStatus());
    $this->assertNotNull($stored_campaign->getSentAt());
    $this->assertNull($this->sendingEntry($campaign));
    $stored_test_message = $this->reloadMessage($test_message);
    $this->assertSame(LettermintMessageInterface::STATUS_QUEUED, $stored_test_message->getStatus());

    // An empty audience gives no chunks, and the campaign settles at once.
    $empty_campaign = $this->createScheduledCampaign();
    $this->assertTrue($sender->start($empty_campaign));
    $this->assertSame(['chunks' => 0, 'done' => []], $this->sendingEntry($empty_campaign));
    $this->assertTrue($sender->settle($empty_campaign));
    $stored_status = $this->reloadCampaign($empty_campaign)->getStatus();
    $this->assertSame(CampaignInterface::STATUS_SENT, $stored_status);
  }

  /**
   * Tests that canceling a sending campaign keeps attempted messages.
   */
  public function testCancelDuringSending(): void {

    $user = $this->createAwkwardUser();
    // The form's campaign was loaded while it was scheduled.
    $stale_campaign = $this->createScheduledCampaign();
    $this->reloadCampaign($stale_campaign)->startSending(time())->save();
    $this->setSendingEntry($stale_campaign, ['chunks' => 1, 'done' => []]);

    $never_attempted = $this->createCampaignMessage($stale_campaign, ['user' => $user->id()]);
    $attempted = $this->createCampaignMessage($stale_campaign);
    $attempted->markAttempted(time())->save();
    $accepted = $this->createCampaignMessage($stale_campaign);
    $accepted->markAttempted(time())
      ->markAccepted('lm-test-cancel', time())
      ->save();
    $test_message = $this->createCampaignMessage($stale_campaign, ['test' => TRUE]);
    $other_campaign = $this->createSendingCampaign(1);
    $other_message = $this->createCampaignMessage($other_campaign);

    $this->container->get(CampaignSender::class)->cancel($stale_campaign);

    $statuses = [
      'campaign' => $this->reloadCampaign($stale_campaign)->getStatus(),
      'never attempted' => $this->reloadMessage($never_attempted)->getStatus(),
      'attempted' => $this->reloadMessage($attempted)->getStatus(),
      'accepted' => $this->reloadMessage($accepted)->getStatus(),
      'test' => $this->reloadMessage($test_message)->getStatus(),
      'other campaign' => $this->reloadMessage($other_message)->getStatus(),
    ];
    $this->assertSame([
      'campaign' => CampaignInterface::STATUS_CANCELED,
      'never attempted' => LettermintMessageInterface::STATUS_CANCELED,
      'attempted' => LettermintMessageInterface::STATUS_QUEUED,
      'accepted' => LettermintMessageInterface::STATUS_ACCEPTED,
      'test' => LettermintMessageInterface::STATUS_QUEUED,
      'other campaign' => LettermintMessageInterface::STATUS_QUEUED,
    ], $statuses);
    $this->assertNull($this->sendingEntry($stale_campaign));
    $this->assertNotNull($this->sendingEntry($other_campaign));
  }

  /**
   * Tests that the worker checks consent again before creating messages.
   *
   * The audience is a snapshot from the start, so a user who unsubscribed
   * meanwhile is still in the item.
   */
  public function testWorkerSkipsUsersNoLongerSubscribed(): void {

    $subscriber = $this->createSubscriber();
    $unsubscribed = $this->createAwkwardUser();
    $this->createSubscriptionRow($unsubscribed, $this->topic, SubscriptionInterface::STATUS_UNSUBSCRIBED);
    $other_topic_subscriber = $this->createAwkwardUser();
    $other_topic = $this->createCampaignTopic();
    $this->createSubscriptionRow($other_topic_subscriber, $other_topic, SubscriptionInterface::STATUS_SUBSCRIBED);
    $uids = [
      (int) $subscriber->id(),
      (int) $unsubscribed->id(),
      (int) $other_topic_subscriber->id(),
    ];

    $campaign = $this->createSendingCampaign(1);
    $this->processRecipients($campaign, 0, $uids);

    $this->assertSame([1, 0, 0], $this->realMessageCounts($campaign, $uids));
    $this->assertSame(['chunks' => 1, 'done' => [0]], $this->sendingEntry($campaign));
  }

  /**
   * Tests that an unsubscribe cancels the user's unsent campaign messages.
   */
  public function testUnsubscribeCancelsUnsentMessages(): void {

    $user = $this->createSubscriber();
    $campaign = $this->createSendingCampaign(1);
    $topic_values = ['user' => $user->id()];
    $never_attempted = $this->createCampaignMessage($campaign, $topic_values);
    $never_attempted->addTag('topic', $this->topic->id())->save();
    $attempted = $this->createCampaignMessage($campaign, $topic_values);
    $attempted->addTag('topic', $this->topic->id())
      ->markAttempted(time())
      ->save();
    $other_topic_message = $this->createCampaignMessage($campaign, $topic_values);
    $other_topic_message->addTag('topic', 'other_topic')->save();
    $test_message = $this->createCampaignMessage($campaign, $topic_values + [
      'test' => TRUE,
    ]);
    $test_message->addTag('topic', $this->topic->id())->save();

    $this->container
      ->get(SubscriptionManager::class)
      ->unsubscribe($user, $this->topic, SubscriptionInterface::SOURCE_PREFERENCES);

    $statuses = [
      'never attempted' => $this->reloadMessage($never_attempted)->getStatus(),
      'attempted' => $this->reloadMessage($attempted)->getStatus(),
      'other topic' => $this->reloadMessage($other_topic_message)->getStatus(),
      'test' => $this->reloadMessage($test_message)->getStatus(),
    ];
    $this->assertSame([
      'never attempted' => LettermintMessageInterface::STATUS_CANCELED,
      'attempted' => LettermintMessageInterface::STATUS_QUEUED,
      'other topic' => LettermintMessageInterface::STATUS_QUEUED,
      'test' => LettermintMessageInterface::STATUS_QUEUED,
    ], $statuses);
  }

  /**
   * Tests that hook_lettermint_campaign_recipient_alter() can add a tag.
   *
   * A hook implementation can't be registered at runtime without a module, so
   * the worker is constructed here with a module handler double that
   * implements this one alter hook and passes every other call on. No
   * container service is swapped: the queue worker manager would otherwise
   * discover its plugins with the double and cache an empty list.
   */
  public function testRecipientAlterHook(): void {

    $user = $this->createSubscriber();
    $campaign = $this->createSendingCampaign(1);

    $module_handler = $this->container->get('module_handler');
    $alter = static function ($type, &$data, &$context1 = NULL, &$context2 = NULL) use ($module_handler): void {
      if ($type === 'lettermint_campaign_recipient') {
        $data->addTag('segment', 'uid-' . $context2->id());
        return;
      }
      $module_handler->alter($type, $data, $context1, $context2);
    };
    $module_handler_double = $this->createMock(ModuleHandlerInterface::class);
    $module_handler_double->method('alter')->willReturnCallback($alter);

    $worker = new CampaignRecipientsWorker(
      [],
      CampaignSender::QUEUE,
      ['id' => CampaignSender::QUEUE],
      $this->container->get(CampaignSender::class),
      $this->container->get('entity_type.manager'),
      $this->container->get('lock'),
      $this->container->get('logger.channel.lettermint'),
      $module_handler_double,
      $this->container->get(TrackingPolicy::class),
    );
    $worker->processItem([
      'campaign' => (int) $campaign->id(),
      'chunk' => 0,
      'uids' => [(int) $user->id()],
    ]);

    $messages = $this->campaignMessages($campaign);
    $this->assertCount(1, $messages);
    $message = reset($messages);
    $this->assertSame('uid-' . $user->id(), $message->getTag('segment'));
    $this->assertSame((string) $campaign->id(), $message->getTag('campaign'));
  }

  /**
   * Creates a user with an awkward address, subscribed to the test topic.
   *
   * @param array<string, mixed> $values
   *   Values for the user.
   */
  protected function createSubscriber(array $values = []): UserInterface {
    $user = $this->createAwkwardUser([], $values);
    $this->createSubscriptionRow($user, $this->topic, SubscriptionInterface::STATUS_SUBSCRIBED);
    return $user;
  }

  /**
   * Puts a fake audience manager in place that yields the given user IDs.
   *
   * Call it before the first use of the sender service.
   *
   * @param int[] $uids
   *   The user IDs the audience yields.
   */
  protected function useAudience(array $uids): void {
    $audience = new class($uids) implements CampaignAudienceInterface {

      public function __construct(
        protected array $uids,
      ) {}

      /**
       * Yields the user IDs.
       */
      public function recipients(CampaignInterface $campaign): iterable {
        yield from $this->uids;
      }

      /**
       * Gets the plugin ID.
       */
      public function getPluginId(): string {
        return 'test_audience';
      }

      /**
       * Gets the plugin definition.
       */
      public function getPluginDefinition(): array {
        return ['id' => 'test_audience'];
      }

    };
    $audience_manager = $this->createMock(CampaignAudienceManager::class);
    $audience_manager->method('createInstance')->willReturn($audience);
    $this->container
      ->set('plugin.manager.lettermint_campaign_audience', $audience_manager);
  }

  /**
   * Creates a campaign scheduled a minute ago.
   */
  protected function createScheduledCampaign(): CampaignInterface {
    $campaign = $this->createCampaign(['topic' => $this->topic->id()]);
    $campaign->schedule(time() - 60)->save();
    $this->campaignIds[] = (int) $campaign->id();
    return $campaign;
  }

  /**
   * Creates a sending campaign with its key-value entry.
   */
  protected function createSendingCampaign(int $chunks): CampaignInterface {
    $campaign = $this->createScheduledCampaign();
    $campaign->startSending(time())->save();
    $this->setSendingEntry($campaign, ['chunks' => $chunks, 'done' => []]);
    return $campaign;
  }

  /**
   * Creates a queued message of a campaign, as the worker would have.
   *
   * @param \Drupal\lettermint_campaign\Entity\CampaignInterface $campaign
   *   The campaign.
   * @param array<string, mixed> $values
   *   Values that replace the defaults.
   */
  protected function createCampaignMessage(CampaignInterface $campaign, array $values = []): LettermintMessageInterface {
    $message = $this->createMessage($values + [
      'route' => $this->topic->getRouteId(),
    ]);
    $message->addTag('campaign', (string) $campaign->id())->save();
    return $message;
  }

  /**
   * Processes a recipients item with a new worker.
   *
   * @param \Drupal\lettermint_campaign\Entity\CampaignInterface $campaign
   *   The campaign.
   * @param int $chunk
   *   The chunk number.
   * @param int[] $uids
   *   The user IDs of the chunk.
   */
  protected function processRecipients(CampaignInterface $campaign, int $chunk, array $uids): void {
    $this->container
      ->get('plugin.manager.queue_worker')
      ->createInstance(CampaignSender::QUEUE)
      ->processItem([
        'campaign' => (int) $campaign->id(),
        'chunk' => $chunk,
        'uids' => $uids,
      ]);
  }

  /**
   * Claims and deletes every item of the in-memory recipients queue.
   *
   * @return array<int, array{campaign: int, chunk: int, uids: int[]}>
   *   The item data, in queue order.
   */
  protected function claimRecipientItems(): array {
    $queue = $this->queues[CampaignSender::QUEUE] ?? new Memory(CampaignSender::QUEUE);
    $items = [];
    while ($item = $queue->claimItem()) {
      /** @var object $item */
      $items[] = $item->data;
      $queue->deleteItem($item);
    }
    return $items;
  }

  /**
   * Gets the IDs of the messages tagged with a campaign.
   *
   * @return int[]
   *   The message IDs.
   */
  protected function messageIds(int $campaign_id): array {
    $query = $this->container
      ->get('database')
      ->select('lettermint_message__tags', 't');
    $query->addField('t', 'entity_id');
    $query->condition('t.tags_name', 'campaign')
      ->condition('t.tags_value', (string) $campaign_id);
    return array_map('intval', $query->execute()->fetchCol());
  }

  /**
   * Loads the messages of a campaign and marks them for cleanup.
   *
   * @return \Drupal\lettermint\Entity\LettermintMessageInterface[]
   *   The messages, keyed by ID.
   */
  protected function campaignMessages(CampaignInterface $campaign): array {
    /** @var \Drupal\lettermint\Entity\LettermintMessageInterface[] $messages */
    $messages = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_message')
      ->loadMultiple($this->messageIds((int) $campaign->id()));
    foreach ($messages as $message) {
      $this->markEntityForCleanup($message);
    }
    return $messages;
  }

  /**
   * Counts the non-test messages of a campaign per user.
   *
   * @param \Drupal\lettermint_campaign\Entity\CampaignInterface $campaign
   *   The campaign.
   * @param int[] $uids
   *   The user IDs.
   *
   * @return int[]
   *   The counts, in the order of the user IDs.
   */
  protected function realMessageCounts(CampaignInterface $campaign, array $uids): array {
    $counts = array_fill_keys($uids, 0);
    foreach ($this->campaignMessages($campaign) as $message) {
      if (!$message->isTest()) {
        $counts[$message->getUserId()]++;
      }
    }
    return array_values($counts);
  }

  /**
   * Gets the key-value entry of a sending campaign.
   *
   * @return array{chunks: int, done: int[]}|null
   *   The entry, or NULL when there is none.
   */
  protected function sendingEntry(CampaignInterface $campaign): ?array {
    return $this->container
      ->get('keyvalue')
      ->get(CampaignSender::SENDING_COLLECTION)
      ->get((string) $campaign->id());
  }

  /**
   * Sets the key-value entry of a sending campaign.
   *
   * @param \Drupal\lettermint_campaign\Entity\CampaignInterface $campaign
   *   The campaign.
   * @param array{chunks: int, done: int[]} $entry
   *   The entry.
   */
  protected function setSendingEntry(CampaignInterface $campaign, array $entry): void {
    $this->container
      ->get('keyvalue')
      ->get(CampaignSender::SENDING_COLLECTION)
      ->set((string) $campaign->id(), $entry);
  }

  /**
   * Reloads a campaign from the database.
   */
  protected function reloadCampaign(CampaignInterface $campaign): CampaignInterface {
    $stored_campaign = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_campaign')
      ->loadUnchanged($campaign->id());
    $this->assertInstanceOf(CampaignInterface::class, $stored_campaign);
    return $stored_campaign;
  }

}
