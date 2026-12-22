<?php

namespace Drupal\Tests\lettermint\Unit;

use Drupal\Core\Http\ClientFactory;
use Drupal\Core\Site\Settings;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Lettermint\Lettermint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the Lettermint client factory.
 */
#[CoversClass(LettermintClientFactory::class)]
#[Group('lettermint')]
class LettermintClientFactoryTest extends UnitTestCase {

  /**
   * A valid dummy sending token.
   */
  protected const string SENDING_TOKEN = 'lm_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

  /**
   * Tests a factory without any settings.
   */
  public function testNoTokens(): void {

    new Settings([]);
    $factory = $this->factory();
    $this->assertNull($factory->get());
    $this->assertNull($factory->getSync());
    $this->assertNull($factory->getWebhookSecret());
    $this->assertNull($factory->getWebhookId());
    $this->assertNull($factory->getProjectId());
    $this->assertSame([], $factory->getCheckRecipients());

    // A sync token, a webhook ID and a project ID entered at runtime are used.
    $factory->useSyncToken('lm_team_test');
    $this->assertNotNull($factory->getSync());
    $factory->useWebhookId('webhook-test');
    $this->assertSame('webhook-test', $factory->getWebhookId());
    $factory->useProjectId('project-test');
    $this->assertSame('project-test', $factory->getProjectId());
  }

  /**
   * Tests that a sending token builds a cached client, and the IDs are read.
   */
  public function testTokens(): void {
    new Settings([
      'lettermint' => [
        'sending_token' => static::SENDING_TOKEN,
        'webhook_id' => 'webhook-1',
        'project_id' => 'project-1',
      ],
    ]);
    $factory = $this->factory();
    $client = $factory->get();
    $this->assertInstanceOf(Lettermint::class, $client);
    $this->assertSame($client, $factory->get());
    $this->assertFalse($factory->hasTeamToken());
    $this->assertNull($factory->getSync());
    $this->assertSame('webhook-1', $factory->getWebhookId());
    $this->assertSame('project-1', $factory->getProjectId());
  }

  /**
   * Tests that empty values behave like unset values.
   */
  public function testEmptyValues(): void {

    $keys = [
      'sending_token',
      'team_token',
      'sync_token',
      'webhook_secret',
      'webhook_id',
      'project_id',
    ];
    foreach ([NULL, '', FALSE] as $empty) {
      new Settings([
        'lettermint' => array_fill_keys($keys, $empty),
      ]);
      $factory = $this->factory();
      $this->assertNull($factory->get());
      $this->assertNull($factory->getSync());
      $this->assertNull($factory->getWebhookSecret());
      $this->assertNull($factory->getWebhookId());
      $this->assertNull($factory->getProjectId());
    }

    new Settings([
      'lettermint' => [
        'sending_token' => static::SENDING_TOKEN,
        'team_token' => FALSE,
      ],
    ]);
    $factory = $this->factory();
    $this->assertInstanceOf(Lettermint::class, $factory->get());
  }

  /**
   * Tests whether a sending token is set.
   */
  public function testHasSendingToken(): void {
    new Settings(['lettermint' => ['team_token' => 'lm_team_test']]);
    $this->assertFalse($this->factory()->hasSendingToken());
    new Settings(['lettermint' => ['sending_token' => static::SENDING_TOKEN]]);
    $this->assertTrue($this->factory()->hasSendingToken());
  }

  /**
   * Tests that the clients send through an HTTP client of core's factory.
   *
   * That client carries the site's HTTP client settings, such as a proxy.
   */
  public function testCoreHttpClient(): void {

    new Settings([
      'lettermint' => [
        'sending_token' => static::SENDING_TOKEN,
        'sync_token' => 'lm_team_sync',
      ],
    ]);
    $handler = new MockHandler([
      new Response(200, ['Content-Type' => 'text/plain'], 'pong'),
      new Response(200, ['Content-Type' => 'text/plain'], 'pong'),
    ]);
    $http_client = new Client(['handler' => HandlerStack::create($handler)]);
    $http_client_factory = $this->createMock(ClientFactory::class);
    $http_client_factory->expects($this->once())
      ->method('fromOptions')
      ->willReturn($http_client);
    $factory = new LettermintClientFactory($http_client_factory);

    $this->assertSame('pong', $factory->get()?->emails->ping());
    $this->assertSame('pong', $factory->getSync()?->ping());
    $this->assertCount(0, $handler);
  }

  /**
   * Tests that clients built after useHttpClient() send through its client.
   */
  public function testUseHttpClient(): void {

    new Settings([
      'lettermint' => [
        'sending_token' => static::SENDING_TOKEN,
        'sync_token' => 'lm_team_sync',
      ],
    ]);
    $factory = $this->factory();
    $cached_client = $factory->get();
    $cached_sync_client = $factory->getSync();

    $handler = new MockHandler([
      new Response(200, ['Content-Type' => 'text/plain'], 'pong'),
      new Response(200, ['Content-Type' => 'text/plain'], 'pong'),
    ]);
    $http_client = new Client(['handler' => HandlerStack::create($handler)]);
    $factory->useHttpClient($http_client);

    // The cached clients are built anew, on the given HTTP client.
    $client = $factory->get();
    $this->assertInstanceOf(Lettermint::class, $client);
    $this->assertNotSame($cached_client, $client);
    $this->assertSame('pong', $client->emails->ping());
    $request = $handler->getLastRequest();
    $this->assertSame('/v1/ping', $request?->getUri()->getPath());

    $sync_client = $factory->getSync();
    $this->assertInstanceOf(Lettermint::class, $sync_client);
    $this->assertNotSame($cached_sync_client, $sync_client);
    $this->assertSame('pong', $sync_client->ping());
    $this->assertCount(0, $handler);
  }

  /**
   * Creates a factory whose core HTTP client is never used.
   */
  protected function factory(): LettermintClientFactory {
    $http_client_factory = $this->createMock(ClientFactory::class);
    $http_client_factory->method('fromOptions')
      ->willReturn(new Client(['handler' => new MockHandler()]));
    return new LettermintClientFactory($http_client_factory);
  }

}
