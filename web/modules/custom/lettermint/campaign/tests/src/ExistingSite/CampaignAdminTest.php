<?php

namespace Drupal\Tests\lettermint_campaign\ExistingSite;

use Drupal\Core\Form\FormState;
use Drupal\lettermint_campaign\CampaignPromotionManager;
use Drupal\lettermint_campaign\Entity\Campaign;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\Tests\lettermint_campaign\Traits\CampaignTestTrait;
use Drupal\Tests\lettermint_campaign\Traits\TestCampaignPromotion;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the campaign workflow through the admin forms, and its access.
 */
#[Group('lettermint_campaign')]
class CampaignAdminTest extends ExistingSiteBase {

  use CampaignTestTrait;

  /**
   * The path of the campaign list.
   */
  const string COLLECTION = 'admin/content/lettermint/campaigns';

  /**
   * The topic of the campaigns.
   */
  protected TopicInterface $topic;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->topic = $this->createCampaignTopic();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->deleteCampaignTopics();
    parent::tearDown();
  }

  /**
   * Tests creating, scheduling, unscheduling and canceling a campaign.
   */
  public function testWorkflowThroughForms(): void {

    $staff = $this->createAwkwardUser([
      'create lettermint campaigns',
      'edit lettermint campaigns',
      'send lettermint campaigns',
    ]);
    $this->drupalLogin($staff);

    // Without promotion plugins the form says so and still saves.
    $label = 'Test campaign ' . $this->randomMachineName();
    $this->drupalGet(static::COLLECTION . '/add');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('No promotions are available');
    $this->submitForm([
      'label[0][value]' => $label,
      'subject[0][value]' => "O'Neil's news",
      'preheader[0][value]' => 'What is new',
      'topic' => $this->topic->id(),
    ], 'Save');
    $campaign = $this->loadCampaignByLabel($label);
    $this->assertSame(CampaignInterface::STATUS_DRAFT, $campaign->getStatus());
    $this->assertSame("O'Neil's news", $campaign->getSubject());
    $this->assertSame('What is new', $campaign->getPreheader());
    $this->assertSame($this->topic->id(), $campaign->getTopicId());
    $this->assertSame((int) $staff->id(), (int) $campaign->getOwnerId());
    $this->assertSame('topic_subscribers', $campaign->getAudienceId());
    $this->assertSame([], $campaign->getPromotions());
    $this->assertSession()->addressEquals(static::COLLECTION);
    $this->assertSession()->pageTextContains($label);
    $this->assertSession()->elementTextContains('css', '.gin-status', 'Draft');

    $this->drupalGet(static::COLLECTION . '/' . $campaign->id() . '/schedule');
    $date = date('Y-m-d', strtotime('+1 year'));
    $this->submitForm([
      'scheduled_at[date]' => $date,
      'scheduled_at[time]' => '12:00:00',
    ], 'Schedule');
    $campaign = $this->reloadCampaign($campaign);
    $this->assertSame(CampaignInterface::STATUS_SCHEDULED, $campaign->getStatus());
    $this->assertGreaterThan(time(), $campaign->getScheduledAt());

    // A scheduled campaign stays editable.
    $this->drupalGet(static::COLLECTION . '/' . $campaign->id() . '/edit');
    $this->assertSession()->statusCodeEquals(200);

    $this->drupalGet(static::COLLECTION . '/' . $campaign->id() . '/unschedule');
    $this->submitForm([], 'Unschedule');
    $campaign = $this->reloadCampaign($campaign);
    $this->assertSame(CampaignInterface::STATUS_DRAFT, $campaign->getStatus());
    $this->assertNull($campaign->getScheduledAt());

    $this->drupalGet(static::COLLECTION . '/' . $campaign->id() . '/cancel');
    $this->submitForm([], 'Cancel campaign');
    $campaign = $this->reloadCampaign($campaign);
    $this->assertSame(CampaignInterface::STATUS_CANCELED, $campaign->getStatus());

    // A canceled campaign can't be edited or scheduled any more.
    foreach (['edit', 'schedule', 'cancel'] as $operation) {
      $path = static::COLLECTION . '/' . $campaign->id() . '/' . $operation;
      $this->drupalGet($path, [], ['Accept' => 'text/html']);
      $this->assertSession()->statusCodeEquals(403);
    }
  }

  /**
   * Tests that a past date is refused when scheduling.
   */
  public function testScheduleRefusesPastDate(): void {
    $campaign = $this->createCampaign(['topic' => $this->topic->id()]);
    $this->drupalLogin($this->createAwkwardUser(['send lettermint campaigns']));
    $this->drupalGet(static::COLLECTION . '/' . $campaign->id() . '/schedule');
    $this->submitForm([
      'scheduled_at[date]' => date('Y-m-d', strtotime('-1 day')),
      'scheduled_at[time]' => '12:00:00',
    ], 'Schedule');
    $this->assertSession()->pageTextContains('in the future');
    $campaign = $this->reloadCampaign($campaign);
    $this->assertSame(CampaignInterface::STATUS_DRAFT, $campaign->getStatus());
  }

  /**
   * Tests that the transitions write their fields and refuse other statuses.
   */
  public function testTransitionsWriteFields(): void {

    $campaign = $this->createCampaign(['topic' => $this->topic->id()]);
    $this->assertTrue($campaign->isEditable());

    $campaign->schedule(2000000000)->save();
    $campaign = $this->reloadCampaign($campaign);
    $this->assertSame(2000000000, $campaign->getScheduledAt());
    $this->assertTrue($campaign->isEditable());

    $campaign->startSending(1900000000)->save();
    $campaign = $this->reloadCampaign($campaign);
    $this->assertSame(CampaignInterface::STATUS_SENDING, $campaign->getStatus());
    $this->assertSame(1900000000, $campaign->getSendingStartedAt());
    $this->assertFalse($campaign->isEditable());

    try {
      $campaign->schedule(2000000000);
      $this->fail('A sending campaign was scheduled.');
    }
    catch (\LogicException) {
      $this->assertSame(CampaignInterface::STATUS_SENDING, $campaign->getStatus());
    }

    $campaign->markSent(1900000100)->save();
    $stats = ['accepted' => 2, 'rates' => ['open' => 0.5]];
    $campaign->close(1902592100, $stats)->save();
    $campaign = $this->reloadCampaign($campaign);
    $this->assertSame(CampaignInterface::STATUS_CLOSED, $campaign->getStatus());
    $this->assertSame(1900000100, $campaign->getSentAt());
    $this->assertSame(1902592100, $campaign->getClosedAt());
    $this->assertSame($stats, $campaign->getStats());
  }

  /**
   * Tests who may list, create, edit, delete and send campaigns.
   */
  public function testPermissions(): void {

    $creator = $this->createAwkwardUser(['create lettermint campaigns']);
    $editor = $this->createAwkwardUser(['edit lettermint campaigns']);
    $deleter = $this->createAwkwardUser(['delete lettermint campaigns']);
    $sender = $this->createAwkwardUser(['send lettermint campaigns']);
    $other = $this->createAwkwardUser();
    $access_handler = $this->container
      ->get('entity_type.manager')
      ->getAccessControlHandler('lettermint_campaign');
    $this->assertTrue($access_handler->createAccess(NULL, $creator));
    $this->assertFalse($access_handler->createAccess(NULL, $editor));

    $draft = $this->createCampaign(['topic' => $this->topic->id()]);
    foreach ([$creator, $editor, $deleter, $sender] as $staff) {
      $this->assertTrue($draft->access('view', $staff));
    }
    $this->assertTrue($draft->access('update', $editor));
    $this->assertFalse($draft->access('update', $sender));
    $this->assertTrue($draft->access('delete', $deleter));
    $this->assertFalse($draft->access('delete', $editor));
    $this->assertTrue($draft->access('schedule', $sender));
    $this->assertFalse($draft->access('schedule', $editor));
    $this->assertFalse($draft->access('unschedule', $sender));
    $this->assertTrue($draft->access('cancel', $sender));
    foreach (['view', 'update', 'delete', 'schedule', 'cancel'] as $operation) {
      $this->assertFalse($draft->access($operation, $other), $operation);
    }

    $scheduled = $this->createCampaign(['topic' => $this->topic->id()]);
    $scheduled->schedule(time() + 3600)->save();
    $this->assertTrue($scheduled->access('unschedule', $sender));
    $this->assertFalse($scheduled->access('unschedule', $editor));
    $this->assertFalse($scheduled->access('delete', $deleter));

    // Editing is refused once sending; canceling is still allowed.
    $sending = $this->createCampaign(['topic' => $this->topic->id()]);
    $sending->schedule(time() + 3600)->startSending(time())->save();
    $this->assertFalse($sending->access('update', $editor));
    $this->assertFalse($sending->access('delete', $deleter));
    $this->assertFalse($sending->access('schedule', $sender));
    $this->assertTrue($sending->access('cancel', $sender));

    $canceled = $this->createCampaign(['topic' => $this->topic->id()]);
    $canceled->cancel()->save();
    $this->assertTrue($canceled->access('delete', $deleter));
    $this->assertFalse($canceled->access('update', $editor));

    // A campaign canceled after sending started stays as a record, as do
    // sent and closed ones.
    $canceled_sending = $this->createCampaign(['topic' => $this->topic->id()]);
    $canceled_sending->schedule(time() + 3600)->startSending(time())->save();
    $canceled_sending->cancel()->save();
    $this->assertFalse($canceled_sending->access('delete', $deleter));
    $sent = $this->createCampaign(['topic' => $this->topic->id()]);
    $sent->schedule(time() + 3600)
      ->startSending(time())
      ->markSent(time())
      ->save();
    $this->assertFalse($sent->access('delete', $deleter));
    $sent->close(time(), [])->save();
    $this->assertFalse($sent->access('delete', $deleter));

    // Staff who only send reach the list; others don't.
    $this->drupalLogin($editor);
    $this->drupalGet(static::COLLECTION . '/' . $sending->id() . '/edit', [], ['Accept' => 'text/html']);
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalLogin($sender);
    $this->drupalGet(static::COLLECTION);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains($sending->label());
    $this->drupalLogin($other);
    $this->drupalGet(static::COLLECTION, [], ['Accept' => 'text/html']);
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests that the form stores the settings of the chosen promotions.
   *
   * Runs in the test process, where a stub manager with a test promotion is
   * in place; the site itself ships no promotion plugin.
   */
  public function testPromotionSubforms(): void {

    $promotion_manager = $this->createMock(CampaignPromotionManager::class);
    $promotion_manager->method('getDefinitions')->willReturn([
      'test_promotion' => [
        'id' => 'test_promotion',
        'label' => 'Test promotion',
        'class' => TestCampaignPromotion::class,
      ],
    ]);
    $create_promotion = static fn (string $plugin_id, array $configuration) => new TestCampaignPromotion($configuration, $plugin_id, []);
    $promotion_manager->method('createInstance')
      ->willReturnCallback($create_promotion);
    $this->container
      ->set('plugin.manager.lettermint_campaign_promotion', $promotion_manager);

    $editor = $this->createAwkwardUser([
      'create lettermint campaigns',
      'edit lettermint campaigns',
    ]);
    $this->container->get('account_switcher')->switchTo($editor);
    try {
      $campaign = $this->submitCampaignForm(Campaign::create(), [
        'test_promotion' => [
          'enabled' => 1,
          'settings' => ['picks' => "O'Neil's pick"],
        ],
      ]);
      $this->markEntityForCleanup($campaign);
      $expected = [
        [
          'plugin_id' => 'test_promotion',
          'settings' => ['picks' => "O'Neil's pick"],
        ],
      ];
      $stored_promotions = $this->reloadCampaign($campaign)->getPromotions();
      $this->assertSame($expected, $stored_promotions);

      // Switching the promotion off removes it. An unchecked checkbox is
      // submitted as NULL.
      $campaign = $this->submitCampaignForm($campaign, [
        'test_promotion' => [
          'enabled' => NULL,
          'settings' => ['picks' => ''],
        ],
      ]);
      $this->assertSame([], $this->reloadCampaign($campaign)->getPromotions());
    }
    finally {
      $this->container->get('account_switcher')->switchBack();
    }
  }

  /**
   * Submits the campaign form in the test process.
   *
   * @param \Drupal\lettermint_campaign\Entity\CampaignInterface $campaign
   *   The campaign.
   * @param array<string, mixed> $promotions
   *   The values of the promotion subforms.
   */
  protected function submitCampaignForm(CampaignInterface $campaign, array $promotions): CampaignInterface {
    $operation = $campaign->isNew() ? 'add' : 'edit';
    $form_object = $this->container
      ->get('entity_type.manager')
      ->getFormObject('lettermint_campaign', $operation);
    $form_object->setEntity($campaign);
    $form_state = new FormState();
    $form_state->setValues([
      'label' => [['value' => 'Promoted ' . $this->randomMachineName()]],
      'subject' => [['value' => 'Promoted subject']],
      'topic' => $this->topic->id(),
      'promotions' => $promotions,
      'op' => 'Save',
    ]);
    $this->container
      ->get('form_builder')
      ->submitForm($form_object, $form_state);
    $this->assertSame([], $form_state->getErrors());
    $saved_campaign = $form_object->getEntity();
    $this->assertInstanceOf(CampaignInterface::class, $saved_campaign);
    return $saved_campaign;
  }

  /**
   * Loads the campaign with a label.
   */
  protected function loadCampaignByLabel(string $label): CampaignInterface {
    $campaigns = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_campaign')
      ->loadByProperties(['label' => $label]);
    $this->assertCount(1, $campaigns);
    $campaign = reset($campaigns);
    $this->assertInstanceOf(CampaignInterface::class, $campaign);
    $this->markEntityForCleanup($campaign);
    return $campaign;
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
