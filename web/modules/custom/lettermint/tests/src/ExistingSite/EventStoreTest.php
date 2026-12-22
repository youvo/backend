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
    $stored_event = $store->storeOnce($envelope);
    $this->assertNotNull($stored_event);
    $this->markEntityForCleanup($stored_event);

    $this->assertSame($event_id, $stored_event->getEventId());
    $this->assertSame('message.clicked', $stored_event->getType());
    $this->assertSame(strtotime('2026-11-08T10:00:00Z'), $stored_event->getOccurredAt());
    $this->assertSame('te-1', $stored_event->getTrackingEventId());
    $this->assertTrue($stored_event->countsForMetrics());
    $this->assertFalse($stored_event->isProcessed());
    $this->assertSame($envelope, $stored_event->getPayload());
    $this->assertSame('https://example.com/projects/1', $stored_event->getData()['destination_url']);

    $this->assertNull($store->storeOnce($envelope));
    $this->assertSame(1, $this->countEvents($event_id));
  }

  /**
   * Tests the occurred time of each event type.
   */
  public function testOccurredAt(): void {
    /** @var \Drupal\lettermint\Service\EventStore $store */
    $store = \Drupal::service('lettermint.event_store');
    $envelope_time = '2026-11-08T10:00:10Z';
    $cases = [
      // An engagement event takes its own time, wherever it stands in the
      // data and whatever other times the data holds.
      [
        'message.opened',
        ['engagement_confirmed_at' => '2026-11-08T09:00:00Z', 'opened_at' => '2026-11-08T10:00:00Z'],
        '2026-11-08T10:00:00Z',
      ],
      [
        'message.clicked',
        ['scheduled_at' => '2026-11-08T09:00:00Z', 'clicked_at' => '2026-11-08T10:00:01Z'],
        '2026-11-08T10:00:01Z',
      ],
      ['message.unsubscribed', ['unsubscribed_at' => '2026-11-08T10:00:02Z'], '2026-11-08T10:00:02Z'],
      // Any other event takes the envelope time.
      ['message.scheduled', ['scheduled_at' => '2026-11-09T09:00:00Z'], $envelope_time],
      ['message.delivered', [], $envelope_time],
    ];
    foreach ($cases as [$type, $data, $expected]) {
      $stored_event = $store->storeOnce([
        'id' => 'evt-test-' . $this->randomMachineName(),
        'event' => $type,
        'timestamp' => $envelope_time,
        'data' => $data,
      ]);
      $this->assertNotNull($stored_event);
      $this->markEntityForCleanup($stored_event);
      $this->assertSame(strtotime($expected), $stored_event->getOccurredAt(), $type);
    }
  }

  /**
   * Tests that an envelope without an ID is logged and not stored.
   */
  public function testMissingId(): void {

    $message_id = 'lm-' . $this->randomMachineName();
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('warning');
    $store = new EventStore(
      \Drupal::database(),
      \Drupal::entityTypeManager(),
      $logger,
      \Drupal::time(),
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
