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
   * The Lettermint project ID of the tests.
   */
  const string PROJECT_ID = 'project-test';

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
    $this->assertSame([], $this->problems($result, 'Webhook URL differs:'));
    $this->assertSame([], $this->problems($result, 'Webhook scope differs:'));
    $this->assertSame([], $this->problems($result, 'Webhook delivery mode differs:'));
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
      $health = $this->health([$unauthenticated], $event_dispatcher);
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
   * Tests the problems of a webhook with other settings than the site's.
   *
   * The texts name only the settings, so they stay the same from run to run.
   */
  public function testSettingsProblems(): void {

    $now = time();
    $delivery_mode = \Drupal::service('lettermint.webhook_config')->getDeliveryMode();
    $other_mode = $delivery_mode === 'sandbox' ? 'live' : 'sandbox';
    $health = $this->health([
      $this->webhook([
        'url' => 'https://other.example.org/lettermint/webhook',
        'scope' => 'team',
        'project_ids' => [],
        'delivery_mode_filter' => $other_mode,
        'last_called_at' => gmdate('Y-m-d\TH:i:s\Z', $now),
      ]),
      ...$this->noDeliveries(),
    ]);
    $result = $health->check($now, $now - 3600);

    $this->assertNotNull($result);
    $url = \Drupal::service('lettermint.webhook_config')->getUrl();
    $this->assertSame([
      'Webhook URL differs: Lettermint posts to https://other.example.org/lettermint/webhook, not to ' . $url . '.',
    ], $this->problems($result, 'Webhook URL differs:'));
    $this->assertSame([
      'Webhook scope differs: team with the projects none, not the project ' . static::PROJECT_ID . ' only.',
    ], $this->problems($result, 'Webhook scope differs:'));
    $this->assertSame([
      'Webhook delivery mode differs: ' . $other_mode . ', not ' . $delivery_mode . '.',
    ], $this->problems($result, 'Webhook delivery mode differs:'));
  }

  /**
   * Tests that the URL of the webhook is compared without its scheme.
   *
   * Lettermint posts only to HTTPS, while cron may build http URLs.
   */
  public function testUrlSchemeIgnored(): void {

    $now = time();
    $url = \Drupal::service('lettermint.webhook_config')->getUrl();
    $other_scheme = str_starts_with($url, 'https://')
      ? 'http://' . substr($url, 8)
      : preg_replace('#^http://#', 'https://', $url);
    $health = $this->health([
      $this->webhook([
        'url' => $other_scheme,
        'last_called_at' => gmdate('Y-m-d\TH:i:s\Z', $now),
      ]),
      ...$this->noDeliveries(),
    ]);
    $result = $health->check($now, $now - 3600);

    $this->assertNotNull($result);
    $this->assertSame([], $this->problems($result, 'Webhook URL differs:'));
  }

  /**
   * Tests that an event unprocessed for two hours is reported as stuck.
   */
  public function testStuckEvents(): void {

    $now = time();
    $stored_event = LettermintEvent::create([
      'event_id' => 'evt-test-' . $this->randomMachineName(16),
      'type' => 'message.delivered',
      'processed' => FALSE,
      'created' => $now - 7200,
    ]);
    $stored_event->save();
    $this->markEntityForCleanup($stored_event);

    $health = $this->health([
      $this->webhook(['last_called_at' => gmdate('Y-m-d\TH:i:s\Z', $now)]),
      ...$this->noDeliveries(),
    ]);
    $result = $health->check($now, $now - 3600);

    $this->assertNotNull($result);
    $this->assertCount(1, $this->problems($result, 'Stuck events:'));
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
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface|null $event_dispatcher
   *   The event dispatcher, if the test listens to the events.
   */
  protected function health(array $responses, ?EventDispatcherInterface $event_dispatcher = NULL): WebhookHealth {
    $client = new Lettermint(
      teamToken: 'lm_team_test',
      httpClient: new Client(['handler' => HandlerStack::create(new MockHandler($responses))]),
    );
    $factory = $this->createMock(LettermintClientFactory::class);
    $factory->method('get')->willReturn($client);
    $factory->method('hasTeamToken')->willReturn(TRUE);
    $factory->method('getProjectId')->willReturn(static::PROJECT_ID);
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
      \Drupal::moduleHandler(),
      \Drupal::state(),
      \Drupal::service('lettermint.webhook_config'),
    );
  }

  /**
   * Builds the response of the webhook as the Lettermint API returns it.
   *
   * @param array<string, mixed> $overrides
   *   The fields that differ from a webhook with the site's settings.
   */
  protected function webhook(array $overrides): Response {
    $webhook = $overrides + [
      'id' => 'wh-test',
      'scope' => 'project',
      'project_ids' => [static::PROJECT_ID],
      'route_ids' => [],
      'name' => 'Test',
      'url' => \Drupal::service('lettermint.webhook_config')->getUrl(),
      'has_basic_auth' => FALSE,
      'events' => $this->configuredEvents(),
      'enabled' => TRUE,
      'include_machine_events' => FALSE,
      'delivery_mode_filter' => \Drupal::service('lettermint.webhook_config')->getDeliveryMode(),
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
