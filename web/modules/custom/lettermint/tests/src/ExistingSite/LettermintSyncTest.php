<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use Drupal\Component\Serialization\Json;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint\Entity\LettermintRouteInterface;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint\Service\LettermintSync;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Lettermint\Lettermint;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the sync of the routes and the webhook to Lettermint.
 */
#[Group('lettermint')]
class LettermintSyncTest extends ExistingSiteBase {

  /**
   * The Lettermint project ID of the tests.
   */
  const string PROJECT_ID = 'project-test';

  /**
   * The Lettermint webhook ID of the tests.
   */
  const string WEBHOOK_ID = 'webhook-test';

  /**
   * The requests the client sent.
   *
   * @var array<int, array{request: \Psr\Http\Message\RequestInterface}>
   */
  protected array $history = [];

  /**
   * The map of route IDs before the test.
   *
   * @var array<string, string>|null
   */
  protected ?array $routeIdsBefore = NULL;

  /**
   * Saves the map of route IDs, which the sync replaces.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->routeIdsBefore = \Drupal::state()->get(LettermintSync::ROUTE_IDS_STATE);
  }

  /**
   * Restores the map of route IDs.
   */
  protected function tearDown(): void {
    $state = \Drupal::state();
    if ($this->routeIdsBefore === NULL) {
      $state->delete(LettermintSync::ROUTE_IDS_STATE);
    }
    else {
      $state->set(LettermintSync::ROUTE_IDS_STATE, $this->routeIdsBefore);
    }
    parent::tearDown();
  }

  /**
   * Tests the changes the plan lists for the test's routes and the webhook.
   */
  public function testPlan(): void {

    $this->createRoute('test-sync-new', 'New', LettermintRouteInterface::ROUTE_TYPE_BROADCAST);
    $this->createRoute('test-sync-same', 'Same');
    $this->createRoute('test-sync-renamed', 'Renamed');
    $this->createRoute('test-sync-drift', 'Drift');

    $webhook_config = \Drupal::service('lettermint.webhook_config');
    // A webhook disabled at Lettermint is enabled again: the site's own
    // switch pauses receiving.
    $webhook = $this->webhook([
      'events' => array_slice($webhook_config->getEvents(), 1),
      'enabled' => FALSE,
      'delivery_mode_filter' => $webhook_config->getDeliveryMode() === 'live' ? 'both' : 'live',
    ]);

    // The responses follow the order of the requests: the route list, the
    // matched routes with the same route type in the order of the remote list,
    // then the webhook.
    $sync = $this->sync([
      $this->json([
        'data' => [
          $this->remoteRoute('route-same', 'test-sync-same', 'Same'),
          $this->remoteRoute('route-renamed', 'test-sync-renamed', 'Old name'),
          $this->remoteRoute('route-drift', 'test-sync-drift', 'Drift', 'broadcast'),
          $this->remoteRoute('route-remote-only', 'test-sync-remote-only', 'Remote only'),
        ],
        'next_cursor' => NULL,
        'per_page' => 25,
      ]),
      $this->json($this->remoteRoute('route-same', 'test-sync-same', 'Same')),
      $this->json($this->remoteRoute('route-renamed', 'test-sync-renamed', 'Old name')),
      $this->json($webhook),
    ]);

    $actions = [];
    $webhook_payload = NULL;
    foreach ($sync->plan() as $change) {
      $actions[$change['target']][] = $change['action'];
      if ($change['action'] === 'update_webhook') {
        $webhook_payload = $change['payload'] ?? NULL;
      }
    }

    $this->assertSame(['create_route'], $actions['test-sync-new']);
    $this->assertArrayNotHasKey('test-sync-same', $actions);
    $this->assertArrayNotHasKey('route-same', $actions);
    $this->assertSame(['update_route'], $actions['route-renamed']);
    $this->assertSame(['route_drift'], $actions['test-sync-drift']);
    $this->assertArrayNotHasKey('route-drift', $actions);
    $this->assertSame(['unmanaged_route'], $actions['test-sync-remote-only']);
    $this->assertSame(['update_webhook'], $actions[static::WEBHOOK_ID]);

    // The plan replaces the map of route IDs with the listed routes.
    $this->assertSame([
      'test-sync-same' => 'route-same',
      'test-sync-renamed' => 'route-renamed',
      'test-sync-drift' => 'route-drift',
      'test-sync-remote-only' => 'route-remote-only',
    ], \Drupal::state()->get(LettermintSync::ROUTE_IDS_STATE));
    $this->assertSame('route-drift', $sync->getRouteId('test-sync-drift'));
    $this->assertNull($sync->getRouteId('test-sync-new'));
    $this->assertSame([
      'events' => $webhook_config->getEvents(),
      'enabled' => TRUE,
      'include_machine_events' => FALSE,
      'delivery_mode_filter' => $webhook_config->getDeliveryMode(),
    ], $webhook_payload);
  }

  /**
   * Tests that a different default route at Lettermint is reported.
   *
   * The site's default route is used, or a test route when it has none.
   */
  public function testDefaultRoute(): void {

    $default = LettermintRoute::loadDefault();
    if ($default === NULL) {
      $default = LettermintRoute::create([
        'id' => 'test-sync-default',
        'label' => 'Default',
        'route_type' => LettermintRouteInterface::ROUTE_TYPE_TRANSACTIONAL,
        'default' => TRUE,
      ]);
      $default->save();
      $this->markEntityForCleanup($default);
    }
    $slug = (string) $default->id();
    $name = (string) $default->label();
    $type = $default->getRouteType();

    foreach ([FALSE, TRUE] as $is_default) {
      $sync = $this->sync([
        $this->json([
          'data' => [
            $this->remoteRoute('route-default', $slug, $name, $type, $is_default),
            $this->remoteRoute('route-other', 'test-sync-other', 'Other', 'transactional', !$is_default),
          ],
          'next_cursor' => NULL,
          'per_page' => 25,
        ]),
        $this->json($this->remoteRoute('route-default', $slug, $name, $type, $is_default)),
        $this->json($this->webhook()),
      ]);
      $default_changes = [];
      foreach ($sync->plan() as $change) {
        if ($change['action'] === 'default_route') {
          $default_changes[] = $change;
        }
      }

      if ($is_default) {
        $this->assertSame([], $default_changes);
        continue;
      }
      $this->assertCount(1, $default_changes);
      $this->assertSame($slug, $default_changes[0]['target']);
      $this->assertStringContainsString('"test-sync-other"', $default_changes[0]['details']);
    }
  }

  /**
   * Tests that the webhook events are compared as a set.
   */
  public function testWebhookEventsInOtherOrder(): void {

    $webhook_config = \Drupal::service('lettermint.webhook_config');
    $events = array_reverse($webhook_config->getEvents());
    $this->assertGreaterThan(1, count($events));
    $webhook = $this->webhook(['events' => $events]);
    $sync = $this->sync([
      $this->json(['data' => [], 'next_cursor' => NULL, 'per_page' => 25]),
      $this->json($webhook),
    ]);

    $actions = [];
    foreach ($sync->plan() as $change) {
      $actions[] = $change['action'];
    }
    $this->assertNotContains('update_webhook', $actions);
  }

  /**
   * Tests that apply() sends only the changes it may apply.
   */
  public function testApplySkipsReports(): void {

    $state = \Drupal::state();
    $state->set(LettermintSync::ROUTE_IDS_STATE, ['test-sync-old' => 'route-old']);
    $created = $this->remoteRoute('route-new', 'test-sync-new', 'New');
    $route = $this->remoteRoute('route-renamed', 'test-sync-renamed', 'Renamed');
    $sync = $this->sync([
      $this->json(['data' => $created, 'message' => 'Created.']),
      $this->json(['data' => $route, 'message' => 'Updated.']),
      $this->json(['data' => $this->webhook(), 'message' => 'Updated.']),
    ]);
    $settings = ['track_opens' => FALSE, 'track_clicks' => FALSE];
    $sync->apply([
      [
        'action' => 'create_route',
        'target' => 'test-sync-new',
        'details' => '',
        'payload' => [
          'name' => 'New',
          'slug' => 'test-sync-new',
          'route_type' => 'transactional',
          'settings' => $settings,
        ],
      ],
      [
        'action' => 'update_route',
        'target' => 'route-renamed',
        'details' => '',
        'payload' => ['name' => 'Renamed', 'settings' => $settings],
      ],
      [
        'action' => 'route_drift',
        'target' => 'test-sync-drift',
        'details' => '',
      ],
      [
        'action' => 'unmanaged_route',
        'target' => 'test-sync-remote-only',
        'details' => '',
      ],
      [
        'action' => 'update_webhook',
        'target' => static::WEBHOOK_ID,
        'details' => '',
        'payload' => [
          'events' => ['message.delivered'],
          'enabled' => TRUE,
          'include_machine_events' => FALSE,
          'delivery_mode_filter' => 'live',
        ],
      ],
    ]);

    $requests = [];
    foreach ($this->history as $transaction) {
      $request = $transaction['request'];
      $requests[] = $request->getMethod() . ' ' . $request->getUri()->getPath();
    }
    $this->assertSame([
      'POST /v1/projects/' . static::PROJECT_ID . '/routes',
      'PUT /v1/routes/route-renamed',
      'PUT /v1/webhooks/' . static::WEBHOOK_ID,
    ], $requests);

    // The created route joins the map of route IDs.
    $this->assertSame([
      'test-sync-old' => 'route-old',
      'test-sync-new' => 'route-new',
    ], $state->get(LettermintSync::ROUTE_IDS_STATE));
  }

  /**
   * Tests that the plan names a missing setting and no token.
   */
  public function testMissingSettings(): void {

    $client = new Lettermint(teamToken: 'lm_team_test');
    $factory = $this->createMock(LettermintClientFactory::class);
    $factory->method('getSync')->willReturn($client);
    $factory->method('getProjectId')->willReturn(NULL);
    $factory->method('getWebhookId')->willReturn(static::WEBHOOK_ID);
    $sync = new LettermintSync(
      $factory,
      \Drupal::state(),
      \Drupal::service('lettermint.webhook_config'),
    );

    try {
      $sync->plan();
      $this->fail('The plan did not throw.');
    }
    catch (\RuntimeException $e) {
      $this->assertStringContainsString('project_id', $e->getMessage());
      $this->assertStringNotContainsString('lm_team_test', $e->getMessage());
    }
  }

  /**
   * Builds the sync on a client that answers with the given responses.
   *
   * @param \GuzzleHttp\Psr7\Response[] $responses
   *   The responses of the Lettermint API.
   */
  protected function sync(array $responses): LettermintSync {

    $handler_stack = HandlerStack::create(new MockHandler($responses));
    $handler_stack->push(Middleware::history($this->history));
    $client = new Lettermint(
      teamToken: 'lm_team_test',
      httpClient: new Client(['handler' => $handler_stack]),
    );

    $factory = $this->createMock(LettermintClientFactory::class);
    $factory->method('getSync')->willReturn($client);
    $factory->method('getProjectId')->willReturn(static::PROJECT_ID);
    $factory->method('getWebhookId')->willReturn(static::WEBHOOK_ID);

    return new LettermintSync(
      $factory,
      \Drupal::state(),
      \Drupal::service('lettermint.webhook_config'),
    );
  }

  /**
   * Creates a config route and registers it for cleanup.
   */
  protected function createRoute(string $id, string $label, string $route_type = LettermintRouteInterface::ROUTE_TYPE_TRANSACTIONAL): void {
    $route = LettermintRoute::create([
      'id' => $id,
      'label' => $label,
      'route_type' => $route_type,
    ]);
    $route->save();
    $this->markEntityForCleanup($route);
  }

  /**
   * Builds a route as the Lettermint API returns it.
   *
   * @return array<string, mixed>
   *   The route.
   */
  protected function remoteRoute(string $id, string $slug, string $name, string $route_type = 'transactional', bool $is_default = FALSE): array {
    return [
      'id' => $id,
      'project_id' => static::PROJECT_ID,
      'slug' => $slug,
      'name' => $name,
      'route_type' => $route_type,
      'is_default' => $is_default,
      'settings' => ['track_opens' => FALSE, 'track_clicks' => FALSE],
      'webhooks_count' => 0,
      'suppressed_recipients_count' => 0,
      'created_at' => '2026-11-08T10:00:00Z',
      'updated_at' => '2026-11-08T10:00:00Z',
    ];
  }

  /**
   * Builds the webhook as the Lettermint API returns it.
   *
   * @param array<string, mixed> $values
   *   The values that differ from a webhook in sync.
   *
   * @return array<string, mixed>
   *   The webhook.
   */
  protected function webhook(array $values = []): array {
    return $values + [
      'id' => static::WEBHOOK_ID,
      'scope' => 'project',
      'project_ids' => [static::PROJECT_ID],
      'route_ids' => [],
      'name' => 'Test',
      'url' => 'https://example.org/lettermint/webhook',
      'has_basic_auth' => FALSE,
      'events' => [],
      'enabled' => TRUE,
      'include_machine_events' => FALSE,
      'delivery_mode_filter' => \Drupal::service('lettermint.webhook_config')->getDeliveryMode(),
      'last_called_at' => NULL,
      'created_at' => '2026-11-08T10:00:00Z',
      'updated_at' => '2026-11-08T10:00:00Z',
    ];
  }

  /**
   * Builds a JSON response.
   *
   * @param array<string, mixed> $data
   *   The decoded body.
   */
  protected function json(array $data): Response {
    return new Response(200, [], Json::encode($data));
  }

}
