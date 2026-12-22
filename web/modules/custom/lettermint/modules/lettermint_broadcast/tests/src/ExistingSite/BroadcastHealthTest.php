<?php

namespace Drupal\Tests\lettermint_broadcast\ExistingSite;

use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint_broadcast\Hook\BroadcastHealthHooks;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the stalled broadcast problem of the webhook health check.
 *
 * The checks run at a time long before the site's own messages, so only the
 * test's messages fall into their windows.
 */
#[Group('lettermint_broadcast')]
class BroadcastHealthTest extends ExistingSiteBase {

  /**
   * Tests that a broadcast without progress for two hours is stalled.
   */
  public function testStalledBroadcast(): void {

    $now = 1000000000;
    $this->broadcastMessage(['created' => $now - 3600]);
    $this->broadcastMessage([
      'message_type' => 'transactional',
      'created' => $now - 3 * 3600,
    ]);
    $this->broadcastMessage(['test' => TRUE, 'created' => $now - 3 * 3600]);
    $this->assertSame([], $this->problems($now));

    $this->broadcastMessage(['created' => $now - 3 * 3600]);
    $this->assertCount(1, $this->problems($now));
    // Without a sending token, the broadcast queue waits by design.
    $this->assertSame([], $this->problems($now, FALSE));

    // A test send's acceptance is no progress.
    $test_send = $this->broadcastMessage(['test' => TRUE, 'created' => $now - 3 * 3600]);
    $test_send->markAccepted('lm-' . $this->randomMachineName(), $now - 3600);
    $test_send->save();
    $this->assertCount(1, $this->problems($now));

    $accepted = $this->broadcastMessage(['created' => $now - 3 * 3600]);
    $accepted->markAccepted('lm-' . $this->randomMachineName(), $now - 5400);
    $accepted->save();
    $this->assertSame([], $this->problems($now));
  }

  /**
   * Tests that a broadcast outcome counts while it became unknown recently.
   */
  public function testUnknownBroadcastOutcome(): void {

    $now = 1000000000;
    $old_unknown = $this->broadcastMessage(['created' => $now - 8 * 86400]);
    $old_unknown->markOutcomeUnknown($now - 8 * 86400)->save();
    $this->assertSame([], $this->problems($now));

    $recent_unknown = $this->broadcastMessage(['created' => $now - 86400]);
    $recent_unknown->markOutcomeUnknown($now - 86400)->save();
    $this->assertSame([
      'Broadcast stalled: broadcast messages wait for sending with none accepted for more than two hours, or their outcome became unknown in the last seven days.',
    ], $this->problems($now));
  }

  /**
   * Creates a queued broadcast message for the test.
   *
   * @param array<string, mixed> $values
   *   The values that differ from a queued non-test broadcast message.
   */
  protected function broadcastMessage(array $values): LettermintMessage {
    $message = LettermintMessage::create($values + [
      'message_type' => 'broadcast',
      'email' => 'Health.Test+' . $this->randomMachineName() . '@Example.org',
      'test' => FALSE,
    ]);
    $message->save();
    $this->markEntityForCleanup($message);
    return $message;
  }

  /**
   * Gets the problems the hook adds to an empty list.
   *
   * @param int $now
   *   The time of the check.
   * @param bool $sending_token
   *   Whether the site has a sending token.
   *
   * @return string[]
   *   The problems.
   */
  protected function problems(int $now, bool $sending_token = TRUE): array {
    $factory = $this->createMock(LettermintClientFactory::class);
    $factory->method('hasSendingToken')->willReturn($sending_token);
    $hooks = new BroadcastHealthHooks($factory, \Drupal::database());
    $problems = [];
    $hooks->lettermintHealthProblemsAlter($problems, $now);
    return $problems;
  }

}
