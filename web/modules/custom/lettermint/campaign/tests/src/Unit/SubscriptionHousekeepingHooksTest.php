<?php

namespace Drupal\Tests\lettermint_campaign\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\State\StateInterface;
use Drupal\lettermint_campaign\Hook\SubscriptionHousekeepingHooks;
use Drupal\lettermint_campaign\Service\SubscriptionManager;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests when the housekeeping cron jobs run and record their run.
 *
 * The jobs themselves are tested in SubscriptionManagerTest, at a time long
 * ago, so that they never touch the site's rows.
 */
#[CoversClass(SubscriptionHousekeepingHooks::class)]
#[Group('lettermint_campaign')]
class SubscriptionHousekeepingHooksTest extends UnitTestCase {

  /**
   * The request time of the cron runs.
   */
  const int NOW = 1800000000;

  /**
   * The state values by key.
   *
   * @var array<string, int>
   */
  protected array $stateValues = [];

  /**
   * Tests the reminder job's schedule.
   */
  public function testRemindSchedule(): void {

    $key = SubscriptionHousekeepingHooks::REMIND_STATE;
    $manager = $this->createMock(SubscriptionManager::class);
    $manager->expects($this->exactly(2))
      ->method('remindPending')
      ->with(static::NOW)
      ->willReturnOnConsecutiveCalls(3, SubscriptionManager::HOUSEKEEPING_LIMIT);
    $hooks = $this->hooks($manager);

    // The first run is due and records its time.
    $hooks->cronRemindPending();
    $this->assertSame(static::NOW, $this->stateValues[$key]);

    // Within the interval nothing runs.
    $this->stateValues[$key] = static::NOW - 3600;
    $hooks->cronRemindPending();
    $this->assertSame(static::NOW - 3600, $this->stateValues[$key]);

    // A run that hit the limit leaves the earlier time, so the next goes on.
    $last_run = static::NOW - SubscriptionHousekeepingHooks::INTERVAL;
    $this->stateValues[$key] = $last_run;
    $hooks->cronRemindPending();
    $this->assertSame($last_run, $this->stateValues[$key]);
  }

  /**
   * Tests the deletion job's schedule.
   */
  public function testDeleteSchedule(): void {

    $key = SubscriptionHousekeepingHooks::DELETE_STATE;
    $manager = $this->createMock(SubscriptionManager::class);
    $manager->expects($this->exactly(2))
      ->method('deletePending')
      ->with(static::NOW)
      ->willReturnOnConsecutiveCalls(SubscriptionManager::HOUSEKEEPING_LIMIT, 0);
    $hooks = $this->hooks($manager);

    // A run that hit the limit records nothing.
    $hooks->cronDeletePending();
    $this->assertArrayNotHasKey($key, $this->stateValues);

    // A run a little early, within the cron margin, still runs.
    $last_run = static::NOW - SubscriptionHousekeepingHooks::INTERVAL
      + SubscriptionHousekeepingHooks::CRON_MARGIN - 1;
    $this->stateValues[$key] = $last_run;
    $hooks->cronDeletePending();
    $this->assertSame(static::NOW, $this->stateValues[$key]);

    // Within the interval nothing runs.
    $hooks->cronDeletePending();
    $this->assertSame(static::NOW, $this->stateValues[$key]);
  }

  /**
   * Builds the hooks on an in-memory state at the fixed request time.
   */
  protected function hooks(SubscriptionManager $manager): SubscriptionHousekeepingHooks {

    $state = $this->createMock(StateInterface::class);
    $state->method('get')
      ->willReturnCallback(fn (string $key) => $this->stateValues[$key] ?? NULL);
    $state->method('set')
      ->willReturnCallback(function (string $key, int $value): void {
        $this->stateValues[$key] = $value;
      });

    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(static::NOW);
    return new SubscriptionHousekeepingHooks($state, $manager, $time);
  }

}
