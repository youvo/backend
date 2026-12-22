<?php

namespace Drupal\Tests\lettermint\Unit;

use Drupal\lettermint\Event\WebhookEventBase;
use Drupal\lettermint\Event\WebhookEventType;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the Lettermint webhook enum.
 */
#[CoversClass(WebhookEventType::class)]
#[Group('lettermint')]
class WebhookEventTypeTest extends UnitTestCase {

  /**
   * Tests that every webhook has an event class.
   */
  public function testEventClasses(): void {
    foreach (WebhookEventType::cases() as $event_type) {
      $this->assertTrue(is_subclass_of($event_type->eventClass(), WebhookEventBase::class), $event_type->name);
    }
  }

}
