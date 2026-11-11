<?php

namespace Drupal\Tests\lettermint\Unit;

use Drupal\lettermint\Event\LettermintWebhook;
use Drupal\lettermint\Event\LettermintWebhookEventBase;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the Lettermint webhook enum.
 */
#[CoversClass(LettermintWebhook::class)]
#[Group('lettermint')]
class LettermintWebhookTest extends UnitTestCase {

  /**
   * Tests that every webhook has an event class.
   */
  public function testEventClasses(): void {
    foreach (LettermintWebhook::cases() as $webhook) {
      $this->assertTrue(is_subclass_of($webhook->eventClass(), LettermintWebhookEventBase::class), $webhook->name);
    }
  }

}
