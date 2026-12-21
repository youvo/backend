<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\UrlHelper;
use Drupal\lettermint\Entity\LettermintEvent;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint\Service\WebhookHealth;
use Drupal\lettermint\Service\WebhookOperations;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Lettermint\Lettermint;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the manual operations on the Lettermint webhook.
 */
#[Group('lettermint')]
class WebhookOperationsTest extends ExistingSiteBase {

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
   * Tests that the webhook is created with the settings of the site.
   */
  public function testCreate(): void {

    $webhook_config = \Drupal::service('lettermint.webhook_config');
    $url = 'https://example.org/lettermint/webhook';
    $operations = $this->operations([
      $this->json([
        'data' => [
          'id' => 'webhook-new',
          'secret' => 'whsec_test',
        ],
        'message' => 'Created.',
      ]),
    ]);

    $result = $operations->create($url);

    $this->assertSame(['id' => 'webhook-new', 'secret' => 'whsec_test'], $result);
    $request = $this->history[0]['request'];
    $this->assertSame('POST', $request->getMethod());
    $this->assertSame('/v1/webhooks', $request->getUri()->getPath());
    $this->assertSame([
      'name' => \Drupal::config('system.site')->get('name'),
      'url' => $url,
      'scope' => 'project',
      'project_ids' => [static::PROJECT_ID],
      'events' => $webhook_config->getEvents(),
      'enabled' => TRUE,
      'include_machine_events' => FALSE,
      'delivery_mode_filter' => $webhook_config->getDeliveryMode(),
    ], Json::decode((string) $request->getBody()));
  }

  /**
   * Tests that failed retries give their error and the others still run.
   *
   * The retries are paced: the operations wait before each one but the
   * first. A 429 of Lettermint's rate limit waits as long as Retry-After
   * says, at most RATE_LIMIT_MAX_WAIT, and retries once; a second 429 stays
   * the error of its delivery.
   */
  public function testRetry(): void {

    $arguments = $this->arguments([
      $this->json(['message' => 'Retry queued.', 'delivery_id' => 'delivery-1']),
      new Response(404, [], Json::encode(['message' => 'Delivery not found.'])),
      new Response(429, ['Retry-After' => '7'], Json::encode(['message' => 'Too Many Attempts.'])),
      $this->json(['message' => 'Retry queued.', 'delivery_id' => 'delivery-3']),
      new Response(429, [], Json::encode(['message' => 'Too Many Attempts.'])),
      new Response(429, [], Json::encode(['message' => 'Too Many Attempts.'])),
      new Response(429, ['Retry-After' => '86400'], Json::encode(['message' => 'Too Many Attempts.'])),
      $this->json(['message' => 'Retry queued.', 'delivery_id' => 'delivery-5']),
    ]);
    $operations = new class(...$arguments) extends WebhookOperations {

      /**
       * The seconds of each wait.
       *
       * @var int[]
       */
      public array $waits = [];

      /**
       * Records the wait instead of sleeping.
       */
      protected function wait(int $seconds): void {
        $this->waits[] = $seconds;
      }

    };

    $this->assertSame([
      'delivery-1' => 'retried',
      'delivery-2' => 'Delivery not found.',
      'delivery-3' => 'retried',
      'delivery-4' => 'Too Many Attempts.',
      'delivery-5' => 'retried',
    ], $operations->retry(['delivery-1', 'delivery-2', 'delivery-3', 'delivery-4', 'delivery-5']));
    $interval = WebhookOperations::RETRY_INTERVAL;
    $limited = WebhookOperations::RATE_LIMIT_WAIT;
    $max = WebhookOperations::RATE_LIMIT_MAX_WAIT;
    $this->assertSame([$interval, $interval, 7, $interval, $limited, $interval, $max], $operations->waits);
  }

  /**
   * Tests that the failed deliveries of every failure status are listed.
   */
  public function testFailedDeliveryIds(): void {

    // One page per failure status; the client error holds a delivery.
    $pages = [];
    foreach (WebhookHealth::FAILED_STATUSES as $status) {
      $deliveries = $status === 'client_error' ? [['id' => 'delivery-401']] : [];
      $pages[] = $this->json(['data' => $deliveries, 'next_cursor' => NULL]);
    }
    $operations = $this->operations($pages);

    $this->assertSame(['delivery-401'], $operations->failedDeliveryIds(time() - 3600));
    $statuses = [];
    foreach ($this->history as $transaction) {
      $query = UrlHelper::parse((string) $transaction['request']->getUri())['query'];
      $statuses[] = $query['filter']['status'];
    }
    $this->assertSame(WebhookHealth::FAILED_STATUSES, $statuses);
  }

  /**
   * Tests that only the configured clients are pinged.
   */
  public function testPing(): void {

    $operations = $this->operations([new Response(200, [], 'pong')], FALSE);
    $this->assertSame([
      'runtime' => ['ok' => TRUE, 'result' => 'pong'],
    ], $operations->ping());
  }

  /**
   * Tests that the export hides the recipient, and fails without a payload.
   */
  public function testExportEvent(): void {

    $stored_event = LettermintEvent::create([
      'event_id' => 'evt-test-' . $this->randomMachineName(16),
      'type' => 'message.delivered',
      'recipient' => 'jane.o\'brien@example.org',
      'occurred_at' => time(),
      'payload' => Json::encode([
        'event' => 'message.delivered',
        'data' => [
          'message_id' => 'message-test',
          'recipient' => 'jane.o\'brien@example.org',
          'email' => 'john@example.org',
          'from' => ['email' => 'site@example.net', 'name' => 'Site'],
          'cc' => ['Kim <kim@example.org>'],
          'headers' => [
            ['name' => 'Reply-To', 'value' => 'Lee <lee@example.org>'],
            ['name' => 'List-Unsubscribe', 'value' => '<mailto:ann@example.org>'],
          ],
          'user_agent' => 'TestAgent/1.0',
          'ip' => '192.0.2.1',
          'response' => [
            'content' => '550 5.1.1 <Jane.O\'Brien@example.org>: Recipient address rejected',
          ],
        ],
      ]),
      'processed' => TRUE,
    ]);
    $stored_event->save();
    $this->markEntityForCleanup($stored_event);
    $operations = $this->operations([]);

    $json = $operations->exportEvent((int) $stored_event->id());
    $data = Json::decode($json)['data'];
    $this->assertSame('ok@lettermint.dev', $data['recipient']);
    $this->assertSame('ok@lettermint.dev', $data['email']);
    $this->assertArrayNotHasKey('user_agent', $data);
    $this->assertArrayNotHasKey('ip', $data);
    $this->assertSame('550 5.1.1 <ok@lettermint.dev>: Recipient address rejected', $data['response']['content']);
    // JSON escapes the apostrophe, so look for the part around it.
    $this->assertStringNotContainsStringIgnoringCase('brien@example.org', $json);
    $this->assertStringNotContainsString('john@example.org', $json);
    $this->assertStringNotContainsString('site@example.net', $json);
    $this->assertStringNotContainsString('kim@example.org', $json);
    $this->assertSame('Lee <ok@lettermint.dev>', $data['headers'][0]['value']);
    $this->assertSame('<mailto:ok@lettermint.dev>', $data['headers'][1]['value']);
    $this->assertStringNotContainsString('TestAgent', $json);
    $this->assertStringNotContainsString('192.0.2.1', $json);

    $stored_event->set('payload', NULL)->save();
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('The payload of event ' . $stored_event->id() . ' was removed by the 30-day cleanup.');
    $operations->exportEvent((int) $stored_event->id());
  }

  /**
   * Builds the operations on a client that answers with the given responses.
   *
   * @param \GuzzleHttp\Psr7\Response[] $responses
   *   The responses of the Lettermint API.
   * @param bool $with_sync_client
   *   Whether the sync client is configured besides the runtime client.
   */
  protected function operations(array $responses, bool $with_sync_client = TRUE): WebhookOperations {
    return new WebhookOperations(...$this->arguments($responses, $with_sync_client));
  }

  /**
   * Builds the constructor arguments of the operations.
   *
   * @param \GuzzleHttp\Psr7\Response[] $responses
   *   The responses of the Lettermint API.
   * @param bool $with_sync_client
   *   Whether the sync client is configured besides the runtime client.
   *
   * @return array{0: \Drupal\lettermint\Service\LettermintClientFactory, 1: \Drupal\Core\Config\ConfigFactoryInterface, 2: \Drupal\Core\Entity\EntityTypeManagerInterface, 3: \Drupal\lettermint\Service\WebhookConfig}
   *   The arguments.
   */
  protected function arguments(array $responses, bool $with_sync_client = TRUE): array {

    $handler_stack = HandlerStack::create(new MockHandler($responses));
    $handler_stack->push(Middleware::history($this->history));
    $client = new Lettermint(
      teamToken: 'lm_team_test',
      httpClient: new Client(['handler' => $handler_stack]),
    );

    $factory = $this->createMock(LettermintClientFactory::class);
    $factory->method('get')->willReturn($client);
    $factory->method('getSync')->willReturn($with_sync_client ? $client : NULL);
    $factory->method('getProjectId')->willReturn(static::PROJECT_ID);
    $factory->method('getWebhookId')->willReturn(static::WEBHOOK_ID);

    return [
      $factory,
      \Drupal::service('config.factory'),
      \Drupal::service('entity_type.manager'),
      \Drupal::service('lettermint.webhook_config'),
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
