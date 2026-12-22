<?php

namespace Drupal\lettermint\Service;

use Drupal\Core\State\StateInterface;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint\Entity\LettermintRouteInterface;
use Lettermint\Lettermint;
use Lettermint\Types\RouteListData;
use Lettermint\Types\WebhookData;

/**
 * Syncs the config routes and the webhook settings to Lettermint.
 *
 * The plan lists the changes; apply() writes the ones it may apply. Route
 * type drift, a different default route and remote routes without config
 * are only reported.
 *
 * Both keep a map from route slug to Lettermint route ID in State, since
 * suppressions and webhooks name routes by their ID. State, not config,
 * because a deploy would overwrite config.
 */
class LettermintSync {

  /**
   * The actions apply() writes to Lettermint; it skips all others.
   */
  const array APPLIED_ACTIONS = ['create_route', 'update_route', 'update_webhook'];

  /**
   * The labels of the compared settings, as Lettermint names them.
   */
  const array LABELS = [
    'name' => 'Name',
    'route_type' => 'Route type',
    'track_opens' => 'Track opens',
    'track_clicks' => 'Track clicks',
    'enabled' => 'Enabled',
    'include_machine_events' => 'Include machine events',
    'delivery_mode_filter' => 'Delivery mode',
  ];

  /**
   * The slug of the broadcast route Lettermint creates with each project.
   *
   * It is never reported as unmanaged.
   */
  const string REMOTE_BROADCAST_SLUG = 'broadcast';

  /**
   * The state key of the map from route slug to Lettermint route ID.
   */
  const string ROUTE_IDS_STATE = 'lettermint.route_ids';

  public function __construct(
    protected LettermintClientFactory $clientFactory,
    protected StateInterface $state,
    protected WebhookConfig $webhookConfig,
  ) {}

  /**
   * Applies the route and webhook changes of a plan.
   *
   * A created route is added to the map of route IDs.
   *
   * @param list<array{action: string, target: string, details: string, payload?: array<string, mixed>}> $changes
   *   The changes from plan(). Reported changes are skipped.
   *
   * @throws \RuntimeException
   *   When the sync token, the project ID or the webhook ID is not set.
   */
  public function apply(array $changes): void {

    [$client, $project_id] = $this->requireSettings();

    foreach ($changes as $change) {
      $target = $change['target'];
      $payload = $change['payload'] ?? [];
      if ($change['action'] === 'create_route') {
        $created = $client->routes->create($project_id, $payload)->data;
        $route_ids = $this->state->get(static::ROUTE_IDS_STATE, []);
        $route_ids[$created->slug] = $created->id;
        $this->state->set(static::ROUTE_IDS_STATE, $route_ids);
        continue;
      }
      match ($change['action']) {
        'update_route' => $client->routes->update($target, $payload),
        'update_webhook' => $client->webhooks->update($target, $payload),
        default => NULL,
      };
    }
  }

  /**
   * Lists how Lettermint differs from the config routes and the webhook config.
   *
   * Also records the slug to Lettermint route ID map in State (see
   * getRouteId()), also when the operator then declines to apply the
   * changes.
   *
   * @return list<array{action: string, target: string, details: string, payload?: array<string, mixed>}>
   *   The changes, empty when Lettermint is in sync. The target is the slug,
   *   the Lettermint route ID for update_route and the webhook ID for
   *   update_webhook.
   *
   * @throws \RuntimeException
   *   When the sync token, the project ID or the webhook ID is not set.
   */
  public function plan(): array {

    [$client, $project_id, $webhook_id] = $this->requireSettings();

    $changes = [];
    $route_ids = [];
    $remote_default = NULL;
    $routes = LettermintRoute::loadMultiple();
    foreach ($client->routes->iterate($project_id) as $remote_route) {
      $route_ids[$remote_route->slug] = $remote_route->id;
      if ($remote_route->is_default) {
        $remote_default = $remote_route->slug;
      }
      $route = $routes[$remote_route->slug] ?? NULL;
      unset($routes[$remote_route->slug]);
      if ($route !== NULL) {
        $route_change = $this->routeChange($client, $route, $remote_route);
        if ($route_change !== NULL) {
          $changes[] = $route_change;
        }
      }
      elseif ($remote_route->slug !== static::REMOTE_BROADCAST_SLUG) {
        $changes[] = [
          'action' => 'unmanaged_route',
          'target' => $remote_route->slug,
          'details' => "Exists at Lettermint, but not in the config.\nLeft as it is; add a route config to manage it.",
        ];
      }
    }
    $this->state->set(static::ROUTE_IDS_STATE, $route_ids);

    $default_change = $this->defaultRouteChange($remote_default, $route_ids);
    if ($default_change !== NULL) {
      $changes[] = $default_change;
    }

    foreach ($routes as $route) {
      $tracking = $this->tracking($route->tracksOpens(), $route->tracksClicks());
      $changes[] = [
        'action' => 'create_route',
        'target' => $route->id(),
        'details' => sprintf("Not at Lettermint yet.\nCreates the %s route \"%s\", %s.", $route->getRouteType(), $route->label(), $tracking),
        'payload' => [
          'name' => $route->label(),
          'slug' => $route->id(),
          'route_type' => $route->getRouteType(),
          'settings' => [
            'track_opens' => $route->tracksOpens(),
            'track_clicks' => $route->tracksClicks(),
          ],
        ],
      ];
    }

    $webhook = $client->webhooks->retrieve($webhook_id);
    $webhook_change = $this->webhookChange($webhook);
    if ($webhook_change !== NULL) {
      $changes[] = $webhook_change;
    }

    return $changes;
  }

  /**
   * Gets the Lettermint route ID of a route slug.
   *
   * @return string|null
   *   The ID, or NULL when the last sync did not see the route.
   */
  public function getRouteId(string $slug): ?string {
    return $this->state->get(static::ROUTE_IDS_STATE, [])[$slug] ?? NULL;
  }

  /* Changes. */

  /**
   * Compares a config route with its remote route.
   *
   * A different route type is reported as drift; then the settings are not
   * compared.
   *
   * @return array{action: string, target: string, details: string, payload?: array<string, mixed>}|null
   *   The change, or NULL when the route is in sync.
   */
  protected function routeChange(Lettermint $client, LettermintRouteInterface $route, RouteListData $remote_route): ?array {

    if ($remote_route->route_type !== $route->getRouteType()) {
      $differences = $this->differences(
        ['route_type' => $remote_route->route_type],
        ['route_type' => $route->getRouteType()],
      );
      return [
        'action' => 'route_drift',
        'target' => $route->id(),
        'details' => $differences[0] . "\nLettermint cannot change a route type. Change the config, or create a new route.",
      ];
    }

    // The route list carries no settings.
    $settings = $client->routes->retrieve($remote_route->id)->settings;
    $local = [
      'name' => $route->label(),
      'track_opens' => $route->tracksOpens(),
      'track_clicks' => $route->tracksClicks(),
    ];
    $differences = $this->differences([
      'name' => $remote_route->name,
      'track_opens' => (bool) $settings?->track_opens,
      'track_clicks' => (bool) $settings?->track_clicks,
    ], $local);
    if (empty($differences)) {
      return NULL;
    }

    return [
      'action' => 'update_route',
      'target' => $remote_route->id,
      'details' => implode("\n", $differences),
      'payload' => [
        'name' => $local['name'],
        'settings' => [
          'track_opens' => $local['track_opens'],
          'track_clicks' => $local['track_clicks'],
        ],
      ],
    ];
  }

  /**
   * Compares the local default route with the default route of the project.
   *
   * Mail without a route goes to the project's default route at Lettermint,
   * so both should be the same. Lettermint changes it only in the dashboard
   * or with a token that may change projects, so this is only reported. A
   * default route that is not at Lettermint yet is left to create_route.
   *
   * @param string|null $remote_default
   *   The slug of the project's default route.
   * @param array<string, string> $route_ids
   *   The Lettermint route IDs, keyed by slug.
   *
   * @return array{action: string, target: string, details: string}|null
   *   The note, or NULL when the default routes match or there is none.
   */
  protected function defaultRouteChange(?string $remote_default, array $route_ids): ?array {

    $default = LettermintRoute::loadDefault();
    if ($default === NULL || !isset($route_ids[$default->id()]) || $default->id() === $remote_default) {
      return NULL;
    }

    return [
      'action' => 'default_route',
      'target' => $default->id(),
      'details' => sprintf("The default route at Lettermint is \"%s\".\nMail without a route header goes there. Make this route the default in the Lettermint dashboard.", $remote_default ?? 'none'),
    ];
  }

  /**
   * Compares the webhook with the webhook config.
   *
   * The events are compared as a set. The webhook stays enabled, because the
   * site's own switch pauses receiving, sends no machine events and filters
   * the delivery mode as configured.
   *
   * @return array{action: string, target: string, details: string, payload: array<string, mixed>}|null
   *   The change, or NULL when the webhook is in sync.
   */
  protected function webhookChange(WebhookData $webhook): ?array {

    $events = $this->webhookConfig->getEvents();
    $local = [
      'enabled' => TRUE,
      'include_machine_events' => FALSE,
      'delivery_mode_filter' => $this->webhookConfig->getDeliveryMode(),
    ];
    $differences = $this->differences([
      'enabled' => $webhook->enabled,
      'include_machine_events' => $webhook->include_machine_events,
      'delivery_mode_filter' => $webhook->delivery_mode_filter,
    ], $local);

    $missing = array_diff($events, $webhook->events);
    if (!empty($missing)) {
      $differences[] = 'Events to add: ' . implode(', ', $missing);
    }
    $extra = array_diff($webhook->events, $events);
    if (!empty($extra)) {
      $differences[] = 'Events to remove: ' . implode(', ', $extra);
    }
    if (empty($differences)) {
      return NULL;
    }

    return [
      'action' => 'update_webhook',
      'target' => $webhook->id,
      'details' => implode("\n", $differences),
      'payload' => ['events' => $events, ...$local],
    ];
  }

  /* Comparison. */

  /**
   * Describes the values that differ, as "key: remote -> local".
   *
   * @param array<string, mixed> $remote
   *   The values at Lettermint.
   * @param array<string, mixed> $local
   *   The values of the site, with the same keys.
   *
   * @return string[]
   *   The differences.
   */
  protected function differences(array $remote, array $local): array {

    $format = static fn (mixed $value): string => match (TRUE) {
      is_bool($value) => $value ? 'on' : 'off',
      default => '"' . $value . '"',
    };

    $differences = [];
    foreach ($local as $key => $value) {
      if ($remote[$key] !== $value) {
        $label = static::LABELS[$key] ?? $key;
        $differences[] = $label . ': ' . $format($remote[$key]) . ' → ' . $format($value);
      }
    }

    return $differences;
  }

  /**
   * Describes the tracking of a route, e.g. "tracking opens and clicks".
   */
  protected function tracking(bool $opens, bool $clicks): string {
    return match (TRUE) {
      $opens && $clicks => 'tracking opens and clicks',
      $opens => 'tracking opens',
      $clicks => 'tracking clicks',
      default => 'without tracking',
    };
  }

  /* Settings. */

  /**
   * Gets the sync client, the project ID and the webhook ID.
   *
   * @return array{0: Lettermint, 1: string, 2: string}
   *   The client, the project ID and the webhook ID.
   *
   * @throws \RuntimeException
   *   When one is not set. The message names only the setting key.
   */
  protected function requireSettings(): array {

    $client = $this->clientFactory->getSync();
    if ($client === NULL) {
      throw $this->missingSetting('sync_token');
    }
    $project_id = $this->clientFactory->getProjectId();
    if ($project_id === NULL) {
      throw $this->missingSetting('project_id');
    }
    $webhook_id = $this->clientFactory->getWebhookId();
    if ($webhook_id === NULL) {
      throw $this->missingSetting('webhook_id');
    }

    return [$client, $project_id, $webhook_id];
  }

  /**
   * Builds the exception for a missing setting, naming only its key.
   */
  protected function missingSetting(string $key): \RuntimeException {
    return new \RuntimeException("The setting \$settings['lettermint']['$key'] is missing.");
  }

}
