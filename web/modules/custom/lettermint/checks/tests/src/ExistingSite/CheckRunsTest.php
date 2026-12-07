<?php

namespace Drupal\Tests\lettermint_checks\ExistingSite;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\Entity\LettermintEventInterface;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint\Entity\LettermintSuppressionInterface;
use Drupal\lettermint\Event\LettermintWebhook;
use Drupal\lettermint_checks\CheckExpectation;
use Drupal\lettermint_checks\CheckStatus;
use Drupal\lettermint_checks\Plugin\LettermintCheckScenario\LettermintCheckScenarioBase;
use Drupal\lettermint_checks\Service\CheckRuns;
use Drupal\Tests\lettermint\Traits\LettermintWebhookTrait;
use Drupal\Tests\lettermint_checks\Traits\TestCheckScenario;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests starting check runs and evaluating them against webhooks.
 */
#[Group('lettermint_checks')]
class CheckRunsTest extends ExistingSiteBase {

  use LettermintWebhookTrait;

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
   * The IDs of the runs the test started.
   *
   * @var string[]
   */
  protected array $runIds = [];

  /**
   * The IDs of the event rows the test posted.
   *
   * @var int[]
   */
  protected array $eventRowIds = [];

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

    $store = \Drupal::keyValueExpirable(CheckRuns::COLLECTION);
    $store->deleteMultiple($this->runIds);

    $queue = \Drupal::queue('lettermint_event');
    $claimed = [];
    while ($item = $queue->claimItem()) {
      $claimed[] = $item;
    }
    foreach ($claimed as $item) {
      if (in_array($item->data['event'] ?? NULL, $this->eventRowIds, TRUE)) {
        $queue->deleteItem($item);
      }
      else {
        $queue->releaseItem($item);
      }
    }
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
    catch (\InvalidArgumentException) {
    }

    $scenario = $this->scenario([
      'recipients' => [LettermintCheckScenarioBase::OK],
      'requirements' => [new TranslatableMarkup('No webhook ID is configured.')],
    ]);
    try {
      $this->checkRuns()->start($scenario, []);
      $this->fail('A scenario with missing requirements was started.');
    }
    catch (\LogicException) {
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
   * @return list<array{webhook: \Drupal\lettermint\Event\LettermintWebhook, time: int}>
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

  /**
   * Loads the messages of a run.
   *
   * @return \Drupal\lettermint\Entity\LettermintMessageInterface[]
   *   The messages, in the order of their IDs.
   */
  protected function runMessages(string $run_id): array {
    $run = $this->checkRuns()->load($run_id);
    $storage = \Drupal::entityTypeManager()->getStorage('lettermint_message');
    $messages = [];
    foreach ($storage->loadMultiple(array_keys($run['messages'])) as $message) {
      $this->assertInstanceOf(LettermintMessageInterface::class, $message);
      $messages[] = $message;
    }
    return $messages;
  }

  /**
   * Posts a signed webhook event of a message and processes it.
   *
   * @param \Drupal\lettermint\Event\LettermintWebhook $webhook
   *   The webhook of the event.
   * @param \Drupal\lettermint\Entity\LettermintMessageInterface $message
   *   The message.
   * @param array<string, mixed> $data
   *   The event data besides the metadata and the recipient.
   */
  protected function deliver(LettermintWebhook $webhook, LettermintMessageInterface $message, array $data = []): void {
    $data += [
      'message_id' => 'lm-' . $this->randomMachineName(),
      'recipient' => $message->getEmail(),
      'metadata' => ['message' => $message->uuid()],
    ];
    $this->postAndProcess($webhook->value, $data);
  }

  /**
   * Posts a signed suppression.added event of an address and processes it.
   *
   * Marks the mirror row the event creates for cleanup.
   */
  protected function deliverSuppression(string $email): void {

    $suppression_id = 'sup-test-' . $this->randomMachineName();
    $this->postAndProcess('suppression.added', [
      'id' => $suppression_id,
      'email' => $email,
      'scope' => 'team',
      'applies_to' => 'all',
      'reason' => 'hard_bounce',
    ]);

    $suppressions = \Drupal::entityTypeManager()
      ->getStorage('lettermint_suppression')
      ->loadByProperties(['suppression_id' => $suppression_id]);
    $suppression = reset($suppressions);
    $interface = LettermintSuppressionInterface::class;
    $this->assertInstanceOf($interface, $suppression);
    $this->markEntityForCleanup($suppression);
  }

  /**
   * Posts a signed webhook event and processes its stored row.
   *
   * @param string $type
   *   The event type.
   * @param array<string, mixed> $data
   *   The event data.
   */
  protected function postAndProcess(string $type, array $data): void {

    $envelope = $this->envelope($type, $data);
    $this->assertSame(200, $this->postWebhook($envelope)->getStatusCode());

    $events = \Drupal::entityTypeManager()
      ->getStorage('lettermint_event')
      ->loadByProperties(['event_id' => $envelope['id']]);
    $event = reset($events);
    $this->assertInstanceOf(LettermintEventInterface::class, $event);
    $this->markEntityForCleanup($event);
    $this->eventRowIds[] = (int) $event->id();
    \Drupal::service('lettermint.event_processor')->process($event);
  }

  /**
   * Asserts the status of a run.
   */
  protected function assertStatus(CheckStatus $status, string $run_id): void {
    $this->assertSame($status, $this->checkRuns()->evaluate($run_id)->status);
  }

  /**
   * Gets the check runs service.
   */
  protected function checkRuns(): CheckRuns {
    return \Drupal::service('lettermint_checks.check_runs');
  }

}
