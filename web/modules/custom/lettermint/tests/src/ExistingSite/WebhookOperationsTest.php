<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use Drupal\Component\Serialization\Json;
use Drupal\lettermint\Entity\LettermintEvent;
use Drupal\lettermint\Service\LettermintClientFactory;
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
      'enabled' => $webhook_config->isEnabled(),
      'include_machine_events' => FALSE,
      'delivery_mode_filter' => 'live',
    ], Json::decode((string) $request->getBody()));
  }

  /**
   * Tests that a failed retry gives its error and the others still run.
   */
  public function testRetry(): void {

    $operations = $this->operations([
      $this->json(['message' => 'Retry queued.', 'delivery_id' => 'delivery-1']),
      new Response(404, [], Json::encode(['message' => 'Delivery not found.'])),
    ]);

    $this->assertSame([
      'delivery-1' => 'retried',
      'delivery-2' => 'Delivery not found.',
    ], $operations->retry(['delivery-1', 'delivery-2']));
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

    return new WebhookOperations(
      $factory,
      \Drupal::service('config.factory'),
      \Drupal::service('entity_type.manager'),
      \Drupal::service('lettermint.webhook_config'),
    );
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
