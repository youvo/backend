<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\lettermint\Service\EventStore;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests that the event store keeps each webhook envelope once.
 */
#[Group('lettermint')]
class EventStoreTest extends ExistingSiteBase {

  /**
   * Tests that a repeated delivery of an envelope is stored once.
   */
  public function testStoreOnce(): void {

    $event_id = 'evt-test-' . $this->randomMachineName();
    $envelope = [
      'id' => $event_id,
      'event' => 'message.clicked',
      'timestamp' => '2026-11-08T10:00:05Z',
      'data' => [
        'message_id' => 'lm-' . $this->randomMachineName(),
        'recipient' => 'clicked@example.com',
        'destination_url' => 'https://example.com/projects/1',
        'clicked_at' => '2026-11-08T10:00:00Z',
        'tracking_event_id' => 'te-1',
        'bot' => [
          'classification' => 'human',
          'counts_for_metrics' => TRUE,
        ],
      ],
    ];

    /** @var \Drupal\lettermint\Service\EventStore $store */
    $store = \Drupal::service('lettermint.event_store');
    $event = $store->storeOnce($envelope);
    $this->assertNotNull($event);
    $this->markEntityForCleanup($event);

    $this->assertSame($event_id, $event->getEventId());
    $this->assertSame('message.clicked', $event->getType());
    $this->assertSame(strtotime('2026-11-08T10:00:00Z'), $event->getOccurredAt());
    $this->assertSame('te-1', $event->getTrackingEventId());
    $this->assertTrue($event->countsForMetrics());
    $this->assertFalse($event->isProcessed());
    $this->assertSame($envelope, $event->getPayload());
    $this->assertSame('https://example.com/projects/1', $event->getData()['destination_url']);

    $this->assertNull($store->storeOnce($envelope));
    $this->assertSame(1, $this->countEvents($event_id));
  }

  /**
   * Tests that an envelope without an ID is logged and not stored.
   */
  public function testMissingId(): void {

    $message_id = 'lm-' . $this->randomMachineName();
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('warning');
    $store = new EventStore(
      \Drupal::entityTypeManager(),
      \Drupal::database(),
      \Drupal::time(),
      $logger,
    );
    $this->assertNull($store->storeOnce([
      'event' => 'message.delivered',
      'data' => ['message_id' => $message_id],
    ]));

    $count = \Drupal::entityTypeManager()->getStorage('lettermint_event')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('message_id', $message_id)
      ->count()
      ->execute();
    $this->assertSame(0, (int) $count);
  }

  /**
   * Tests that the database rejects a second row with the same event ID.
   */
  public function testUniqueKey(): void {

    $event_id = 'evt-test-' . $this->randomMachineName();
    $storage = \Drupal::entityTypeManager()->getStorage('lettermint_event');
    $first = $storage->create(['event_id' => $event_id, 'type' => 'message.delivered']);
    $first->save();
    $this->markEntityForCleanup($first);

    $this->expectException(EntityStorageException::class);
    $storage->create(['event_id' => $event_id, 'type' => 'message.delivered'])->save();
  }

  /**
   * Counts the stored rows with an event ID.
   */
  protected function countEvents(string $event_id): int {
    return (int) \Drupal::entityTypeManager()->getStorage('lettermint_event')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('event_id', $event_id)
      ->count()
      ->execute();
  }

}
