<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Queue\QueueFactory;
use Drupal\lettermint\Service\EventStore;
use Drupal\lettermint\Service\WebhookStatus;
use Drupal\Tests\lettermint\Traits\LettermintWebhookTrait;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the Lettermint webhook endpoint.
 */
#[Group('lettermint')]
class WebhookControllerTest extends ExistingSiteBase {

  use LettermintWebhookTrait;

  /**
   * The webhook secret of the tests.
   */
  const string SECRET = 'whsec_test';

  /**
   * The event IDs the tests posted.
   *
   * @var string[]
   */
  protected array $eventIds = [];

  /**
   * The claimed queue items of the posted events.
   *
   * @var object[]
   */
  protected array $claimedItems = [];

  /**
   * Sets the webhook secret.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setWebhookSecret(static::SECRET);
  }

  /**
   * Removes the stored events and their queue items, restores the settings.
   */
  protected function tearDown(): void {
    $row_ids = [];
    foreach ($this->eventIds as $event_id) {
      $row_ids = array_merge($row_ids, $this->rowIds($event_id));
      $this->cleanupEvent($event_id);
    }
    $this->deleteQueueItems($row_ids);
    parent::tearDown();
  }

  /**
   * Tests that a valid delivery is stored and queued.
   */
  public function testValidDeliveryIsStoredAndQueued(): void {

    $envelope = $this->trackedEnvelope('message.delivered');
    $this->assertSame(200, $this->postWebhook($envelope)->getStatusCode());

    $row_ids = $this->rowIds($envelope['id']);
    $this->assertCount(1, $row_ids);
    $items = $this->claimQueueItems($row_ids);
    $this->assertCount(1, $items);
    $this->assertSame(['event' => $row_ids[0]], $items[0]->data);
  }

  /**
   * Tests that a repeated delivery is acknowledged and stored once.
   */
  public function testDuplicateIsAcknowledged(): void {

    $envelope = $this->trackedEnvelope('message.delivered');
    $this->assertSame(200, $this->postWebhook($envelope)->getStatusCode());
    $this->assertSame(200, $this->postWebhook($envelope)->getStatusCode());

    $row_ids = $this->rowIds($envelope['id']);
    $this->assertCount(1, $row_ids);
    $this->assertCount(1, $this->claimQueueItems($row_ids));
  }

  /**
   * Tests that deliveries failing the signature check are rejected.
   *
   * The answer is a 503, so that Lettermint retries them.
   */
  public function testRejected(): void {

    $envelope = $this->trackedEnvelope('message.delivered');
    $response = $this->postWebhook($envelope, 'whsec_wrong');
    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame([], $this->rowIds($envelope['id']));

    $envelope = $this->trackedEnvelope('message.delivered');
    $response = $this->postWebhook($envelope, signed_at: time() - 301);
    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame([], $this->rowIds($envelope['id']));

    $envelope = $this->trackedEnvelope('message.delivered');
    $response = $this->postWebhook($envelope, headers: ['X-Lettermint-Delivery' => NULL]);
    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame([], $this->rowIds($envelope['id']));

    // Sign the original body, then post it with the last byte of the ID
    // changed.
    $envelope = $this->trackedEnvelope('message.delivered');
    $signed_at = time();
    $signature = $this->signWebhook(Json::encode($envelope), static::SECRET, $signed_at);
    $envelope['id'] = substr($envelope['id'], 0, -1) . (str_ends_with($envelope['id'], 'x') ? 'y' : 'x');
    $this->eventIds[] = $envelope['id'];
    $response = $this->postWebhook($envelope, signed_at: $signed_at, headers: ['X-Lettermint-Signature' => $signature]);
    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame([], $this->rowIds($envelope['id']));
  }

  /**
   * Tests that a body over the size limit is refused.
   */
  public function testTooLarge(): void {
    $this->assertSame(413, $this->postWebhookBody(str_repeat('a', 1048577))->getStatusCode());
  }

  /**
   * Tests that deliveries are refused without a configured secret.
   */
  public function testNoSecret(): void {
    $this->setWebhookSecret(NULL);
    $envelope = $this->trackedEnvelope('message.delivered');
    $this->assertSame(503, $this->postWebhook($envelope, static::SECRET)->getStatusCode());
    $this->assertSame([], $this->rowIds($envelope['id']));
  }

  /**
   * Tests the answers to events the site doesn't take.
   *
   * An event type the site doesn't listen to is acknowledged and dropped.
   * Required events are always on, so it is an optional one. While the
   * webhook is switched off, every event is refused with 503, so Lettermint
   * retries it.
   */
  public function testSwitchedOff(): void {

    $config = \Drupal::configFactory()->getEditable('lettermint.settings');
    $events = $config->get('webhook.events');
    $enabled = $config->get('webhook.enabled');
    try {
      $other_events = array_values(array_diff($events, ['message.sent']));
      $config->set('webhook.events', $other_events)->save();
      $envelope = $this->trackedEnvelope('message.sent');
      $this->assertSame(200, $this->postWebhook($envelope)->getStatusCode());
      $this->assertSame([], $this->rowIds($envelope['id']));

      $config->set('webhook.events', $events)
        ->set('webhook.enabled', FALSE)
        ->save();
      $envelope = $this->trackedEnvelope('message.delivered');
      $this->assertSame(503, $this->postWebhook($envelope)->getStatusCode());
      $this->assertSame([], $this->rowIds($envelope['id']));
    }
    finally {
      $config->set('webhook.events', $events)
        ->set('webhook.enabled', $enabled)
        ->save();
    }
  }

  /**
   * Tests that a storage failure answers 500, so Lettermint retries.
   */
  public function testStoreFailureAnswers500(): void {
    $store = $this->container->get('lettermint.event_store');
    $mock = $this->createMock(EventStore::class);
    $mock->method('storeOnce')->willThrowException(new \RuntimeException('The database is away.'));
    $this->container->set('lettermint.event_store', $mock);
    try {
      $envelope = $this->trackedEnvelope('message.delivered');
      $this->assertSame(500, $this->postWebhook($envelope)->getStatusCode());
    }
    finally {
      $this->container->set('lettermint.event_store', $store);
    }
  }

  /**
   * Tests that an event that can't be queued is not stored either.
   *
   * So the retry of its delivery is stored and queued.
   */
  public function testQueueFailureStoresNothing(): void {

    $envelope = $this->trackedEnvelope('message.unsubscribed');
    $queue_factory = $this->container->get('queue');
    $failing_factory = $this->createMock(QueueFactory::class);
    $failing_factory->method('get')
      ->willThrowException(new \RuntimeException('The queue is away.'));
    $this->container->set('queue', $failing_factory);
    try {
      $this->assertSame(500, $this->postWebhook($envelope)->getStatusCode());
    }
    finally {
      $this->container->set('queue', $queue_factory);
    }
    $this->assertSame([], $this->rowIds($envelope['id']));

    $this->assertSame(200, $this->postWebhook($envelope)->getStatusCode());
    $row_ids = $this->rowIds($envelope['id']);
    $this->assertCount(1, $row_ids);
    $this->assertCount(1, $this->claimQueueItems($row_ids));
  }

  /**
   * Tests that a test delivery is answered and recorded, not stored.
   */
  public function testWebhookTest(): void {

    $state = \Drupal::state();
    $test = $state->get(WebhookStatus::TEST_STATE);
    try {
      $envelope = $this->envelope('webhook.test', [
        'message' => 'This is a test webhook delivery',
        'webhook_id' => 'wh-test',
        'webhook_name' => 'Test webhook',
      ]);
      $this->eventIds[] = $envelope['id'];
      $this->assertSame(200, $this->postWebhook($envelope)->getStatusCode());
      $this->assertSame([], $this->rowIds($envelope['id']));

      $recorded = $state->get(WebhookStatus::TEST_STATE);
      $this->assertSame('wh-test', $recorded['webhook_id']);
      $this->assertSame('Test webhook', $recorded['webhook_name']);
      $this->assertGreaterThan(time() - 60, $recorded['received_at']);
    }
    finally {
      $state->set(WebhookStatus::TEST_STATE, $test);
    }
  }

  /**
   * Tests that a test delivery of a message event is answered, not stored.
   */
  public function testTestDeliveryOfMessageEvent(): void {
    $envelope = ['test' => TRUE] + $this->trackedEnvelope('message.hard_bounced');
    $this->assertSame(200, $this->postWebhook($envelope)->getStatusCode());
    $this->assertSame([], $this->rowIds($envelope['id']));
  }

  /**
   * Builds an envelope whose rows are cleaned up after the test.
   *
   * @return array{id: string, event: string, timestamp: string, context: array<string, string>, data: array<string, mixed>}
   *   The envelope.
   */
  protected function trackedEnvelope(string $type): array {
    $envelope = $this->envelope($type, ['message_id' => 'lm-' . $this->randomMachineName()]);
    $this->eventIds[] = $envelope['id'];
    return $envelope;
  }

  /**
   * Gets the IDs of the stored rows of an event.
   *
   * @return int[]
   *   The row IDs.
   */
  protected function rowIds(string $event_id): array {
    $ids = \Drupal::entityTypeManager()->getStorage('lettermint_event')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('event_id', $event_id)
      ->execute();
    $row_ids = [];
    foreach ($ids as $id) {
      $row_ids[] = (int) $id;
    }
    return $row_ids;
  }

  /**
   * Claims the queue items that reference rows, releasing the others.
   *
   * Released items are claimable at once, so all items are claimed first.
   * The claimed items are deleted in tearDown().
   *
   * @param int[] $row_ids
   *   The row IDs.
   *
   * @return object[]
   *   The claimed items of the rows.
   */
  protected function claimQueueItems(array $row_ids): array {

    $queue = \Drupal::queue('lettermint_event');
    $claimed = [];
    while ($item = $queue->claimItem()) {
      $claimed[] = $item;
    }

    $items = [];
    foreach ($claimed as $item) {
      if (in_array($item->data['event'] ?? NULL, $row_ids, TRUE)) {
        $items[] = $item;
        $this->claimedItems[] = $item;
      }
      else {
        $queue->releaseItem($item);
      }
    }
    return $items;
  }

  /**
   * Deletes the queue items that reference rows.
   *
   * @param int[] $row_ids
   *   The row IDs.
   */
  protected function deleteQueueItems(array $row_ids): void {
    $this->claimQueueItems($row_ids);
    $queue = \Drupal::queue('lettermint_event');
    foreach ($this->claimedItems as $item) {
      $queue->deleteItem($item);
    }
  }

}
