<?php

namespace Drupal\Tests\lettermint_checks\ExistingSite;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint\Event\LettermintWebhook;
use Drupal\lettermint_checks\CheckExpectation;
use Drupal\lettermint_checks\CheckStatus;
use Drupal\lettermint_checks\Exception\CheckRefusedException;
use Drupal\lettermint_checks\Plugin\LettermintCheckScenario\LettermintCheckScenarioBase;
use Drupal\lettermint_checks\Service\CheckRuns;
use Drupal\Tests\lettermint_checks\Traits\CheckRunTestTrait;
use Drupal\Tests\lettermint_checks\Traits\TestCheckScenario;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests starting check runs and evaluating them against webhooks.
 */
#[Group('lettermint_checks')]
class CheckRunsTest extends ExistingSiteBase {

  use CheckRunTestTrait;

  /**
   * The ID of the route of the test messages.
   */
  protected string $routeId;

  /**
   * The plugin ID of the test scenario, unique per test.
   */
  protected string $scenarioId;

  /**
   * The prefix of the idempotency keys of the test messages.
   */
  protected string $keyPrefix;

  /**
   * Creates the route and sets the webhook secret.
   */
  protected function setUp(): void {
    parent::setUp();
    $suffix = mb_strtolower($this->randomMachineName());
    $route = LettermintRoute::create([
      'id' => 'test-checks-' . $suffix,
      'label' => 'Test checks',
      'route_type' => LettermintRoute::ROUTE_TYPE_BROADCAST,
      'default' => FALSE,
    ]);
    $route->save();
    $this->markEntityForCleanup($route);
    $this->routeId = (string) $route->id();
    $this->scenarioId = 'test_check_' . $suffix;
    $this->keyPrefix = 'test-check-' . $suffix . '-';
    $this->setWebhookSecret('whsec_test');
  }

  /**
   * Removes the runs and the queue items of the posted events.
   */
  protected function tearDown(): void {
    $this->cleanupRuns();
    parent::tearDown();
  }

  /**
   * Tests that a run waits, then passes once processed webhooks arrive.
   */
  public function testPassesOnceWebhooksArrive(): void {

    $created = LettermintWebhook::MessageCreated;
    $delivered = LettermintWebhook::MessageDelivered;
    $expectation = CheckExpectation::events(
      [$created, $delivered],
      ['delivery_status' => 'delivered', 'message_id' => TRUE],
    );
    $run_id = $this->start([
      LettermintCheckScenarioBase::OK => $expectation,
    ]);

    $run = $this->checkRuns()->load($run_id);
    $this->assertSame($this->scenarioId, $run['scenario']);
    $this->assertSame('Test check', $run['label']);
    $this->assertFalse($run['manual']);
    $this->assertSame((int) \Drupal::currentUser()->id(), $run['uid']);
    $this->assertCount(1, $run['messages']);
    $message = $this->runMessages($run_id)[0];
    $this->assertTrue($message->isTest());
    $this->assertSame($run_id, $message->getTag('check'));
    $this->assertSame($this->scenarioId, $message->getTag('check_scenario'));
    $stored = $run['messages'][$message->id()]['expectation'];
    $this->assertEquals($expectation, $stored);
    $recent_ids = array_column($this->checkRuns()->recent(100), 'id');
    $this->assertContains($run_id, $recent_ids);

    $this->assertStatus(CheckStatus::Waiting, $run_id);
    $data = ['message_id' => 'lm-' . $this->randomMachineName()];
    $this->deliver($created, $message, $data);
    $this->assertStatus(CheckStatus::Waiting, $run_id);
    $this->deliver($delivered, $message, $data);

    $result = $this->checkRuns()->evaluate($run_id);
    $this->assertSame(CheckStatus::Passed, $result->status);
    $received = $result->messages[$message->id()]['received'];
    $webhooks = array_column($received, 'webhook');
    $this->assertSame([$created, $delivered], $webhooks);
    $this->assertIsInt($received[0]['time']);
  }

  /**
   * Tests that either outcome of a hard bounce passes.
   *
   * The first run gets the hard bounce and the suppression, which carries no
   * message but the address; a later one finds the address suppressed.
   */
  public function testAlternativeOutcomePasses(): void {

    $expectations = [
      LettermintCheckScenarioBase::HARD_BOUNCE => CheckExpectation::events([
        LettermintWebhook::MessageHardBounced,
        LettermintWebhook::SuppressionAdded,
      ])->orEvents([LettermintWebhook::MessageSuppressed]),
    ];

    $first_run_id = $this->start($expectations);
    $message = $this->runMessages($first_run_id)[0];
    $this->deliver(LettermintWebhook::MessageHardBounced, $message);
    $this->assertStatus(CheckStatus::Waiting, $first_run_id);
    $this->deliverSuppression(LettermintCheckScenarioBase::HARD_BOUNCE);
    $this->assertStatus(CheckStatus::Passed, $first_run_id);

    $second_run_id = $this->start($expectations);
    $message = $this->runMessages($second_run_id)[0];
    $this->deliver(LettermintWebhook::MessageSuppressed, $message);
    $this->assertStatus(CheckStatus::Passed, $second_run_id);
  }

  /**
   * Tests which events are recorded on a run.
   *
   * A suppression counts for the waiting check messages of its address only,
   * and a message event only for a test message tagged with a run.
   */
  public function testRecordsOnlyCheckEvents(): void {

    $run_id = $this->start([
      LettermintCheckScenarioBase::HARD_BOUNCE => CheckExpectation::events([
        LettermintWebhook::SuppressionAdded,
      ]),
    ]);
    $message = $this->runMessages($run_id)[0];

    $this->deliverSuppression(LettermintCheckScenarioBase::SOFT_BOUNCE);
    $this->assertSame([], $this->recorded($run_id, (int) $message->id()));

    $this->deliverSuppression(LettermintCheckScenarioBase::HARD_BOUNCE);
    $recorded = $this->recorded($run_id, (int) $message->id());
    $webhooks = array_column($recorded, 'webhook');
    $this->assertSame([LettermintWebhook::SuppressionAdded], $webhooks);
    $this->assertStatus(CheckStatus::Passed, $run_id);

    // Neither a run's message that isn't a test (any more), nor a test message
    // without a run tag is recorded.
    $message->set('test', FALSE)->save();
    $this->deliver(LettermintWebhook::MessageDelivered, $message);
    $untagged = $this->createMessage();
    $this->deliver(LettermintWebhook::MessageDelivered, $untagged);
    $run = $this->checkRuns()->load($run_id);
    $this->assertSame([(int) $message->id()], array_keys($run['messages']));
    $this->assertCount(1, $this->recorded($run_id, (int) $message->id()));
  }

  /**
   * Tests that opens and clicks are recorded on the run of their message.
   */
  public function testRecordsOpensAndClicks(): void {

    $run_id = $this->start([
      LettermintCheckScenarioBase::OK => CheckExpectation::events([
        LettermintWebhook::MessageOpened,
        LettermintWebhook::MessageClicked,
      ]),
    ]);
    $message = $this->runMessages($run_id)[0];

    $this->deliver(LettermintWebhook::MessageOpened, $message);
    $this->assertStatus(CheckStatus::Waiting, $run_id);
    $this->deliver(LettermintWebhook::MessageClicked, $message);

    $recorded = $this->recorded($run_id, (int) $message->id());
    $webhooks = array_column($recorded, 'webhook');
    $opened = LettermintWebhook::MessageOpened;
    $clicked = LettermintWebhook::MessageClicked;
    $this->assertSame([$opened, $clicked], $webhooks);
    $this->assertStatus(CheckStatus::Passed, $run_id);
  }

  /**
   * Tests which suppressions count, however late they are processed.
   *
   * A suppression follows its bounce within the hour, so it counts when it
   * occurred in the hour after the message was created, and it may carry the
   * address as "value".
   */
  public function testRecordsLateSuppressions(): void {

    $expectation = CheckExpectation::events([
      LettermintWebhook::SuppressionAdded,
    ]);
    $now = \Drupal::time()->getCurrentTime();

    // The run started long ago and the message was created 20 minutes
    // before the suppression occurred.
    $run_id = $this->start([
      LettermintCheckScenarioBase::HARD_BOUNCE => $expectation,
    ]);
    $message = $this->runMessages($run_id)[0];
    $message->set('created', $now - 3600)->save();
    $store = \Drupal::keyValueExpirable(CheckRuns::COLLECTION);
    $run = $store->get($run_id);
    $run['started_at'] = $now - 3600;
    $store->setWithExpire($run_id, $run, CheckRuns::EXPIRE);
    $this->deliverSuppression(LettermintCheckScenarioBase::HARD_BOUNCE, [], $now - 2400);
    $this->assertCount(1, $this->recorded($run_id, (int) $message->id()));

    // A suppression that occurred before the message doesn't belong to it.
    $before_id = $this->start([
      LettermintCheckScenarioBase::HARD_BOUNCE => $expectation,
    ]);
    $before = $this->runMessages($before_id)[0];
    $this->deliverSuppression(LettermintCheckScenarioBase::HARD_BOUNCE, [], $now - 600);
    $this->assertSame([], $this->recorded($before_id, (int) $before->id()));

    // The address may come as "value", in any case.
    $value_run_id = $this->start([
      LettermintCheckScenarioBase::HARD_BOUNCE => $expectation,
    ]);
    $value_message = $this->runMessages($value_run_id)[0];
    $data = [
      'email' => NULL,
      'value' => mb_strtoupper(LettermintCheckScenarioBase::HARD_BOUNCE),
    ];
    $this->deliverSuppression('', $data);
    $recorded = $this->recorded($value_run_id, (int) $value_message->id());
    $this->assertCount(1, $recorded);
  }

  /**
   * Tests that an event is recorded once per message.
   */
  public function testRecordsEventOnce(): void {

    $delivered = LettermintWebhook::MessageDelivered;
    $run_id = $this->start([
      LettermintCheckScenarioBase::OK => CheckExpectation::events([$delivered]),
    ]);
    $message_id = (int) $this->runMessages($run_id)[0]->id();
    $time = \Drupal::time()->getCurrentTime();

    $this->checkRuns()->record($message_id, 'evt-same', $delivered, $time);
    $this->checkRuns()->record($message_id, 'evt-same', $delivered, $time);
    $this->assertCount(1, $this->recorded($run_id, $message_id));

    $this->checkRuns()->record($message_id, 'evt-other', $delivered, $time);
    $this->assertCount(2, $this->recorded($run_id, $message_id));
  }

  /**
   * Tests that a run without all events fails after the timeout.
   */
  public function testTimeoutFails(): void {

    $run_id = $this->start([
      LettermintCheckScenarioBase::SOFT_BOUNCE => CheckExpectation::events([
        LettermintWebhook::MessageSoftBounced,
      ]),
    ]);
    $this->assertStatus(CheckStatus::Waiting, $run_id);

    $store = \Drupal::keyValueExpirable(CheckRuns::COLLECTION);
    $run = $store->get($run_id);
    $run['started_at'] = \Drupal::time()->getCurrentTime() - CheckRuns::TIMEOUT;
    $store->setWithExpire($run_id, $run, CheckRuns::EXPIRE);
    $this->assertStatus(CheckStatus::Failed, $run_id);
  }

  /**
   * Tests that a later hard bounce keeps a delivery check from passing.
   */
  public function testLaterBounceBeatsDelivery(): void {

    $run_id = $this->start([
      LettermintCheckScenarioBase::OK => CheckExpectation::events(
        [LettermintWebhook::MessageDelivered],
        ['delivery_status' => 'delivered'],
      ),
    ]);
    $message = $this->runMessages($run_id)[0];
    $this->deliver(LettermintWebhook::MessageDelivered, $message);
    $this->assertStatus(CheckStatus::Passed, $run_id);

    $this->deliver(LettermintWebhook::MessageHardBounced, $message);
    $this->assertStatus(CheckStatus::Waiting, $run_id);
  }

  /**
   * Tests that a run is refused before anything is created.
   *
   * Refused are a recipient outside the test addresses and staff inboxes, and
   * a scenario with missing requirements.
   */
  public function testRefused(): void {

    $outsider = 'Check.Outsider+' . $this->randomMachineName() . '@Example.org';
    $scenario = $this->scenario([
      'recipients' => [LettermintCheckScenarioBase::OK, $outsider],
    ]);
    try {
      $this->checkRuns()->start($scenario, []);
      $this->fail('A recipient outside the test addresses was accepted.');
    }
    catch (CheckRefusedException) {
    }

    $scenario = $this->scenario([
      'recipients' => [LettermintCheckScenarioBase::OK],
      'requirements' => [new TranslatableMarkup('No webhook ID is configured.')],
    ]);
    try {
      $this->checkRuns()->start($scenario, []);
      $this->fail('A scenario with missing requirements was started.');
    }
    catch (CheckRefusedException) {
    }

    $count = \Drupal::entityTypeManager()
      ->getStorage('lettermint_message')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('idempotency_key', $this->keyPrefix, 'STARTS_WITH')
      ->count()
      ->execute();
    $this->assertSame(0, (int) $count);
    $runs = \Drupal::keyValueExpirable(CheckRuns::COLLECTION)->getAll();
    $scenarios = array_column($runs, 'scenario');
    $this->assertNotContains($this->scenarioId, $scenarios);
  }

  /**
   * Starts a run of the test scenario and marks its messages for cleanup.
   *
   * @param array<string, \Drupal\lettermint_checks\CheckExpectation> $expectations
   *   The expectation per recipient, which are also the recipients.
   *
   * @return string
   *   The run ID.
   */
  protected function start(array $expectations): string {

    $scenario = $this->scenario([
      'recipients' => array_keys($expectations),
      'expectations' => $expectations,
    ]);
    $run_id = $this->checkRuns()->start($scenario, []);
    $this->runIds[] = $run_id;

    foreach ($this->runMessages($run_id) as $message) {
      $this->markEntityForCleanup($message);
    }
    return $run_id;
  }

  /**
   * Creates a test message to the ok address without a run tag.
   */
  protected function createMessage(): LettermintMessageInterface {
    $message = LettermintMessage::create([
      'message_type' => 'broadcast',
      'route' => $this->routeId,
      'email' => LettermintCheckScenarioBase::OK,
      'idempotency_key' => $this->keyPrefix . $this->randomMachineName(),
      'test' => TRUE,
    ]);
    $message->save();
    $this->markEntityForCleanup($message);
    return $message;
  }

  /**
   * Gets the events recorded on a run for one of its messages.
   *
   * @return list<array{event_id: string, webhook: \Drupal\lettermint\Event\LettermintWebhook, time: int}>
   *   The recorded webhooks.
   */
  protected function recorded(string $run_id, int $message_id): array {
    $run = $this->checkRuns()->load($run_id);
    return $run['messages'][$message_id]['received'];
  }

  /**
   * Creates the test scenario.
   *
   * @param array<string, mixed> $configuration
   *   The configuration besides the route and the key prefix.
   */
  protected function scenario(array $configuration): TestCheckScenario {
    $configuration += [
      'route' => $this->routeId,
      'key_prefix' => $this->keyPrefix . count($this->runIds) . '-',
    ];
    $definition = [
      'id' => $this->scenarioId,
      'label' => 'Test check',
      'manual' => FALSE,
    ];
    return TestCheckScenario::create(
      $this->container,
      $configuration,
      $this->scenarioId,
      $definition,
    );
  }

}
