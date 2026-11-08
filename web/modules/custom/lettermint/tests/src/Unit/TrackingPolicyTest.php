<?php

namespace Drupal\Tests\lettermint\Unit;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Services\TrackingPolicy;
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
   * Tests that the stored settings decide and the alter hook overrides them.
   */
  public function testStillTracked(): void {

    // The route is never consulted, so a route that stopped tracking
    // doesn't drop engagement on messages already sent.
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->expects($this->never())->method('getStorage');

    $tracked = $this->createMock(LettermintMessageInterface::class);
    $tracked->method('tracksOpens')->willReturn(TRUE);
    $tracked->method('tracksClicks')->willReturn(TRUE);
    $opens_only = $this->createMock(LettermintMessageInterface::class);
    $opens_only->method('tracksOpens')->willReturn(TRUE);
    $opens_only->method('tracksClicks')->willReturn(FALSE);

    $module_handler = $this->createMock(ModuleHandlerInterface::class);
    $module_handler->expects($this->exactly(2))
      ->method('alter')
      ->with('lettermint_message_tracking', $this->anything(), $this->isInstanceOf(LettermintMessageInterface::class));
    $policy = new TrackingPolicy($module_handler, $entity_type_manager);
    $this->assertSame(['opens' => TRUE, 'clicks' => TRUE], $policy->stillTracked($tracked));
    $this->assertSame(['opens' => TRUE, 'clicks' => FALSE], $policy->stillTracked($opens_only));

    $module_handler = $this->createMock(ModuleHandlerInterface::class);
    $module_handler->method('alter')
      ->willReturnCallback(static function (string $type, &$data): void {
        $data['clicks'] = FALSE;
      });
    $policy = new TrackingPolicy($module_handler, $entity_type_manager);
    $this->assertSame(['opens' => TRUE, 'clicks' => FALSE], $policy->stillTracked($tracked));
  }

}
