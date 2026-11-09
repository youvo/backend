<?php

namespace Drupal\Tests\lettermint\Unit;

use Drupal\lettermint\DeliveryStatus;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the precedence of the delivery statuses.
 */
#[CoversClass(DeliveryStatus::class)]
#[Group('lettermint')]
class DeliveryStatusTest extends UnitTestCase {

  /**
   * Tests which status wins.
   */
  #[DataProvider('providerResolve')]
  public function testResolve(?string $current, string $incoming, string $expected): void {
    $this->assertSame($expected, DeliveryStatus::resolve($current, $incoming));
  }

  /**
   * Provides the current, the incoming and the expected status.
   *
   * @return array<array{?string, string, string}>
   *   The test cases.
   */
  public static function providerResolve(): array {
    return [
      ['', 'delivered', 'delivered'],
      ['delivered', 'soft_bounced', 'delivered'],
      ['delivered', 'hard_bounced', 'hard_bounced'],
      ['soft_bounced', 'delivered', 'delivered'],
      ['suppressed', 'hard_bounced', 'hard_bounced'],
      ['hard_bounced', 'failed', 'hard_bounced'],
      ['failed', 'suppressed', 'failed'],
      [NULL, 'soft_bounced', 'soft_bounced'],
    ];
  }

}
