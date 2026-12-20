<?php

namespace Drupal\lettermint\Service;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\lettermint\Entity\LettermintEventInterface;
use Lettermint\Exceptions\LettermintException;
use Lettermint\Lettermint;

/**
 * Runs manual operations on the Lettermint webhook, e.g. from drush.
 */
class WebhookOperations {

  /**
   * The result of a delivery that was retried.
   */
  const string RETRIED = 'retried';

  /**
   * The address an exported event gets instead of the real one.
   */
  const string EXPORT_RECIPIENT = 'ok@lettermint.dev';

  /**
   * The pattern of an email address in an exported payload.
   */
  const string ADDRESS_PATTERN = "/[A-Za-z0-9._%+'-]+@[A-Za-z0-9.-]+\\.[A-Za-z]{2,}/";

  public function __construct(
    protected LettermintClientFactory $clientFactory,
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected WebhookConfig $webhookConfig,
  ) {}

  /**
   * Creates the webhook that posts the events of the project to this site.
   *
   * @return array{id: string, secret: string}
   *   The ID and the signing secret of the webhook. Lettermint returns the
   *   secret only once.
   *
   * @throws \RuntimeException
   *   When the sync token or the project ID is not set, or the API fails.
   */
  public function create(string $url): array {

    $client = $this->syncClient();
    $project_id = $this->clientFactory->getProjectId()
      ?? throw $this->missingSetting('project_id');

    $body = [
      'name' => $this->configFactory->get('system.site')->get('name'),
      'url' => $url,
      'scope' => 'project',
      'project_ids' => [$project_id],
      'events' => $this->webhookConfig->getEvents(),
      'enabled' => $this->webhookConfig->isEnabled(),
      'include_machine_events' => FALSE,
      'delivery_mode_filter' => 'live',
    ];
    $webhook = $client->webhooks->create($body)->data;

    return ['id' => $webhook->id, 'secret' => $webhook->secret];
  }

  /**
   * Retries webhook deliveries.
   *
   * @param string[] $delivery_ids
   *   The IDs of the deliveries.
   *
   * @return array<string, string>
   *   RETRIED or the error message, keyed by delivery ID.
   *
   * @throws \RuntimeException
   *   When the sync token or the webhook ID is not set.
   */
  public function retry(array $delivery_ids): array {

    $client = $this->syncClient();
    $webhook_id = $this->webhookId();

    $results = [];
    foreach ($delivery_ids as $delivery_id) {
      try {
        $client->webhooks->deliveries->retry($webhook_id, $delivery_id);
        $results[$delivery_id] = static::RETRIED;
      }
      catch (LettermintException $e) {
        $results[$delivery_id] = $e->getMessage();
      }
    }

    return $results;
  }

  /**
   * Sends a test event to the webhook.
   *
   * @return string
   *   The confirmation of the API.
   *
   * @throws \RuntimeException
   *   When the sync token or the webhook ID is not set, or the API fails.
   */
  public function test(): string {
    return $this->syncClient()->webhooks->test($this->webhookId())->message;
  }

  /**
   * Pings the Lettermint API with each configured client.
   *
   * @return array<string, array{ok: bool, result: string}>
   *   Whether the ping succeeded, and the answer of the API or the error class
   *   and message, keyed by client: "runtime" for the client of the sending
   *   and team tokens, "sync" for the client of the sync token. Clients that
   *   are not configured are left out.
   */
  public function ping(): array {

    $clients = [
      'runtime' => $this->clientFactory->get(),
      'sync' => $this->clientFactory->getSync(),
    ];

    $results = [];
    foreach ($clients as $name => $client) {
      if ($client === NULL) {
        continue;
      }
      try {
        $results[$name] = ['ok' => TRUE, 'result' => $client->ping()];
      }
      catch (LettermintException $e) {
        $class = (new \ReflectionClass($e))->getShortName();
        $results[$name] = [
          'ok' => FALSE,
          'result' => $class . ': ' . $e->getMessage(),
        ];
      }
    }

    return $results;
  }

  /**
   * Lists the IDs of the failed deliveries of the webhook.
   *
   * Every failure status counts, including a client error, which Lettermint
   * never retries by itself. A delivery that can't be retried, such as one
   * Lettermint still retries, fails on its own in retry().
   *
   * @param int $since
   *   The time from which deliveries are listed.
   *
   * @return string[]
   *   The delivery IDs.
   *
   * @throws \RuntimeException
   *   When the sync token or the webhook ID is not set, or the API fails.
   */
  public function failedDeliveryIds(int $since): array {

    $client = $this->syncClient();
    $webhook_id = $this->webhookId();

    $delivery_ids = [];
    $from_date = gmdate('Y-m-d\TH:i:s\Z', $since);
    foreach (WebhookHealth::FAILED_STATUSES as $status) {
      $filter = ['status' => $status, 'from_date' => $from_date];
      $deliveries = $client->webhooks
        ->deliveries
        ->iterate($webhook_id, ['filter' => $filter]);
      foreach ($deliveries as $delivery) {
        $delivery_ids[] = $delivery->id;
      }
    }

    return $delivery_ids;
  }

  /**
   * Exports the payload of a stored event, e.g. to replay it in a test.
   *
   * Every email address in the payload, such as the recipient, the value of
   * a suppression, the parties of a created message, a header or a bounce
   * response, is replaced by Lettermint's test address; the user agent and
   * the IP address are removed.
   *
   * @return string
   *   The payload as JSON.
   *
   * @throws \RuntimeException
   *   When the event does not exist or its payload was removed.
   */
  public function exportEvent(int $id): string {

    $stored_event = $this->entityTypeManager
      ->getStorage('lettermint_event')
      ->load($id);
    if (!$stored_event instanceof LettermintEventInterface) {
      throw new \RuntimeException("Event $id does not exist.");
    }

    $payload = $stored_event->getPayload();
    if (empty($payload)) {
      throw new \RuntimeException("The payload of event $id was removed by the 30-day cleanup.");
    }
    unset($payload['data']['user_agent'], $payload['data']['ip']);

    // Replace before encoding: JSON escapes characters such as ' or / that
    // valid addresses may contain.
    array_walk_recursive($payload, static function (mixed &$value): void {
      if (is_string($value)) {
        $value = preg_replace(static::ADDRESS_PATTERN, static::EXPORT_RECIPIENT, $value);
      }
    });

    return Json::encode($payload);
  }

  /**
   * Gets the sync client.
   *
   * @throws \RuntimeException
   *   When the sync token is not set.
   */
  protected function syncClient(): Lettermint {
    return $this->clientFactory->getSync()
      ?? throw $this->missingSetting('sync_token');
  }

  /**
   * Builds the exception for a missing setting, naming only its key.
   */
  protected function missingSetting(string $key): \RuntimeException {
    return new \RuntimeException("The setting \$settings['lettermint']['$key'] is missing.");
  }

  /**
   * Gets the webhook ID.
   *
   * @throws \RuntimeException
   *   When the webhook ID is not set.
   */
  protected function webhookId(): string {
    return $this->clientFactory->getWebhookId()
      ?? throw $this->missingSetting('webhook_id');
  }

}
