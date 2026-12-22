<?php

namespace Drupal\Tests\lettermint_campaign\ExistingSite;

use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Site\Settings;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Service\CampaignSender;
use Drupal\Tests\lettermint_broadcast\Traits\BroadcastTestTrait;
use Drupal\Tests\lettermint_campaign\Traits\CampaignTestTrait;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests test sends of campaigns: the service, the form and its access.
 *
 * The broadcast queue records its items, so the site's real queue is never
 * touched. The form is submitted in the test process only: a browser
 * submission would enqueue into the site's real queue.
 */
#[Group('lettermint_campaign')]
class CampaignTestSendTest extends ExistingSiteBase {

  use BroadcastTestTrait;
  use CampaignTestTrait;

  /**
   * The path of the campaign list.
   */
  const string COLLECTION = 'admin/content/lettermint/campaigns';

  /**
   * The check recipients, with awkward addresses.
   */
  const array CHECK_RECIPIENTS = [
    "O'Neil+Check@Example.com",
    'Mixed.CASE+check@Example.ORG',
  ];

  /**
   * The topic of the campaigns.
   */
  protected TopicInterface $topic;

  /**
   * The settings before the check recipients were set.
   *
   * @var array<string, mixed>
   */
  protected array $settingsBeforeCheckRecipients = [];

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

    $this->useRecordingQueue();
    $this->topic = $this->createCampaignTopic();
    $route = LettermintRoute::load($this->topic->getRouteSlug());
    $this->assertInstanceOf(LettermintRoute::class, $route);
    $route->set('track_opens', TRUE)->save();

    $this->settingsBeforeCheckRecipients = Settings::getAll();
    $settings = $this->settingsBeforeCheckRecipients;
    $settings['lettermint']['check_recipients'] = static::CHECK_RECIPIENTS;
    new Settings($settings);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {

    if ($this->settingsBeforeCheckRecipients !== []) {
      new Settings($this->settingsBeforeCheckRecipients);
    }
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
   * Tests that each chosen address gets one test message, enqueued once.
   */
  public function testSendTestCreatesMessages(): void {

    $staff = $this->createAwkwardUser(['send lettermint campaigns']);
    $campaign = $this->createTestCampaign();

    // The check recipient is chosen in another case and twice.
    $message_ids = $this->container
      ->get(CampaignSender::class)
      ->sendTest($campaign, $staff, [
        $staff->getEmail(),
        'mixed.case+CHECK@example.org',
        static::CHECK_RECIPIENTS[1],
      ]);

    $messages = $this->campaignMessages($campaign);
    $this->assertCount(2, $messages);
    $this->assertEqualsCanonicalizing(array_keys($messages), $message_ids);
    $by_email = [];
    foreach ($messages as $message) {
      $by_email[$message->getEmail()] = $message;
      $this->assertTrue($message->isTest());
      $this->assertSame('broadcast', $message->getMessageType());
      $this->assertSame(LettermintMessageInterface::STATUS_QUEUED, $message->getStatus());
      $this->assertSame($this->topic->getRouteSlug(), $message->getRouteSlug());
      $expected_key = 'campaign-' . $campaign->id() . '-test-' . $message->uuid();
      $this->assertSame($expected_key, $message->getIdempotencyKey());
      $this->assertSame((string) $campaign->id(), $message->getTag('campaign'));
      $this->assertSame($this->topic->id(), $message->getTag('topic'));
      $this->assertTrue($message->tracksOpens());
      $this->assertFalse($message->tracksClicks());
    }
    $this->assertSame([$staff->getEmail(), static::CHECK_RECIPIENTS[1]], array_keys($by_email));
    $this->assertSame((int) $staff->id(), $by_email[$staff->getEmail()]->getUserId());
    $this->assertNull($by_email[static::CHECK_RECIPIENTS[1]]->getUserId());

    $this->assertCount(1, $this->requeuedItems);
    $this->assertSame('lettermint_campaign', $this->requeuedItems[0]['builder']);
    $this->assertEqualsCanonicalizing($message_ids, $this->requeuedItems[0]['messages']);
    $stored_campaign = $this->reloadCampaign($campaign);
    $this->assertSame(CampaignInterface::STATUS_DRAFT, $stored_campaign->getStatus());
  }

  /**
   * Tests that addresses outside the list and stopped campaigns are refused.
   */
  public function testSendTestRefuses(): void {

    $staff = $this->createAwkwardUser(['send lettermint campaigns']);
    $sender = $this->container->get(CampaignSender::class);
    $campaign = $this->createTestCampaign();

    try {
      $sender->sendTest($campaign, $staff, [
        static::CHECK_RECIPIENTS[0],
        "O'Neil+Other@Example.com",
      ]);
      $this->fail('An address outside the list was accepted.');
    }
    catch (\InvalidArgumentException) {
    }
    $this->assertSame([], $this->campaignMessages($campaign));
    $this->assertSame([], $this->requeuedItems);

    // A scheduled campaign can be tested, a sending, sent or canceled one
    // can't.
    $campaign->schedule(time() + 3600)->save();
    $sender->sendTest($campaign, $staff, [static::CHECK_RECIPIENTS[0]]);
    $this->assertCount(1, $this->campaignMessages($campaign));
    $stored_campaign = $this->reloadCampaign($campaign);
    $this->assertSame(CampaignInterface::STATUS_SCHEDULED, $stored_campaign->getStatus());
    $this->assertTrue($campaign->access('test_send', $staff));

    $sending = $this->createTestCampaign();
    $sending->schedule(time() + 3600)->startSending(time())->save();
    $sent = $this->createTestCampaign();
    $sent->schedule(time() + 3600)
      ->startSending(time())
      ->markSent(time())
      ->save();
    $canceled = $this->createTestCampaign();
    $canceled->cancel()->save();
    foreach ([$sending, $sent, $canceled] as $stopped_campaign) {
      $this->assertFalse($stopped_campaign->access('test_send', $staff));
      try {
        $sender->sendTest($stopped_campaign, $staff, [static::CHECK_RECIPIENTS[0]]);
        $this->fail('A ' . $stopped_campaign->getStatus() . ' campaign was tested.');
      }
      catch (\LogicException) {
      }
      $this->assertSame([], $this->campaignMessages($stopped_campaign));
    }
  }

  /**
   * Tests that the form sends the chosen addresses and refuses others.
   */
  public function testForm(): void {

    $staff = $this->createAwkwardUser(['send lettermint campaigns']);
    $campaign = $this->createTestCampaign();
    $this->container->get('account_switcher')->switchTo($staff);
    try {
      // A hand-posted address outside the list.
      $form_state = $this->submitTestSendForm($campaign, [
        "O'Neil+Other@Example.com" => "O'Neil+Other@Example.com",
      ]);
      $this->assertNotSame([], $form_state->getErrors());
      $this->assertSame([], $this->campaignMessages($campaign));
      $this->assertSame([], $this->requeuedItems);

      $form_state = $this->submitTestSendForm($campaign, [
        $staff->getEmail() => $staff->getEmail(),
        static::CHECK_RECIPIENTS[0] => static::CHECK_RECIPIENTS[0],
      ]);
      $this->assertSame([], $form_state->getErrors());
      $emails = [];
      foreach ($this->campaignMessages($campaign) as $message) {
        $emails[] = $message->getEmail();
      }
      $expected_emails = [$staff->getEmail(), static::CHECK_RECIPIENTS[0]];
      $this->assertEqualsCanonicalizing($expected_emails, $emails);
      $this->assertCount(1, $this->requeuedItems);
    }
    finally {
      $this->container->get('account_switcher')->switchBack();
    }
  }

  /**
   * Tests that the tab needs the permission to send and a testable status.
   */
  public function testAccess(): void {

    $staff = $this->createAwkwardUser(['send lettermint campaigns']);
    $editor = $this->createAwkwardUser(['edit lettermint campaigns']);
    $campaign = $this->createTestCampaign();
    $sending = $this->createTestCampaign();
    $sending->schedule(time() + 3600)->startSending(time())->save();

    $this->assertTrue($campaign->access('test_send', $staff));
    $this->assertFalse($campaign->access('test_send', $editor));

    $test_path = static::COLLECTION . '/' . $campaign->id() . '/test';
    $sending_test_path = static::COLLECTION . '/' . $sending->id() . '/test';
    $this->drupalLogin($staff);
    $this->drupalGet($test_path);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains($staff->getEmail());
    $this->drupalGet(static::COLLECTION);
    $this->assertSession()->linkByHrefExists($test_path);
    $this->drupalGet($sending_test_path, [], ['Accept' => 'text/html']);
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($editor);
    $this->drupalGet($test_path, [], ['Accept' => 'text/html']);
    $this->assertSession()->statusCodeEquals(403);

    // Two staff members with the same permissions each see their own
    // address, not a cached copy of the other's form.
    $role_id = $this->createRole(['send lettermint campaigns']);
    $first_staff = $this->createAwkwardUser([], ['roles' => [$role_id]]);
    $second_staff = $this->createAwkwardUser([], ['roles' => [$role_id]]);
    $this->drupalLogin($first_staff);
    $this->drupalGet($test_path);
    $this->assertSession()->pageTextContains($first_staff->getEmail());
    $this->drupalLogin($second_staff);
    $this->drupalGet($test_path);
    $this->assertSession()->pageTextContains($second_staff->getEmail());
    $this->assertSession()->pageTextNotContains($first_staff->getEmail());
  }

  /**
   * Tests that a staff subscriber's test message doesn't stop the real one.
   */
  public function testTestMessageDoesNotBlockRealMessage(): void {

    $staff = $this->createAwkwardUser(['send lettermint campaigns']);
    $this->createSubscriptionRow($staff, $this->topic, SubscriptionInterface::STATUS_SUBSCRIBED);
    $campaign = $this->createTestCampaign();
    $this->container
      ->get(CampaignSender::class)
      ->sendTest($campaign, $staff, [$staff->getEmail()]);

    $campaign->schedule(time() + 3600)->startSending(time())->save();
    $this->container
      ->get('keyvalue')
      ->get(CampaignSender::SENDING_COLLECTION)
      ->set((string) $campaign->id(), ['chunks' => 1, 'done' => []]);
    $this->container
      ->get('plugin.manager.queue_worker')
      ->createInstance(CampaignSender::QUEUE)
      ->processItem([
        'campaign' => (int) $campaign->id(),
        'chunk' => 0,
        'uids' => [(int) $staff->id()],
      ]);

    $keys = [];
    foreach ($this->campaignMessages($campaign) as $message) {
      $this->assertSame((int) $staff->id(), $message->getUserId());
      $keys[(int) $message->isTest()] = $message->getIdempotencyKey();
    }
    $this->assertCount(2, $keys);
    $this->assertSame('campaign-' . $campaign->id() . '-' . $staff->id(), $keys[0]);
    $this->assertStringStartsWith('campaign-' . $campaign->id() . '-test-', $keys[1]);
  }

  /**
   * Creates a draft campaign of the topic and remembers its ID.
   */
  protected function createTestCampaign(): CampaignInterface {
    $campaign = $this->createCampaign(['topic' => $this->topic->id()]);
    $this->campaignIds[] = (int) $campaign->id();
    return $campaign;
  }

  /**
   * Submits the test send form in the test process.
   *
   * @param \Drupal\lettermint_campaign\Entity\CampaignInterface $campaign
   *   The campaign.
   * @param array<string, string> $addresses
   *   The values of the checked checkboxes.
   */
  protected function submitTestSendForm(CampaignInterface $campaign, array $addresses): FormStateInterface {
    $form_object = $this->container
      ->get('entity_type.manager')
      ->getFormObject('lettermint_campaign', 'test_send');
    $form_object->setEntity($campaign);
    $form_state = new FormState();
    $form_state->setValues([
      'addresses' => $addresses,
      'op' => 'Send test',
    ]);
    $this->container
      ->get('form_builder')
      ->submitForm($form_object, $form_state);
    return $form_state;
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
