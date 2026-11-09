<?php

namespace Drupal\Tests\lettermint\Unit;

use Drupal\lettermint\Entity\LettermintEventInterface;
use Drupal\lettermint\Event\LettermintWebhook;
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
   * Tests that every webhook creates its event.
   */
  public function testEvents(): void {
    $stored_event = $this->createMock(LettermintEventInterface::class);
    foreach (LettermintWebhook::cases() as $webhook) {
      $event = $webhook->event($stored_event, NULL, NULL);
      $this->assertSame($webhook->name . 'Event', (new \ReflectionClass($event))->getShortName());
    }
  }

}
