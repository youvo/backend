<?php

namespace Drupal\Tests\lettermint\Unit;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\TrackingPolicy;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the Lettermint tracking policy.
 */
#[CoversClass(TrackingPolicy::class)]
#[Group('lettermint')]
class TrackingPolicyTest extends UnitTestCase {

  /**
   * Tests that the stored flag decides, and the alter hook can override it.
   */
  public function testStillTracked(): void {

    // The route is never consulted, so a route that stopped tracking
    // doesn't drop engagement on messages already sent.
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->expects($this->never())->method('getStorage');

    $tracked = $this->createMock(LettermintMessageInterface::class);
    $tracked->method('isTracked')->willReturn(TRUE);
    $untracked = $this->createMock(LettermintMessageInterface::class);
    $untracked->method('isTracked')->willReturn(FALSE);

    $module_handler = $this->createMock(ModuleHandlerInterface::class);
    $module_handler->expects($this->exactly(2))
      ->method('alter')
      ->with('lettermint_message_tracking');
    $policy = new TrackingPolicy($module_handler, $entity_type_manager);
    $this->assertTrue($policy->stillTracked($tracked));
    $this->assertFalse($policy->stillTracked($untracked));

    $module_handler = $this->createMock(ModuleHandlerInterface::class);
    $module_handler->method('alter')
      ->willReturnCallback(function (string $type, &$data): void {
        $data = FALSE;
      });
    $policy = new TrackingPolicy($module_handler, $entity_type_manager);
    $this->assertFalse($policy->stillTracked($tracked));
  }

}
