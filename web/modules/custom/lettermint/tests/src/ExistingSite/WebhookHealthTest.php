<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use Drupal\Component\Serialization\Json;
use Drupal\lettermint\Entity\LettermintEvent;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Event\WebhookHealthEvent;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint\Service\WebhookHealth;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Lettermint\Lettermint;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the health check of the Lettermint webhook.
 */
#[Group('lettermint')]
class WebhookHealthTest extends ExistingSiteBase {

  /**
   * The state of the latest check before the test.
   *
   * @var array<string, mixed>|null
   */
  protected ?array $originalHealth;

  /**
   * The problems of the events the listener received.
   *
   * @var array<int, string[]>
   */
  protected array $dispatchedProblems = [];

  /**
   * Saves the state of the latest check.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->originalHealth = \Drupal::state()->get(WebhookHealth::STATE);
  }

  /**
   * Restores the state of the latest check.
   */
  protected function tearDown(): void {
    if ($this->originalHealth === NULL) {
      \Drupal::state()->delete(WebhookHealth::STATE);
    }
    else {
      \Drupal::state()->set(WebhookHealth::STATE, $this->originalHealth);
    }
    parent::tearDown();
  }

  /**
   * Tests that a healthy webhook gives none of the webhook problems.
   */
  public function testHealthyWebhook(): void {

    $now = time();
    $health = $this->health([
      $this->webhook(['last_called_at' => gmdate('Y-m-d\TH:i:s\Z', $now)]),
      ...$this->noDeliveries(),
    ]);
    $result = $health->check($now, $now - 3600);

    $this->assertNotNull($result);
    $this->assertSame([], $this->problems($result, 'Webhook disabled'));
    $this->assertSame([], $this->problems($result, 'Webhook events differ:'));
    $this->assertSame([], $this->problems($result, 'No webhook call since:'));
    $this->assertSame([], $this->problems($result, 'Failed deliveries:'));
    $this->assertSame([], $this->problems($result, 'Lettermint API error:'));
    $this->assertSame([], $result['failed_deliveries']);
  }

  /**
   * Tests that a run checks and stores the result like the cron job.
   */
  public function testRun(): void {

    $now = time();
    $health = $this->health([
      $this->webhook(['last_called_at' => gmdate('Y-m-d\TH:i:s\Z', $now)]),
      ...$this->noDeliveries(),
    ]);
    $result = $health->run($now);

    $this->assertNotNull($result);
    $this->assertSame($now, $health->lastResult()['checked_at']);
    $this->assertSame($now, $health->lastResult()['deliveries_since']);
    $this->assertSame($result['problems'], $health->lastResult()['problems']);
  }

  /**
   * Tests that a run whose API calls fail keeps the window of deliveries.
   *
   * The failed deliveries of the window are listed by the next run whose API
   * calls succeed, and a repeated failure dispatches no new event.
   */
  public function testFailedRunKeepsDeliveryWindow(): void {

    $now = time();
    \Drupal::state()->set(WebhookHealth::STATE, [
      'checked_at' => $now - 3600,
      'deliveries_since' => $now - 3600,
      'problems' => [],
      'failed_deliveries' => [],
    ]);
    $event_dispatcher = new EventDispatcher();
    $event_dispatcher->addListener(WebhookHealthEvent::class, function (WebhookHealthEvent $event): void {
      $this->dispatchedProblems[] = $event->getProblems();
    });

    // The error message differs from run to run, the problem doesn't.
    foreach ([$now, $now + 3600] as $run_at) {
      $body = Json::encode(['message' => 'Unauthenticated at ' . $run_at . '.']);
      $unauthenticated = new Response(401, [], $body);
      $health = $this->health([$unauthenticated], event_dispatcher: $event_dispatcher);
      $health->run($run_at);
      $last_result = \Drupal::state()->get(WebhookHealth::STATE);
      $this->assertSame($run_at, $last_result['checked_at']);
      $this->assertSame($now - 3600, $last_result['deliveries_since']);
    }
    $this->assertCount(1, $this->dispatchedProblems);
  }

  /**
   * Tests the problems of a disabled, outdated and failing webhook.
   */
  public function testProblems(): void {

    $now = time();
    $message = LettermintMessage::create([
      'message_type' => 'transactional',
      'email' => 'health@example.com',
      'accepted_at' => $now - 7200,
    ]);
    $message->save();
    $this->markEntityForCleanup($message);

    $events = array_values(array_diff($this->configuredEvents(), ['message.opened']));
    $failed_delivery = [
      'id' => 'del-test-1',
      'webhook_id' => 'wh-test',
      'event_type' => 'message.delivered',
      'status' => 'client_error',
      'sandbox' => FALSE,
      'attempt_number' => 1,
      'http_status_code' => 401,
      'created_at' => gmdate('Y-m-d\TH:i:s\Z', $now - 600),
    ];
    // The pages of the statuses failed and client_error, then the others.
    $health = $this->health([
      $this->webhook([
        'enabled' => FALSE,
        'events' => $events,
        'last_called_at' => NULL,
      ]),
      $this->deliveries([]),
      $this->deliveries([$failed_delivery]),
      ...array_slice($this->noDeliveries(), 2),
    ]);
    $result = $health->check($now, $now - 3600);

    $this->assertNotNull($result);
    $this->assertCount(1, $this->problems($result, 'Webhook disabled'));
    $events_problems = $this->problems($result, 'Webhook events differ:');
    $this->assertCount(1, $events_problems);
    $this->assertStringContainsString('message.opened', $events_problems[0]);
    $this->assertCount(1, $this->problems($result, 'No webhook call since:'));
    $this->assertCount(1, $this->problems($result, 'Failed deliveries:'));
    $this->assertSame([
      [
        'id' => 'del-test-1',
        'event_type' => 'message.delivered',
        'status' => 'client_error',
        'created_at' => $failed_delivery['created_at'],
      ],
    ], $result['failed_deliveries']);
  }

  /**
   * Tests that an event unprocessed for two hours is reported as stuck.
   */
  public function testStuckEvents(): void {

    $now = time();
    $event = LettermintEvent::create([
      'event_id' => 'evt-test-' . $this->randomMachineName(16),
      'type' => 'message.delivered',
      'processed' => FALSE,
      'created' => $now - 7200,
    ]);
    $event->save();
    $this->markEntityForCleanup($event);

    $health = $this->health([
      $this->webhook(['last_called_at' => gmdate('Y-m-d\TH:i:s\Z', $now)]),
      ...$this->noDeliveries(),
    ]);
    $result = $health->check($now, $now - 3600);

    $this->assertNotNull($result);
    $this->assertCount(1, $this->problems($result, 'Stuck events:'));
  }

  /**
   * Tests that a broadcast without progress for two hours is stalled.
   *
   * The check runs at a time long before the site's own messages, so only
   * the test's messages fall into its windows.
   */
  public function testStalledBroadcast(): void {

    $now = 1000000000;
    $this->broadcastMessage(['created' => $now - 3600]);
    $this->broadcastMessage([
      'message_type' => 'transactional',
      'created' => $now - 3 * 3600,
    ]);
    $this->broadcastMessage(['test' => TRUE, 'created' => $now - 3 * 3600]);
    $this->assertSame([], $this->stalledProblems($now));

    $this->broadcastMessage(['created' => $now - 3 * 3600]);
    $this->assertCount(1, $this->stalledProblems($now));
    $this->assertSame([], $this->stalledProblems($now, FALSE));

    // A test send's acceptance is no progress.
    $test_send = $this->broadcastMessage(['test' => TRUE, 'created' => $now - 3 * 3600]);
    $test_send->markAccepted('lm-' . $this->randomMachineName(), $now - 3600);
    $test_send->save();
    $this->assertCount(1, $this->stalledProblems($now));

    $accepted = $this->broadcastMessage(['created' => $now - 3 * 3600]);
    $accepted->markAccepted('lm-' . $this->randomMachineName(), $now - 5400);
    $accepted->save();
    $this->assertSame([], $this->stalledProblems($now));
  }

  /**
   * Tests that a broadcast outcome counts while it became unknown recently.
   */
  public function testUnknownBroadcastOutcome(): void {

    $now = 1000000000;
    $old_unknown = $this->broadcastMessage(['created' => $now - 8 * 86400]);
    $old_unknown->markOutcomeUnknown($now - 8 * 86400)->save();
    $this->assertSame([], $this->stalledProblems($now));

    $recent_unknown = $this->broadcastMessage(['created' => $now - 86400]);
    $recent_unknown->markOutcomeUnknown($now - 86400)->save();
    $this->assertCount(1, $this->stalledProblems($now));
  }

  /**
   * Tests that an API error becomes a fixed problem instead of an exception.
   */
  public function testApiError(): void {

    $now = time();
    $health = $this->health([
      new Response(401, [], Json::encode(['message' => 'Unauthenticated.'])),
    ]);
    $result = $health->check($now, $now - 3600);

    $this->assertNotNull($result);
    $this->assertSame(
      ['Lettermint API error: the webhook and its deliveries could not be checked.'],
      $this->problems($result, 'Lettermint API error:'),
    );
    $this->assertSame($now - 3600, $result['deliveries_since']);
  }

  /**
   * Tests that the check does nothing without a team token.
   *
   * A client built from only a sending token can't use the team API.
   */
  public function testNoTeamToken(): void {
    $factory = $this->createMock(LettermintClientFactory::class);
    $factory->method('get')->willReturn(new Lettermint(sendingToken: 'lm_test'));
    $factory->method('hasTeamToken')->willReturn(FALSE);
    $factory->method('getWebhookId')->willReturn('wh-test');
    $this->assertNull($this->build($factory)->check(time(), time() - 3600));
  }

  /**
   * Tests that only changed problems dispatch an event.
   */
  public function testEventDispatchedOnChange(): void {

    $now = time();
    \Drupal::state()->set(WebhookHealth::STATE, [
      'checked_at' => $now - 7200,
      'deliveries_since' => $now - 7200,
      'problems' => [],
      'failed_deliveries' => [],
    ]);

    $event_dispatcher = new EventDispatcher();
    $event_dispatcher->addListener(WebhookHealthEvent::class, function (WebhookHealthEvent $event): void {
      $this->dispatchedProblems[] = $event->getProblems();
    });
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->exactly(2))->method('error');

    $health = $this->build(
      $this->createMock(LettermintClientFactory::class),
      $event_dispatcher,
      $logger,
    );
    $disabled = [
      'problems' => ['Webhook disabled: test.'],
      'failed_deliveries' => [],
      'deliveries_since' => $now,
    ];
    $health->report($disabled, $now - 3600);
    $health->report($disabled, $now);
    $this->assertCount(1, $this->dispatchedProblems);

    $resolved = [
      'problems' => [],
      'failed_deliveries' => [],
      'deliveries_since' => $now,
    ];
    $health->report($resolved, $now);
    $this->assertSame([['Webhook disabled: test.'], []], $this->dispatchedProblems);
    $this->assertSame([
      'checked_at' => $now,
      'deliveries_since' => $now,
      'problems' => [],
      'failed_deliveries' => [],
    ], \Drupal::state()->get(WebhookHealth::STATE));
  }

  /**
   * Builds the check on a client that answers with the given responses.
   *
   * @param \GuzzleHttp\Psr7\Response[] $responses
   *   The responses of the Lettermint API, in the order of the requests.
   * @param bool $sending_token
   *   Whether the site also has a sending token.
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface|null $event_dispatcher
   *   The event dispatcher, if the test listens to the events.
   */
  protected function health(array $responses, bool $sending_token = FALSE, ?EventDispatcherInterface $event_dispatcher = NULL): WebhookHealth {
    $client = new Lettermint(
      teamToken: 'lm_team_test',
      httpClient: new Client(['handler' => HandlerStack::create(new MockHandler($responses))]),
    );
    $factory = $this->createMock(LettermintClientFactory::class);
    $factory->method('get')->willReturn($client);
    $factory->method('hasTeamToken')->willReturn(TRUE);
    $factory->method('hasSendingToken')->willReturn($sending_token);
    $factory->method('getWebhookId')->willReturn('wh-test');
    return $this->build($factory, $event_dispatcher);
  }

  /**
   * Builds the check with a client factory and the container services.
   *
   * The event dispatcher and the logger are the test's own, so no subscriber
   * of the site reacts and no error reaches the site's log.
   */
  protected function build(LettermintClientFactory $factory, ?EventDispatcherInterface $event_dispatcher = NULL, ?LoggerInterface $logger = NULL): WebhookHealth {
    return new WebhookHealth(
      $factory,
      \Drupal::database(),
      $event_dispatcher ?? new EventDispatcher(),
      $logger ?? new NullLogger(),
      \Drupal::state(),
      \Drupal::service('lettermint.webhook_config'),
    );
  }

  /**
   * Creates a queued broadcast message for the test.
   *
   * @param array<string, mixed> $values
   *   The values that differ from a queued non-test broadcast message.
   */
  protected function broadcastMessage(array $values): LettermintMessage {
    $message = LettermintMessage::create($values + [
      'message_type' => 'broadcast',
      'email' => 'Health.Test+' . $this->randomMachineName() . '@Example.org',
      'test' => FALSE,
    ]);
    $message->save();
    $this->markEntityForCleanup($message);
    return $message;
  }

  /**
   * Checks a healthy webhook and gets the broadcast problems.
   *
   * @param int $now
   *   The time of the check.
   * @param bool $sending_token
   *   Whether the site has a sending token.
   *
   * @return string[]
   *   The broadcast problems.
   */
  protected function stalledProblems(int $now, bool $sending_token = TRUE): array {
    $health = $this->health([
      $this->webhook(['last_called_at' => gmdate('Y-m-d\TH:i:s\Z', $now)]),
      ...$this->noDeliveries(),
    ], $sending_token);
    $result = $health->check($now, $now - 3600);
    $this->assertNotNull($result);
    return $this->problems($result, 'Broadcast stalled:');
  }

  /**
   * Builds the response of the webhook as the Lettermint API returns it.
   *
   * @param array<string, mixed> $overrides
   *   The fields that differ from an enabled webhook with the configured
   *   events.
   */
  protected function webhook(array $overrides): Response {
    $webhook = $overrides + [
      'id' => 'wh-test',
      'scope' => 'project',
      'project_ids' => [],
      'route_ids' => [],
      'name' => 'Test',
      'url' => 'https://example.com/lettermint/webhook',
      'has_basic_auth' => FALSE,
      'events' => $this->configuredEvents(),
      'enabled' => TRUE,
      'include_machine_events' => FALSE,
      'delivery_mode_filter' => 'live',
      'last_called_at' => NULL,
      'created_at' => '2026-11-01T10:00:00Z',
      'updated_at' => '2026-11-01T10:00:00Z',
    ];
    return new Response(200, [], Json::encode($webhook));
  }

  /**
   * Builds one page of webhook deliveries.
   *
   * @param array<int, array<string, mixed>> $deliveries
   *   The deliveries.
   */
  protected function deliveries(array $deliveries): Response {
    return new Response(200, [], Json::encode([
      'data' => $deliveries,
      'next_cursor' => NULL,
    ]));
  }

  /**
   * Builds an empty delivery page for each failed status.
   *
   * @return \GuzzleHttp\Psr7\Response[]
   *   The responses.
   */
  protected function noDeliveries(): array {
    return array_map(fn (): Response => $this->deliveries([]), WebhookHealth::FAILED_STATUSES);
  }

  /**
   * Gets the configured webhook events.
   *
   * @return string[]
   *   The event types.
   */
  protected function configuredEvents(): array {
    return \Drupal::service('lettermint.webhook_config')->getEvents();
  }

  /**
   * Filters the problems of a result by their prefix.
   *
   * @param array{problems: string[]} $result
   *   The result of the check.
   * @param string $prefix
   *   The fixed prefix of the problem.
   *
   * @return string[]
   *   The matching problems.
   */
  protected function problems(array $result, string $prefix): array {
    $problems = [];
    foreach ($result['problems'] as $problem) {
      if (str_starts_with($problem, $prefix)) {
        $problems[] = $problem;
      }
    }
    return $problems;
  }

}
