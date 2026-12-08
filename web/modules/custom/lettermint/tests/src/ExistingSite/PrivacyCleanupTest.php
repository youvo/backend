<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use Drupal\Component\Serialization\Json;
use Drupal\lettermint\Entity\LettermintEvent;
use Drupal\lettermint\Entity\LettermintEventInterface;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintMessageLink;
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
    $event = $this->createEvent(TRUE, $now - 2592001, $expired);

    \Drupal::service('lettermint.privacy_cleanup')->run($now);

    $expired = $this->reloadMessage($expired);
    $this->assertNull($expired->getUserId());
    $this->assertNull($expired->getEmail());
    $this->assertNull($expired->get('bounce_reason')->value);
    $this->assertNull($expired->getIdempotencyKey());

    $event = $this->reloadEvent($event);
    $this->assertNull($event->get('recipient')->value);
    $this->assertNull($event->get('user_agent')->value);
    $this->assertNull($event->get('payload')->value);
    $this->assertNull($event->get('destination_url')->value);
    $this->assertSame([], $event->getPayload());
    $this->assertSame('message.opened', $event->getType());
    $this->assertSame($now - 2592001, $event->getOccurredAt());
    $this->assertSame('human', $event->get('classification')->value);
    $this->assertSame('desktop', $event->get('device_type')->value);

    $recent = $this->reloadMessage($recent);
    $this->assertSame((int) $user->id(), $recent->getUserId());
    $this->assertSame('cleanup@example.com', $recent->getEmail());
    $this->assertSame('550 <cleanup@example.com>: unknown user', $recent->get('bounce_reason')->value);
    $this->assertNotNull($recent->getIdempotencyKey());
  }

  /**
   * Tests that an unprocessed event keeps its payload.
   */
  public function testUnprocessedEventKeepsPayload(): void {

    $now = time();
    $message = $this->createMessage($now - 2592001);
    $event = $this->createEvent(FALSE, $now - 2592001, $message);

    \Drupal::service('lettermint.privacy_cleanup')->run($now);

    $event = $this->reloadEvent($event);
    $this->assertSame('cleanup@example.com', $event->get('recipient')->value);
    $this->assertSame('message.opened', $event->getPayload()['event']);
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
    $event = $this->createEvent(TRUE, $now - 100, $message);

    \Drupal::service('lettermint.privacy_cleanup')->run($now);

    $this->assertNull($this->reloadEvent($event)->get('recipient')->value);
  }

  /**
   * Tests that deleting a user anonymizes their messages and events.
   */
  public function testUserDeletion(): void {

    $now = time();
    $user = $this->createUser();
    $message = $this->createMessage($now - 100, (int) $user->id());
    $event = $this->createEvent(TRUE, $now - 100, $message);

    $user->delete();

    $message = $this->reloadMessage($message);
    $this->assertNull($message->getUserId());
    $this->assertNull($message->getEmail());
    $this->assertNull($message->get('bounce_reason')->value);
    $this->assertNull($message->getIdempotencyKey());
    $event = $this->reloadEvent($event);
    $this->assertNull($event->get('recipient')->value);
    $this->assertNull($event->get('destination_url')->value);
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
  protected function createEvent(bool $processed, int $occurred_at, ?LettermintMessageInterface $message = NULL): LettermintEventInterface {
    $event = LettermintEvent::create([
      'event_id' => 'evt-test-' . $this->randomMachineName(16),
      'type' => 'message.opened',
      'message' => $message?->id(),
      'recipient' => 'cleanup@example.com',
      'occurred_at' => $occurred_at,
      'classification' => 'human',
      'device_type' => 'desktop',
      'user_agent' => 'Mozilla/5.0',
      'destination_url' => 'https://example.com/preferences/1.2.abc',
      'payload' => Json::encode(['event' => 'message.opened']),
      'processed' => $processed,
    ]);
    $event->save();
    $this->markEntityForCleanup($event);
    return $event;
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
  protected function reloadEvent(LettermintEventInterface $event): LettermintEventInterface {
    $reloaded = \Drupal::entityTypeManager()
      ->getStorage('lettermint_event')
      ->loadUnchanged($event->id());
    $this->assertInstanceOf(LettermintEventInterface::class, $reloaded);
    return $reloaded;
  }

}
