<?php

namespace Drupal\Tests\lettermint_checks\ExistingSite;

use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint\Event\WebhookEventType;
use Drupal\lettermint_checks\CheckStatus;
use Drupal\lettermint_checks\Exception\CheckRefusedException;
use Drupal\lettermint_checks\Plugin\BroadcastBuilder\CheckBuilder;
use Drupal\lettermint_checks\Plugin\CheckScenario\CheckScenarioInterface;
use Drupal\Tests\lettermint_broadcast\Traits\BroadcastTestTrait;
use Drupal\Tests\lettermint_checks\Traits\CheckRunTestTrait;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the broadcast check scenarios through the broadcast worker.
 *
 * The Lettermint API is a mock, and the broadcast queue a double that records
 * the enqueued items, so the site's queue stays untouched.
 */
#[Group('lettermint_checks')]
class BroadcastScenariosTest extends ExistingSiteBase {

  use BroadcastTestTrait;
  use CheckRunTestTrait;
  use StringTranslationTrait;

  /**
   * The ID of the temporary broadcast route.
   */
  protected string $routeSlug;

  /**
   * The staff inbox of the check recipients, in mixed case.
   */
  protected string $staffInbox;

  /**
   * Configures the tokens, webhooks and a staff inbox; creates the route.
   */
  protected function setUp(): void {

    parent::setUp();

    $this->setWebhookSecret('whsec_test');
    $suffix = mb_strtolower($this->randomMachineName());
    $this->staffInbox = 'Check.Staff+' . $suffix . '@Example.org';
    $settings = Settings::getAll();
    $settings['lettermint']['webhook_id'] = 'test-webhook';
    $settings['lettermint']['check_recipients'] = [$this->staffInbox];
    new Settings($settings);
    $this->useTokens('lm_sending_test', 'lm_team_test');
    $this->useRecordingQueue();

    $route = LettermintRoute::create([
      'id' => 'test-check-broadcast-' . $suffix,
      'label' => 'Test check broadcast',
      'route_type' => LettermintRoute::ROUTE_TYPE_BROADCAST,
      'default' => FALSE,
    ]);
    $route->save();
    $this->markEntityForCleanup($route);
    $this->routeSlug = (string) $route->id();
  }

  /**
   * Removes payloads, runs and event queue items; restores the settings.
   */
  protected function tearDown(): void {
    $this->deleteBroadcastPayloads();
    $this->cleanupRuns();
    $this->restoreBroadcastSettings();
    parent::tearDown();
  }

  /**
   * Tests that a batch run goes out as one request built by the check builder.
   */
  public function testBatchSendsOneRequest(): void {

    $run_id = $this->start('broadcast_batch');
    $messages = $this->runMessages($run_id);
    $emails = [];
    $message_ids = [];
    foreach ($messages as $message) {
      $this->assertTrue($message->isTest());
      $this->assertSame($run_id, $message->getTag('check'));
      $this->assertSame('broadcast_batch', $message->getTag('check_scenario'));
      $this->assertSame($this->routeSlug, $message->getRouteSlug());
      $emails[] = $message->getEmail();
      $message_ids[] = (int) $message->id();
    }
    $test_addresses = CheckScenarioInterface::TEST_ADDRESSES;
    $this->assertEqualsCanonicalizing($test_addresses, $emails);
    $this->assertCount(1, $this->requeuedItems);
    $item = $this->requeuedItems[0];
    $this->assertSame($message_ids, $item['messages']);
    $this->assertSame(CheckBuilder::ID, $item['builder']);

    $this->sendItem($item);

    $this->assertCount(1, $this->history);
    $items = $this->requestItems(0);
    $this->assertCount(5, $items);
    $url = Url::fromRoute('<front>', [], ['absolute' => TRUE])->toString();
    foreach ($items as $batch_item) {
      $this->assertSame('[Check] Lettermint broadcast check', $batch_item['subject']);
      $this->assertStringContainsString('href="' . $url . '"', $batch_item['html']);
      $this->assertStringContainsString($url, $batch_item['text']);
    }
  }

  /**
   * Tests that the batch and the spam complaint runs pass with webhooks.
   *
   * The hard bounces pass without a suppression and the out-of-band bounce
   * without a delivery, since the docs promise neither for test addresses.
   */
  public function testScenariosPass(): void {

    $delivered = WebhookEventType::MessageDelivered;

    $run_id = $this->start('broadcast_batch');
    $this->sendItem($this->requeuedItems[0]);
    $messages = [];
    foreach ($this->runMessages($run_id) as $message) {
      $messages[$message->getEmail()] = $message;
    }
    $data = static fn ($message) => ['message_id' => $message->getMessageId()];

    $ok = $messages[CheckScenarioInterface::OK];
    $this->postMessageEvent(WebhookEventType::MessageCreated, $ok, $data($ok));
    $this->postMessageEvent($delivered, $ok, $data($ok));
    $soft = $messages[CheckScenarioInterface::SOFT_BOUNCE];
    $this->postMessageEvent(WebhookEventType::MessageSoftBounced, $soft, $data($soft));
    $hard = $messages[CheckScenarioInterface::HARD_BOUNCE];
    $this->postMessageEvent(WebhookEventType::MessageHardBounced, $hard, $data($hard));
    $spam = $messages[CheckScenarioInterface::SPAM_COMPLAINT];
    $this->postMessageEvent($delivered, $spam, $data($spam));
    $this->assertStatus(CheckStatus::Waiting, $run_id);
    $this->postMessageEvent(WebhookEventType::MessageSpamComplaint, $spam, $data($spam));
    $dsn = $messages[CheckScenarioInterface::DSN];
    $this->postMessageEvent(WebhookEventType::MessageHardBounced, $dsn, $data($dsn));
    $this->assertStatus(CheckStatus::Passed, $run_id);

    $run_id = $this->start('broadcast_spam_complaint');
    $this->assertCount(2, $this->requeuedItems);
    $spam = $this->runMessages($run_id)[0];
    $this->assertSame(CheckScenarioInterface::SPAM_COMPLAINT, $spam->getEmail());
    $this->postMessageEvent($delivered, $spam);
    $this->assertStatus(CheckStatus::Waiting, $run_id);
    $this->postMessageEvent(WebhookEventType::MessageSpamComplaint, $spam);
    $this->assertStatus(CheckStatus::Passed, $run_id);
  }

  /**
   * Tests that the engagement run sends to the chosen staff inbox only.
   *
   * An address outside the staff inboxes is refused before anything is
   * created.
   */
  public function testEngagementSendsToStaffInbox(): void {

    $run_id = $this->start('broadcast_engagement', [
      'recipient' => $this->staffInbox,
    ]);
    $messages = $this->runMessages($run_id);
    $this->assertCount(1, $messages);
    $this->assertSame($this->staffInbox, $messages[0]->getEmail());
    $this->assertStatus(CheckStatus::Manual, $run_id);
    $this->postMessageEvent(WebhookEventType::MessageOpened, $messages[0]);
    $this->assertStatus(CheckStatus::Manual, $run_id);

    $outsider = 'Check.Outsider+' . $this->randomMachineName() . '@Example.org';
    try {
      $this->checkRuns()->start($this->scenario('broadcast_engagement'), [
        'route' => $this->routeSlug,
        'recipient' => $outsider,
      ]);
      $this->fail('A recipient outside the staff inboxes was accepted.');
    }
    catch (CheckRefusedException) {
    }
    $count = \Drupal::entityQuery('lettermint_message')
      ->accessCheck(FALSE)
      ->condition('email', $outsider)
      ->count()
      ->execute();
    $this->assertSame(0, (int) $count);
    $this->assertCount(1, $this->requeuedItems);
  }

  /**
   * Tests that the requirements list a missing sending token.
   */
  public function testRequiresSendingToken(): void {

    $scenario = $this->scenario('broadcast_batch');
    $this->assertSame([], $scenario->requirements());

    $this->useTokens(NULL, 'lm_team_test');
    $requirements = array_map('strval', $scenario->requirements());
    $missing_token = (string) $this->t('No sending token is configured.');
    $this->assertContains($missing_token, $requirements);
  }

  /**
   * Starts a run on the test route and marks its messages for cleanup.
   *
   * @param string $plugin_id
   *   The plugin ID of the scenario.
   * @param array<string, mixed> $options
   *   The options besides the route.
   *
   * @return string
   *   The run ID.
   */
  protected function start(string $plugin_id, array $options = []): string {
    $options += ['route' => $this->routeSlug];
    $run_id = $this->checkRuns()->start($this->scenario($plugin_id), $options);
    $this->runIds[] = $run_id;
    foreach ($this->runMessages($run_id) as $message) {
      $this->markEntityForCleanup($message);
      $this->messageUuids[] = $message->uuid();
    }
    return $run_id;
  }

  /**
   * Sends a recorded queue item with the worker; Lettermint accepts all.
   *
   * @param array<string, mixed> $item
   *   The data of the queue item.
   */
  protected function sendItem(array $item): void {
    $lettermint_ids = [];
    foreach ($item['messages'] as $message_id) {
      $lettermint_ids[] = 'lm-' . $message_id . '-' . $this->randomMachineName();
    }
    $this->useResponses([$this->batchResponse($lettermint_ids)]);
    $this->processItem($item['messages'], $item);
  }

  /**
   * Creates a scenario.
   */
  protected function scenario(string $plugin_id): CheckScenarioInterface {
    return \Drupal::service('plugin.manager.lettermint_check_scenario')
      ->createInstance($plugin_id);
  }

}
