<?php

namespace Drupal\Tests\lettermint_broadcast\ExistingSite;

use Drupal\lettermint_broadcast\Service\BroadcastQueue;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests that the broadcast queue splits message IDs into batches.
 */
#[Group('lettermint_broadcast')]
class BroadcastQueueTest extends ExistingSiteBase {

  /**
   * The items of this test, claimed from the queue.
   *
   * @var object[]
   */
  protected array $ownItems = [];

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $queue = $this->container->get('queue')->get(BroadcastQueue::QUEUE);
    foreach ($this->ownItems as $item) {
      $queue->deleteItem($item);
    }
    parent::tearDown();
  }

  /**
   * Tests that 1,001 IDs become items of 500, 500 and 1.
   */
  public function testEnqueueSplitsIntoBatches(): void {

    $base = random_int(900000000, 990000000);
    $message_ids = range($base, $base + 1000);
    $this->container->get(BroadcastQueue::class)
      ->enqueue($message_ids, 'test_builder');

    // Claim every item, keep ours and release the others only afterwards, so
    // the loop does not claim them again.
    $queue = $this->container->get('queue')->get(BroadcastQueue::QUEUE);
    $foreign_items = [];
    while ($item = $queue->claimItem()) {
      /** @var object $item */
      $data = $item->data;
      if ($data['builder'] === 'test_builder' && in_array($data['messages'][0], $message_ids, TRUE)) {
        $this->ownItems[] = $item;
      }
      else {
        $foreign_items[] = $item;
      }
    }
    foreach ($foreign_items as $item) {
      $queue->releaseItem($item);
    }

    $this->assertCount(3, $this->ownItems);
    $sizes = [];
    $claimed_ids = [];
    foreach ($this->ownItems as $item) {
      $this->assertSame('test_builder', $item->data['builder']);
      $this->assertSame(0, $item->data['attempt']);
      $this->assertNull($item->data['first_attempt']);
      $this->assertSame(0, $item->data['not_before']);
      $sizes[] = count($item->data['messages']);
      $claimed_ids = array_merge($claimed_ids, $item->data['messages']);
    }
    sort($sizes);
    $this->assertSame([1, 500, 500], $sizes);
    sort($claimed_ids);
    $this->assertSame($message_ids, $claimed_ids);
  }

}
