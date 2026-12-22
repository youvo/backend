<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use Drupal\Component\Serialization\Json;
use Drupal\lettermint\Entity\LettermintEvent;
use Drupal\lettermint\Entity\LettermintEventInterface;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintMessageLink;
use Drupal\lettermint\Service\PrivacyCleanup;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the anonymization of Lettermint messages and events.
 */
#[Group('lettermint')]
class PrivacyCleanupTest extends ExistingSiteBase {

  /**
   * Tests that an expired message and its processed event are anonymized.
   */
  public function testExpiredMessageIsAnonymized(): void {

    $now = time();
    $user = $this->createUser();
    $expired = $this->createMessage($now - 2592001, (int) $user->id());
    $recent = $this->createMessage($now - 100, (int) $user->id());
    $stored_event = $this->createEvent(TRUE, $now - 2592001, $expired);

    \Drupal::service('lettermint.privacy_cleanup')->run($now);

    $expired = $this->reloadMessage($expired);
    $this->assertNull($expired->getUserId());
    $this->assertNull($expired->getEmail());
    $this->assertNull($expired->get('bounce_reason')->value);
    $this->assertNull($expired->getIdempotencyKey());

    $stored_event = $this->reloadEvent($stored_event);
    $this->assertNull($stored_event->get('recipient')->value);
    $this->assertNull($stored_event->get('user_agent')->value);
    $this->assertNull($stored_event->get('payload')->value);
    $this->assertNull($stored_event->get('destination_url')->value);
    $this->assertNull($stored_event->get('anchor_text')->value);
    $this->assertSame([], $stored_event->getPayload());
    $this->assertSame('message.opened', $stored_event->getType());
    $this->assertSame($now - 2592001, $stored_event->getOccurredAt());
    $this->assertSame('human', $stored_event->get('classification')->value);
    $this->assertSame('desktop', $stored_event->get('device_type')->value);

    $recent = $this->reloadMessage($recent);
    $this->assertSame((int) $user->id(), $recent->getUserId());
    $this->assertSame('cleanup@example.com', $recent->getEmail());
    $this->assertSame('550 <cleanup@example.com>: unknown user', $recent->get('bounce_reason')->value);
    $this->assertNotNull($recent->getIdempotencyKey());
  }

  /**
   * Tests that a run out of time stops, and the next one continues.
   */
  public function testRunContinues(): void {

    $now = time();
    $first = $this->createMessage($now - 2592001);
    $second = $this->createMessage($now - 2592001);

    // One row per batch and no time: the run stops after its first batch.
    $no_time = new class(
      \Drupal::database(),
      \Drupal::entityTypeManager(),
      \Drupal::time(),
    ) extends PrivacyCleanup {

      const int BATCH_SIZE = 1;

      const int TIME_LIMIT = 0;

    };
    $this->assertFalse($no_time->run($now));

    $cleanup = \Drupal::service('lettermint.privacy_cleanup');
    $this->assertTrue($cleanup->run($now));
    $this->assertNull($this->reloadMessage($first)->getEmail());
    $this->assertNull($this->reloadMessage($second)->getEmail());
  }

  /**
   * Tests that unprocessed events are anonymized as well.
   *
   * A failed event counts as settled. One that still waits keeps its data
   * when its user is deleted, but not past the retention.
   */
  public function testUnprocessedEvents(): void {

    $now = time();
    $cleanup = \Drupal::service('lettermint.privacy_cleanup');
    $user = $this->createUser();
    $message = $this->createMessage($now - 100, (int) $user->id());
    $waiting = $this->createEvent(FALSE, $now - 100, $message);
    $failed = $this->createEvent(FALSE, $now - 100, $message);
    $failed->setError('RuntimeException in Test.php:1')->save();
    $expired = $this->createEvent(FALSE, $now - 2592001);

    $user->delete();
    $cleanup->run($now);

    $failed = $this->reloadEvent($failed);
    $this->assertNull($failed->get('recipient')->value);
    $this->assertSame([], $failed->getPayload());
    $this->assertSame('RuntimeException in Test.php:1', $failed->getError());
    $expired = $this->reloadEvent($expired);
    $this->assertNull($expired->get('recipient')->value);
    $this->assertSame([], $expired->getPayload());
    $this->assertSame(PrivacyCleanup::EXPIRED_ERROR, $expired->getError());
    \Drupal::service('lettermint.event_processor')->process($expired);
    $this->assertFalse($this->reloadEvent($expired)->isProcessed());
    $waiting = $this->reloadEvent($waiting);
    $this->assertSame('cleanup@example.com', $waiting->get('recipient')->value);
    $this->assertSame('message.opened', $waiting->getPayload()['event']);
    $this->assertNull($waiting->getError());
  }

  /**
   * Tests that an event without a message expires by its occurrence.
   */
  public function testEventWithoutMessage(): void {

    $now = time();
    $expired = $this->createEvent(TRUE, $now - 2592001);
    $recent = $this->createEvent(TRUE, $now - 100);

    \Drupal::service('lettermint.privacy_cleanup')->run($now);

    $this->assertSame([], $this->reloadEvent($expired)->getPayload());
    $recent_type = $this->reloadEvent($recent)->getPayload()['event'];
    $this->assertSame('message.opened', $recent_type);
  }

  /**
   * Tests that a later event of an anonymized message is anonymized at once.
   *
   * Events of a deleted user's message may arrive or be processed after the
   * deletion.
   */
  public function testEventOfAnonymizedMessage(): void {

    $now = time();
    $user = $this->createUser();
    $message = $this->createMessage($now - 100, (int) $user->id());
    $user->delete();
    $stored_event = $this->createEvent(TRUE, $now - 100, $message);

    \Drupal::service('lettermint.privacy_cleanup')->run($now);

    $this->assertNull($this->reloadEvent($stored_event)->get('recipient')->value);
  }

  /**
   * Tests that deleting a user anonymizes their messages and events.
   */
  public function testUserDeletion(): void {

    $now = time();
    $address = 'Deleted.' . $this->randomMachineName() . '@Example.org';
    $user = $this->createUser([], NULL, FALSE, ['mail' => $address]);
    $message = $this->createMessage($now - 100, (int) $user->id());
    $stored_event = $this->createEvent(TRUE, $now - 100, $message);

    // A suppression event has no message; it names the address in lowercase.
    $suppression_event = $this->createEvent(TRUE, $now - 100, NULL, mb_strtolower($address));
    $other_event = $this->createEvent(TRUE, $now - 100, NULL, 'other@example.org');

    $user->delete();

    $message = $this->reloadMessage($message);
    $this->assertNull($message->getUserId());
    $this->assertNull($message->getEmail());
    $this->assertNull($message->get('bounce_reason')->value);
    $this->assertNull($message->getIdempotencyKey());
    $stored_event = $this->reloadEvent($stored_event);
    $this->assertNull($stored_event->get('recipient')->value);
    $this->assertNull($stored_event->get('destination_url')->value);
    $suppression_event = $this->reloadEvent($suppression_event);
    $this->assertNull($suppression_event->get('recipient')->value);
    $other_recipient = $this->reloadEvent($other_event)->get('recipient');
    $this->assertSame('other@example.org', $other_recipient->value);
  }

  /**
   * Tests that deleting a message deletes its links.
   */
  public function testMessageDeleteRemovesLinks(): void {

    $message = $this->createMessage(time());
    $link_ids = [];
    foreach (['https://example.com/a', 'https://example.com/b'] as $url) {
      $link = LettermintMessageLink::create([
        'message' => $message->id(),
        'destination_url' => $url,
      ]);
      $link->save();
      $link_ids[] = $link->id();
    }

    $message->delete();

    $storage = \Drupal::entityTypeManager()
      ->getStorage('lettermint_message_link');
    $this->assertSame([], $storage->loadMultiple($link_ids));
  }

  /**
   * Creates a message accepted at the given time.
   *
   * Its idempotency key names the user, as a campaign message's does.
   */
  protected function createMessage(int $accepted_at, ?int $uid = NULL): LettermintMessageInterface {
    $message = LettermintMessage::create([
      'message_type' => 'transactional',
      'user' => $uid,
      'email' => 'cleanup@example.com',
      'bounce_reason' => '550 <cleanup@example.com>: unknown user',
      'accepted_at' => $accepted_at,
      'idempotency_key' => 'campaign-1-' . $uid . '-' . $this->randomMachineName(),
    ]);
    $message->save();
    $this->markEntityForCleanup($message);
    return $message;
  }

  /**
   * Creates a stored event with personal data.
   *
   * The destination URL carries a token, as a preference link's does.
   */
  protected function createEvent(bool $processed, int $occurred_at, ?LettermintMessageInterface $message = NULL, string $recipient = 'cleanup@example.com'): LettermintEventInterface {
    $stored_event = LettermintEvent::create([
      'event_id' => 'evt-test-' . $this->randomMachineName(16),
      'type' => 'message.opened',
      'message' => $message?->id(),
      'recipient' => $recipient,
      'occurred_at' => $occurred_at,
      'classification' => 'human',
      'device_type' => 'desktop',
      'user_agent' => 'Mozilla/5.0',
      'destination_url' => 'https://example.com/preferences/1.2.abc',
      'anchor_text' => 'Preferences of Jane',
      'payload' => Json::encode(['event' => 'message.opened']),
      'processed' => $processed,
    ]);
    $stored_event->save();
    $this->markEntityForCleanup($stored_event);
    return $stored_event;
  }

  /**
   * Loads the stored state of a message.
   */
  protected function reloadMessage(LettermintMessageInterface $message): LettermintMessageInterface {
    $reloaded = \Drupal::entityTypeManager()
      ->getStorage('lettermint_message')
      ->loadUnchanged($message->id());
    $this->assertInstanceOf(LettermintMessageInterface::class, $reloaded);
    return $reloaded;
  }

  /**
   * Loads the stored state of an event.
   */
  protected function reloadEvent(LettermintEventInterface $stored_event): LettermintEventInterface {
    $reloaded = \Drupal::entityTypeManager()
      ->getStorage('lettermint_event')
      ->loadUnchanged($stored_event->id());
    $this->assertInstanceOf(LettermintEventInterface::class, $reloaded);
    return $reloaded;
  }

}
