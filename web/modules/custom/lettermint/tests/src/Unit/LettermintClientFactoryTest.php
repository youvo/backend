<?php

namespace Drupal\Tests\lettermint\Unit;

use Drupal\Core\Site\Settings;
use Drupal\lettermint\Services\LettermintClientFactory;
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
    $this->assertSame([], $factory->getCheckRecipients());
  }

  /**
   * Tests that a sending token builds a cached client.
   */
  public function testTokens(): void {
    new Settings([
      'lettermint' => ['sending_token' => static::SENDING_TOKEN],
    ]);
    $factory = new LettermintClientFactory();
    $client = $factory->get();
    $this->assertInstanceOf(Lettermint::class, $client);
    $this->assertSame($client, $factory->get());
    $this->assertNull($factory->getSync());
  }

  /**
   * Tests that empty values behave like unset values.
   */
  public function testEmptyValues(): void {

    $keys = ['sending_token', 'team_token', 'sync_token', 'webhook_secret'];
    foreach ([NULL, '', FALSE] as $empty) {
      new Settings([
        'lettermint' => array_fill_keys($keys, $empty),
      ]);
      $factory = new LettermintClientFactory();
      $this->assertNull($factory->get());
      $this->assertNull($factory->getSync());
      $this->assertNull($factory->getWebhookSecret());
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
