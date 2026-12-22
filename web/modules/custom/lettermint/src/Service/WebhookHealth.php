<?php

namespace Drupal\lettermint\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Utility\Error;
use Drupal\lettermint\Event\WebhookHealthEvent;
use Lettermint\Exceptions\LettermintException;
use Lettermint\Lettermint;
use Lettermint\Types\WebhookData;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Checks whether the Lettermint webhook reaches this site.
 *
 * Each problem is a sentence that starts with a fixed prefix and stays the
 * same while the situation is unchanged, so a repeated problem dispatches no
 * new event. Other modules add their problems with
 * hook_lettermint_health_problems_alter().
 */
class WebhookHealth {

  /**
   * The state key of the latest check.
   */
  const string STATE = 'lettermint.health';

  /**
   * The seconds after which a sent message or a stored event is overdue.
   */
  const int DELAY = 3600;

  /**
   * The seconds of sends that expect a webhook call.
   */
  const int RECENT_SENDS = 86400;

  /**
   * The delivery statuses that count as failed.
   */
  const array FAILED_STATUSES = [
    'failed',
    'client_error',
    'server_error',
    'timeout',
    'connection_error',
  ];

  public function __construct(
    protected LettermintClientFactory $clientFactory,
    protected Connection $database,
    protected EventDispatcherInterface $eventDispatcher,
    protected LoggerInterface $logger,
    protected ModuleHandlerInterface $moduleHandler,
    protected StateInterface $state,
    protected WebhookConfig $webhookConfig,
  ) {}

  /**
   * Checks the webhook, its deliveries and the stored events.
   *
   * The check runs only with a team token and a webhook ID. An error of the
   * Lettermint API becomes a problem with a fixed text and is logged; the
   * local checks and those of other modules still run.
   *
   * @param int $now
   *   The current time.
   * @param int $since
   *   The start of the failed deliveries, usually the time of the last check.
   *
   * @return array{problems: string[], failed_deliveries: list<array{id: string, event_type: string, status: string, created_at: string}>, deliveries_since: int}|null
   *   The problems, the failed deliveries and the start of the failed
   *   deliveries for the next check: $now, or $since again when the API
   *   failed. NULL without a team token or a webhook ID.
   */
  public function check(int $now, int $since): ?array {

    $client = $this->clientFactory->get();
    $webhook_id = $this->clientFactory->getWebhookId();
    if ($client === NULL || !$this->clientFactory->hasTeamToken() || $webhook_id === NULL) {
      return NULL;
    }

    $problems = [];
    $failed_deliveries = [];
    $deliveries_since = $since;
    try {
      $webhook = $client->webhooks->retrieve($webhook_id);
      $problems = $this->webhookProblems($webhook, $now);
      $failed_deliveries = $this->failedDeliveries($client, $webhook_id, $since);
      if (!empty($failed_deliveries)) {
        $problems[] = 'Failed deliveries: Lettermint could not deliver events to this site since the last check.';
      }
      $deliveries_since = $now;
    }
    catch (LettermintException $e) {
      // The message changes from run to run, so it is logged, not compared.
      Error::logException($this->logger, $e);
      $problems[] = 'Lettermint API error: the webhook and its deliveries could not be checked.';
    }

    if ($this->webhookConfig->processes() && $this->hasStuckEvents($now)) {
      $problems[] = 'Stuck events: stored webhook events wait for processing for more than an hour.';
    }
    $this->moduleHandler->alter('lettermint_health_problems', $problems, $now);

    return [
      'problems' => $problems,
      'failed_deliveries' => $failed_deliveries,
      'deliveries_since' => $deliveries_since,
    ];
  }

  /**
   * Stores the result of a check and reports its problems.
   *
   * Logs an error while there are problems, and dispatches a
   * WebhookHealthEvent only when the problems differ from the last check.
   *
   * @param array{problems: string[], failed_deliveries: list<array{id: string, event_type: string, status: string, created_at: string}>, deliveries_since: int} $result
   *   The result of check().
   * @param int $now
   *   The time of the check.
   */
  public function report(array $result, int $now): void {

    $previous = $this->state->get(static::STATE);
    $this->state->set(static::STATE, [
      'checked_at' => $now,
      'deliveries_since' => $result['deliveries_since'],
      'problems' => $result['problems'],
      'failed_deliveries' => $result['failed_deliveries'],
    ]);

    if (!empty($result['problems'])) {
      $this->logger
        ->error('The Lettermint webhook health check found problems: @problems', [
          '@problems' => implode(' ', $result['problems']),
        ]);
    }

    if ($result['problems'] !== ($previous['problems'] ?? [])) {
      $this->eventDispatcher->dispatch(new WebhookHealthEvent(
        $result['problems'],
        $result['failed_deliveries'],
      ));
    }
  }

  /**
   * Checks the webhook and reports the result.
   *
   * Failed deliveries count since the latest check whose API calls
   * succeeded, or since the last DELAY seconds before the first one.
   *
   * @return array{problems: string[], failed_deliveries: array<int, array<string, string>>, deliveries_since: int}|null
   *   The result, or NULL without a team token or a webhook ID.
   */
  public function run(int $now): ?array {

    $since = $this->lastResult()['deliveries_since'] ?? $now - static::DELAY;
    $result = $this->check($now, $since);
    if ($result !== NULL) {
      $this->report($result, $now);
    }

    return $result;
  }

  /**
   * Gets the result of the latest check.
   *
   * @return array{checked_at: int, deliveries_since: int, problems: string[], failed_deliveries: array<int, array<string, string>>}|null
   *   The result, or NULL before the first check.
   */
  public function lastResult(): ?array {
    return $this->state->get(static::STATE);
  }

  /* Lettermint API checks. */

  /**
   * Lists the problems of the webhook's settings and of its last call.
   *
   * @return string[]
   *   The problems.
   */
  protected function webhookProblems(WebhookData $webhook, int $now): array {
    $problems = [
      $webhook->enabled ? NULL : 'Webhook disabled: Lettermint sends no events to this site.',
      $this->eventsProblem($webhook->events),
      $this->urlProblem($webhook->url),
      $this->scopeProblem($webhook->scope, $webhook->project_ids),
      $this->deliveryModeProblem($webhook->delivery_mode_filter),
      $this->callProblem($webhook->last_called_at, $now),
    ];
    return array_values(array_filter($problems));
  }

  /**
   * Describes how the events of the webhook differ from the configured ones.
   *
   * @param string[] $events
   *   The events the webhook sends.
   *
   * @return string|null
   *   The problem, or NULL when the events match.
   */
  protected function eventsProblem(array $events): ?string {

    $configured = $this->webhookConfig->getEvents();
    $missing = array_diff($configured, $events);
    $extra = array_diff($events, $configured);
    if (empty($missing) && empty($extra)) {
      return NULL;
    }

    $differences = [];
    if (!empty($missing)) {
      $differences[] = 'missing ' . implode(', ', $missing);
    }
    if (!empty($extra)) {
      $differences[] = 'extra ' . implode(', ', $extra);
    }

    return 'Webhook events differ: ' . implode('; ', $differences) . '.';
  }

  /**
   * Describes a webhook that posts to another URL than this site's.
   *
   * The scheme is not compared: Lettermint posts only to HTTPS, while cron
   * from drush or a site behind a proxy may build http URLs. Cron from drush
   * without --uri builds URLs on the host "default"; then only the paths are
   * compared.
   *
   * @return string|null
   *   The problem, or NULL when the URLs match.
   */
  protected function urlProblem(string $remote_url): ?string {

    $url = $this->webhookConfig->getUrl();
    if (parse_url($url, PHP_URL_HOST) === 'default') {
      $url = parse_url($url, PHP_URL_PATH);
      $remote_url = parse_url($remote_url, PHP_URL_PATH);
    }
    $without_scheme = static fn (?string $url): string => preg_replace('#^https?://#', '', (string) $url);
    if ($without_scheme($remote_url) === $without_scheme($url)) {
      return NULL;
    }

    return 'Webhook URL differs: Lettermint posts to ' . $remote_url . ', not to ' . $url . '.';
  }

  /**
   * Describes a webhook that doesn't apply to exactly the site's project.
   *
   * A wider scope sends the events of other projects too, a narrower one
   * misses events. Without a project ID in settings.php, nothing is compared.
   *
   * @param string $scope
   *   The scope of the webhook.
   * @param string[] $project_ids
   *   The projects of the webhook.
   *
   * @return string|null
   *   The problem, or NULL when the scope matches.
   */
  protected function scopeProblem(string $scope, array $project_ids): ?string {

    $project_id = $this->clientFactory->getProjectId();
    if ($project_id === NULL || ($scope === 'project' && $project_ids === [$project_id])) {
      return NULL;
    }

    $projects = $project_ids ? implode(', ', $project_ids) : 'none';
    return 'Webhook scope differs: ' . $scope . ' with the projects ' . $projects
      . ', not the project ' . $project_id . ' only.';
  }

  /**
   * Describes a webhook that filters another delivery mode than configured.
   *
   * @return string|null
   *   The problem, or NULL when the delivery modes match.
   */
  protected function deliveryModeProblem(string $delivery_mode): ?string {

    $configured = $this->webhookConfig->getDeliveryMode();
    if ($delivery_mode === $configured) {
      return NULL;
    }

    return 'Webhook delivery mode differs: ' . $delivery_mode . ', not ' . $configured . '.';
  }

  /**
   * Describes a missing webhook call after recent sends.
   *
   * Messages accepted between a day and an hour ago should have caused a call
   * after the oldest of them.
   *
   * @return string|null
   *   The problem, or NULL when the webhook was called.
   */
  protected function callProblem(?string $last_called_at, int $now): ?string {

    $query = $this->database->select('lettermint_message', 'm');
    $query->addExpression('MIN([m].[accepted_at])');
    $window = [$now - static::RECENT_SENDS, $now - static::DELAY];
    $oldest_accepted = $query->condition('m.accepted_at', $window, 'BETWEEN')
      ->execute()
      ->fetchField();
    if ($oldest_accepted === NULL) {
      return NULL;
    }

    if ($last_called_at !== NULL && strtotime($last_called_at) >= (int) $oldest_accepted) {
      return NULL;
    }

    return 'No webhook call since: ' . ($last_called_at ?? 'the webhook was created')
      . ', although messages were sent after that.';
  }

  /**
   * Lists the failed deliveries of the webhook.
   *
   * @return list<array{id: string, event_type: string, status: string, created_at: string}>
   *   The failed deliveries.
   */
  protected function failedDeliveries(Lettermint $client, string $webhook_id, int $since): array {

    $failed_deliveries = [];
    $from_date = gmdate('Y-m-d\TH:i:s\Z', $since);
    foreach (static::FAILED_STATUSES as $status) {
      $filter = ['status' => $status, 'from_date' => $from_date];
      $deliveries = $client->webhooks
        ->deliveries
        ->iterate($webhook_id, ['filter' => $filter]);
      foreach ($deliveries as $delivery) {
        $failed_deliveries[] = [
          'id' => $delivery->id,
          'event_type' => $delivery->event_type,
          'status' => $delivery->status,
          'created_at' => $delivery->created_at,
        ];
      }
    }

    return $failed_deliveries;
  }

  /* Local checks. */

  /**
   * Checks whether stored events wait for processing for too long.
   */
  protected function hasStuckEvents(int $now): bool {
    $stuck = $this->database
      ->select('lettermint_event', 'e')
      ->fields('e', ['id'])
      ->condition('e.processed', 0)
      ->condition('e.created', $now - static::DELAY, '<')
      ->range(0, 1)
      ->execute()
      ->fetchField();
    return $stuck !== FALSE;
  }

}
