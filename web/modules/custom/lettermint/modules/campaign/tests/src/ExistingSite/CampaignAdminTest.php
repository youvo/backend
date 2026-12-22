<?php

namespace Drupal\Tests\lettermint_campaign\ExistingSite;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint_campaign\CampaignPromotionManager;
use Drupal\lettermint_campaign\Entity\Campaign;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Service\CampaignSender;
use Drupal\Tests\lettermint_campaign\Traits\CampaignTestTrait;
use Drupal\Tests\lettermint_campaign\Traits\TestCampaignPromotion;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the campaign workflow through the admin forms, and its access.
 */
#[Group('lettermint_campaign')]
class CampaignAdminTest extends ExistingSiteBase {

  use CampaignTestTrait;
  use StringTranslationTrait;

  /**
   * The path of the campaign list.
   */
  const string COLLECTION = 'admin/content/lettermint/campaigns';

  /**
   * The topic of the campaigns.
   */
  protected TopicInterface $topic;

  /**
   * The IDs of the campaigns the test started through the sender.
   *
   * @var int[]
   */
  protected array $startedCampaignIds = [];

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

    $sending = $this->container
      ->get('keyvalue')
      ->get(CampaignSender::SENDING_COLLECTION);
    foreach ($this->startedCampaignIds as $campaign_id) {
      $sending->delete((string) $campaign_id);
    }

    $this->deleteCampaignTopics();
    parent::tearDown();
  }

  /**
   * Tests creating, scheduling, unscheduling and canceling a campaign.
   */
  public function testWorkflowThroughForms(): void {

    // A site may limit the body to formats of its own, as with an editor.
    $body_formats = $this->container
      ->get('entity_field.manager')
      ->getBaseFieldDefinitions('lettermint_campaign')['body']
      ->getSetting('allowed_formats') ?: [];
    $permissions = [
      'create lettermint campaigns',
      'edit lettermint campaigns',
      'send lettermint campaigns',
    ];
    foreach ($body_formats as $format) {
      $permissions[] = 'use text format ' . $format;
    }
    $staff = $this->createAwkwardUser($permissions);
    $this->drupalLogin($staff);

    // Without a chosen promotion the campaign saves with the default
    // audience.
    $label = 'Test campaign ' . $this->randomMachineName();
    $this->drupalGet(static::COLLECTION . '/add');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()
      ->optionExists('audience[plugin_id]', 'topic_subscribers');
    // On a multilingual site the language select offers only configured
    // languages and starts at the site's default.
    $language_manager = $this->container->get('language_manager');
    $default_langcode = $language_manager->getDefaultLanguage()->getId();
    $other_langcodes = array_diff(array_keys($language_manager->getLanguages()), [$default_langcode]);
    $values = [
      'label[0][value]' => $label,
      'subject[0][value]' => "O'Neil's news",
      'preheader[0][value]' => 'What is new',
      'body[0][value]' => "Hello O'Neil & friends",
      'topic' => $this->topic->id(),
    ];
    $expected_langcode = $default_langcode;
    if ($other_langcodes !== []) {
      $this->assertSession()
        ->fieldValueEquals('langcode[0][value]', $default_langcode);
      $this->assertSession()
        ->optionNotExists('langcode[0][value]', LanguageInterface::LANGCODE_NOT_SPECIFIED);
      $expected_langcode = reset($other_langcodes);
      $values['langcode[0][value]'] = $expected_langcode;
    }
    // The mail's links point to the site the editor works on.
    $site_url = Request::create($this->getSession()->getCurrentUrl())
      ->getSchemeAndHttpHost();
    $this->assertSession()->pageTextContains($site_url);
    $this->submitForm($values, (string) $this->t('Save'));
    $campaign = $this->loadCampaignByLabel($label);
    $this->assertSame($site_url, $campaign->getBaseUrl());
    $this->assertSame($expected_langcode, $campaign->language()->getId());
    $this->assertSame(CampaignInterface::STATUS_DRAFT, $campaign->getStatus());
    $this->assertSame("O'Neil's news", $campaign->getSubject());
    $this->assertSame('What is new', $campaign->getPreheader());
    $this->assertSame("Hello O'Neil & friends", $campaign->getBody());
    $this->assertSame($this->topic->id(), $campaign->getTopicId());
    $this->assertSame((int) $staff->id(), (int) $campaign->getOwnerId());
    $this->assertSame('topic_subscribers', $campaign->getAudienceId());
    $this->assertSame([], $campaign->getAudienceSettings());
    $this->assertSame([], $campaign->getPromotions());
    $this->assertSession()->addressEquals(static::COLLECTION);
    $this->assertSession()->pageTextContains($label);
    $this->assertSession()
      ->elementTextContains('css', '.gin-status', (string) $this->t('Draft'));

    $this->drupalGet(static::COLLECTION . '/' . $campaign->id() . '/schedule');
    $date = date('Y-m-d', strtotime('+1 year'));
    $this->submitForm([
      'scheduled_at[date]' => $date,
      'scheduled_at[time]' => '12:00:00',
    ], (string) $this->t('Schedule'));
    $campaign = $this->reloadCampaign($campaign);
    $this->assertSame(CampaignInterface::STATUS_SCHEDULED, $campaign->getStatus());
    $this->assertGreaterThan(time(), $campaign->getScheduledAt());

    // A scheduled campaign stays editable.
    $this->drupalGet(static::COLLECTION . '/' . $campaign->id() . '/edit');
    $this->assertSession()->statusCodeEquals(200);

    $this->drupalGet(static::COLLECTION . '/' . $campaign->id() . '/unschedule');
    $this->submitForm([], (string) $this->t('Unschedule'));
    $campaign = $this->reloadCampaign($campaign);
    $this->assertSame(CampaignInterface::STATUS_DRAFT, $campaign->getStatus());
    $this->assertNull($campaign->getScheduledAt());

    $this->drupalGet(static::COLLECTION . '/' . $campaign->id() . '/cancel');
    $this->submitForm([], (string) $this->t('Cancel campaign'));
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
    ], (string) $this->t('Schedule'));
    $past_message = $this->t('The time to send has to be in the future.');
    $this->assertSession()->pageTextContains((string) $past_message);
    $campaign = $this->reloadCampaign($campaign);
    $this->assertSame(CampaignInterface::STATUS_DRAFT, $campaign->getStatus());
  }

  /**
   * Tests that the list and the schedule form warn without a sending token.
   */
  public function testWarnsWithoutSendingToken(): void {

    $campaign = $this->createCampaign(['topic' => $this->topic->id()]);
    $warning = (string) $this->t('No Lettermint sending token is set. Scheduled campaigns start at their time, but their messages wait until a sending token is set in settings.php.');
    $settings = Settings::getAll();
    $lettermint = $settings['lettermint'] ?? [];

    try {
      new Settings(['lettermint' => ['sending_token' => NULL] + $lettermint] + $settings);
      $output = $this->renderListAndScheduleForm($campaign);
      $this->assertSame(2, substr_count($output, $warning));

      new Settings(['lettermint' => ['sending_token' => 'lm_sending_test'] + $lettermint] + $settings);
      $output = $this->renderListAndScheduleForm($campaign);
      $this->assertStringNotContainsString($warning, $output);
    }
    finally {
      new Settings($settings);
    }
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
   * Tests that an edit form loaded before cron started the campaign fails.
   *
   * Saving the form's copy would write the old status back over sending.
   */
  public function testStaleEditFormRefusedAfterStart(): void {

    $campaign = $this->createCampaign(['topic' => $this->topic->id()]);
    $campaign->schedule(time() - 60)->save();
    $stale_campaign = $this->reloadCampaign($campaign);
    $this->startThroughSender($campaign);

    $form_state = $this->submitStaleForm($stale_campaign, 'edit', [
      'label' => [['value' => "O'Neil's stale edit"]],
      'subject' => [['value' => 'Stale subject']],
      'topic' => $this->topic->id(),
      'op' => (string) $this->t('Save'),
    ]);

    $this->assertNotSame([], $form_state->getErrors());
    $stored_campaign = $this->reloadCampaign($campaign);
    $this->assertSame(CampaignInterface::STATUS_SENDING, $stored_campaign->getStatus());
    $this->assertNotSame("O'Neil's stale edit", $stored_campaign->label());
  }

  /**
   * Tests that confirm forms loaded before cron started the campaign fail.
   *
   * The schedule form was loaded on a draft that other staff scheduled, the
   * unschedule form on the scheduled campaign; then cron started it.
   */
  public function testStaleConfirmFormsRefusedAfterStart(): void {

    $draft = $this->createCampaign(['topic' => $this->topic->id()]);
    $stale_draft = $this->reloadCampaign($draft);
    $draft->schedule(time() - 60)->save();
    $this->startThroughSender($draft);
    $this->submitStaleForm($stale_draft, 'schedule', [
      'scheduled_at' => [
        'date' => date('Y-m-d', strtotime('+1 day')),
        'time' => '12:00:00',
      ],
      'op' => (string) $this->t('Schedule'),
    ]);
    $draft_status = $this->reloadCampaign($draft)->getStatus();
    $this->assertSame(CampaignInterface::STATUS_SENDING, $draft_status);
    $this->assertCount(1, $this->takeErrorMessages());

    $scheduled = $this->createCampaign(['topic' => $this->topic->id()]);
    $scheduled->schedule(time() - 60)->save();
    $stale_scheduled = $this->reloadCampaign($scheduled);
    $this->startThroughSender($scheduled);
    $this->submitStaleForm($stale_scheduled, 'unschedule', [
      'op' => (string) $this->t('Unschedule'),
    ]);
    $scheduled_status = $this->reloadCampaign($scheduled)->getStatus();
    $this->assertSame(CampaignInterface::STATUS_SENDING, $scheduled_status);
    $this->assertCount(1, $this->takeErrorMessages());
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

    // The delete form of a canceled campaign, whose edit form is refused,
    // leads back to the list.
    $this->drupalLogin($deleter);
    $this->drupalGet(static::COLLECTION . '/' . $canceled->id() . '/delete');
    $this->assertSession()->statusCodeEquals(200);
    $cancel_link = $this->assertSession()->elementExists('css', '#edit-cancel');
    $cancel_url = UrlHelper::parse((string) $cancel_link->getAttribute('href'));
    $this->assertStringEndsWith('/' . static::COLLECTION, $cancel_url['path']);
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
   * Renders the campaign list and a campaign's schedule form in the process.
   */
  protected function renderListAndScheduleForm(CampaignInterface $campaign): string {
    $list = $this->container
      ->get('entity_type.manager')
      ->getListBuilder('lettermint_campaign')
      ->render();
    $form = $this->container
      ->get('entity.form_builder')
      ->getForm($campaign, 'schedule');
    $renderer = $this->container->get('renderer');
    return $renderer->renderInIsolation($list) . $renderer->renderInIsolation($form);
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
      'op' => (string) $this->t('Save'),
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
   * Starts a due campaign as cron would.
   *
   * The test topic has no subscribers, so no recipients item is created.
   */
  protected function startThroughSender(CampaignInterface $campaign): void {
    $this->startedCampaignIds[] = (int) $campaign->id();
    $started = $this->container
      ->get(CampaignSender::class)
      ->start($campaign);
    $this->assertTrue($started);
  }

  /**
   * Submits a campaign form in the test process on a stale copy.
   *
   * @param \Drupal\lettermint_campaign\Entity\CampaignInterface $stale_campaign
   *   The copy the form was loaded with.
   * @param string $operation
   *   The form operation.
   * @param array<string, mixed> $values
   *   The submitted values.
   */
  protected function submitStaleForm(CampaignInterface $stale_campaign, string $operation, array $values): FormStateInterface {
    $form_object = $this->container
      ->get('entity_type.manager')
      ->getFormObject('lettermint_campaign', $operation);
    $form_object->setEntity($stale_campaign);
    $form_state = new FormState();
    $form_state->setValues($values);
    $this->container
      ->get('form_builder')
      ->submitForm($form_object, $form_state);
    return $form_state;
  }

  /**
   * Gets the error messages shown so far and removes all messages.
   *
   * @return array<int, string|\Stringable>
   *   The error messages.
   */
  protected function takeErrorMessages(): array {
    $messenger = $this->container->get('messenger');
    $errors = $messenger->messagesByType('error');
    $messenger->deleteAll();
    return $errors;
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
