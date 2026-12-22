<?php

namespace Drupal\Tests\lettermint_checks\Unit;

use Drupal\lettermint_checks\CheckResult;
use Drupal\lettermint_checks\CheckStatus;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the status of check results.
 */
#[CoversClass(CheckResult::class)]
#[Group('lettermint_checks')]
class CheckResultTest extends UnitTestCase {

  /**
   * Tests the status from the met flags, the timeout and the manual flag.
   */
  public function testStatus(): void {
    $all_met = $this->messages(TRUE, TRUE);
    $one_missing = $this->messages(TRUE, FALSE);
    $cases = [
      [$all_met, FALSE, FALSE, CheckStatus::Passed],
      [$all_met, FALSE, TRUE, CheckStatus::Passed],
      [$one_missing, FALSE, FALSE, CheckStatus::Waiting],
      [$one_missing, FALSE, TRUE, CheckStatus::Failed],
      [$one_missing, TRUE, TRUE, CheckStatus::Manual],
      [[], FALSE, FALSE, CheckStatus::Failed],
      [[], TRUE, FALSE, CheckStatus::Failed],
    ];
    foreach ($cases as [$messages, $manual, $timed_out, $status]) {
      $result = CheckResult::fromMessages($messages, $manual, $timed_out);
      $this->assertSame($status, $result->status);
      $this->assertSame($messages, $result->messages);
    }
  }

  /**
   * Builds two evaluated messages without received webhooks.
   *
   * @return array<int, array{received: list<array{event_id: string, event_type: \Drupal\lettermint\Event\WebhookEventType, occurred_at: int}>, met: bool}>
   *   The evaluated messages.
   */
  protected function messages(bool $first, bool $second): array {
    return [
      1 => ['received' => [], 'met' => $first],
      2 => ['received' => [], 'met' => $second],
    ];
  }

}
