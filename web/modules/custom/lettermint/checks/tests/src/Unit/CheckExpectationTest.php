<?php

namespace Drupal\Tests\lettermint_checks\Unit;

use Drupal\lettermint\Event\LettermintWebhook;
use Drupal\lettermint_checks\CheckExpectation;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the matching of check expectations.
 */
#[CoversClass(CheckExpectation::class)]
#[Group('lettermint_checks')]
class CheckExpectationTest extends UnitTestCase {

  /**
   * Tests that all webhooks and state conditions of an alternative count.
   */
  public function testEventsAndState(): void {

    $created = LettermintWebhook::MessageCreated;
    $delivered = LettermintWebhook::MessageDelivered;
    $expectation = CheckExpectation::events(
      [$created, $delivered],
      ['delivery_status' => 'delivered', 'message_id' => TRUE],
    );
    $state = ['delivery_status' => 'delivered', 'message_id' => 'lm-1'];
    $no_id = ['delivery_status' => 'delivered', 'message_id' => NULL];

    $missing = $expectation->isMet([$created], $state);
    $this->assertFalse($missing);
    $met = $expectation->isMet([$created, $delivered], $state);
    $this->assertTrue($met);
    $without_id = $expectation->isMet([$created, $delivered], $no_id);
    $this->assertFalse($without_id);
  }

  /**
   * Tests that either alternative meets the expectation.
   */
  public function testAlternatives(): void {

    $hard_bounced = LettermintWebhook::MessageHardBounced;
    $suppression_added = LettermintWebhook::SuppressionAdded;
    $suppressed = LettermintWebhook::MessageSuppressed;
    $expectation = CheckExpectation::events([$hard_bounced, $suppression_added])
      ->orEvents([$suppressed]);

    $first = [$hard_bounced, $suppression_added];
    $met = $expectation->isMet($first, []);
    $this->assertTrue($met);
    $missing = $expectation->isMet([$hard_bounced], []);
    $this->assertFalse($missing);
    $second = $expectation->isMet([$suppressed], []);
    $this->assertTrue($second);
  }

  /**
   * Tests that an unexpected outcome doesn't meet an expectation.
   */
  public function testUnexpectedOutcome(): void {

    $delivered = LettermintWebhook::MessageDelivered;
    $hard_bounced = LettermintWebhook::MessageHardBounced;

    $expectation = CheckExpectation::events([$delivered]);
    $bounce = $expectation->isMet([$hard_bounced], []);
    $this->assertFalse($bounce);

    // An out-of-band bounce waits for the bounce after the delivery.
    $out_of_band = CheckExpectation::events(
      [$delivered, $hard_bounced],
      ['delivery_status' => 'hard_bounced'],
    );
    $state = ['delivery_status' => 'delivered'];
    $waiting = $out_of_band->isMet([$delivered], $state);
    $this->assertFalse($waiting);
  }

  /**
   * Tests that an expectation survives the key-value store's serialization.
   */
  public function testSerializationRoundTrip(): void {

    $expectation = CheckExpectation::events(
      [LettermintWebhook::MessageDelivered],
      ['spam_complaint_at' => TRUE],
    )->orEvents([LettermintWebhook::MessageSuppressed]);

    $classes = [CheckExpectation::class, LettermintWebhook::class];
    $restored = unserialize(serialize($expectation), [
      'allowed_classes' => $classes,
    ]);
    $this->assertEquals($expectation, $restored);
  }

}
