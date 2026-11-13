<?php

namespace Drupal\Tests\lettermint\Unit;

use Drupal\lettermint\StatsRates;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the rates calculated from the counts.
 */
#[CoversClass(StatsRates::class)]
#[Group('lettermint')]
class StatsRatesTest extends UnitTestCase {

  /**
   * Tests the rates of a row of counts.
   *
   * @param array<string, int> $counts
   *   The counts.
   * @param array<string, float|null> $expected
   *   The expected rates.
   */
  #[DataProvider('providerFromCounts')]
  public function testFromCounts(array $counts, array $expected): void {
    $this->assertEquals($expected, StatsRates::fromCounts($counts));
  }

  /**
   * Provides the counts and the expected rates.
   *
   * @return array<string, array{array<string, int>, array<string, float|null>}>
   *   The test cases.
   */
  public static function providerFromCounts(): array {
    $names = [
      'sent', 'delivered', 'hard_bounced', 'complaints', 'unsubscribes',
      'open_tracked_delivered', 'click_tracked_delivered', 'opened',
      'privacy_only', 'clicked', 'both_tracked_engaged',
      'both_tracked_clicked',
    ];
    return [
      'full' => [
        [
          'sent' => 100,
          'delivered' => 80,
          'hard_bounced' => 10,
          'complaints' => 4,
          'unsubscribes' => 8,
          'open_tracked_delivered' => 40,
          'click_tracked_delivered' => 20,
          'opened' => 20,
          'privacy_only' => 10,
          'clicked' => 5,
          'both_tracked_engaged' => 10,
          'both_tracked_clicked' => 5,
        ],
        [
          'delivery_rate' => 0.8,
          'bounce_rate' => 0.1,
          'complaint_rate' => 0.05,
          'unsubscribe_rate' => 0.1,
          'open_rate' => 0.5,
          'privacy_open_rate' => 0.25,
          'click_rate' => 0.25,
          'click_to_open_rate' => 0.5,
        ],
      ],
      'zeros' => [
        array_fill_keys($names, 0),
        [
          'delivery_rate' => NULL,
          'bounce_rate' => NULL,
          'complaint_rate' => NULL,
          'unsubscribe_rate' => NULL,
          'open_rate' => NULL,
          'privacy_open_rate' => NULL,
          'click_rate' => NULL,
          'click_to_open_rate' => NULL,
        ],
      ],
    ];
  }

}
