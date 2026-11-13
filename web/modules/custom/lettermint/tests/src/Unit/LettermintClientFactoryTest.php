<?php

namespace Drupal\Tests\lettermint\Unit;

use Drupal\Core\Site\Settings;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\Tests\UnitTestCase;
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
    $factory = new LettermintClientFactory();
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
    $factory = new LettermintClientFactory();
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
      $factory = new LettermintClientFactory();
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
    $factory = new LettermintClientFactory();
    $this->assertInstanceOf(Lettermint::class, $factory->get());
  }

}
