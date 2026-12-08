<?php

namespace Drupal\Tests\lettermint_checks\Traits;

use Drupal\lettermint\Entity\LettermintEventInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintSuppressionInterface;
use Drupal\lettermint\Event\LettermintWebhook;
use Drupal\lettermint_checks\CheckStatus;
use Drupal\lettermint_checks\Service\CheckRuns;
use Drupal\Tests\lettermint\Traits\LettermintWebhookTrait;

/**
 * Simulates the webhooks of check runs in ExistingSite tests.
 *
 * Call cleanupRuns() in tearDown(): it removes the runs in $runIds and the
 * queue items of the posted events.
 */
trait CheckRunTestTrait {

  use LettermintWebhookTrait;

  /**
   * The IDs of the runs the test started.
   *
   * @var string[]
   */
  protected array $runIds = [];

  /**
   * The IDs of the event rows the test posted.
   *
   * @var int[]
   */
  protected array $eventRowIds = [];

  /**
   * Removes the runs and the queue items of the posted events.
   */
  protected function cleanupRuns(): void {

    $store = \Drupal::keyValueExpirable(CheckRuns::COLLECTION);
    $store->deleteMultiple($this->runIds);

    $queue = \Drupal::queue('lettermint_event');
    $claimed = [];
    while ($item = $queue->claimItem()) {
      $claimed[] = $item;
    }
    foreach ($claimed as $item) {
      if (in_array($item->data['event'] ?? NULL, $this->eventRowIds, TRUE)) {
        $queue->deleteItem($item);
      }
      else {
        $queue->releaseItem($item);
      }
    }
  }

  /**
   * Loads the messages of a run.
   *
   * @return \Drupal\lettermint\Entity\LettermintMessageInterface[]
   *   The messages, in the order of their IDs.
   */
  protected function runMessages(string $run_id): array {
    $run = $this->checkRuns()->load($run_id);
    $storage = \Drupal::entityTypeManager()->getStorage('lettermint_message');
    $messages = [];
    foreach ($storage->loadMultiple(array_keys($run['messages'])) as $message) {
      $this->assertInstanceOf(LettermintMessageInterface::class, $message);
      $messages[] = $message;
    }
    return $messages;
  }

  /**
   * Posts a signed webhook event of a message and processes it.
   *
   * @param \Drupal\lettermint\Event\LettermintWebhook $webhook
   *   The webhook of the event.
   * @param \Drupal\lettermint\Entity\LettermintMessageInterface $message
   *   The message.
   * @param array<string, mixed> $data
   *   The event data besides the metadata and the recipient.
   */
  protected function deliver(LettermintWebhook $webhook, LettermintMessageInterface $message, array $data = []): void {
    $data += [
      'message_id' => 'lm-' . $this->randomMachineName(),
      'recipient' => $message->getEmail(),
      'metadata' => ['message' => $message->uuid()],
    ];
    $this->postAndProcess($webhook->value, $data);
  }

  /**
   * Posts a signed suppression.added event of an address and processes it.
   *
   * Marks the mirror row the event creates for cleanup.
   *
   * @param string $email
   *   The suppressed address, sent as "email" unless $data sets the address.
   * @param array<string, mixed> $data
   *   The event data that replaces the default one.
   * @param int|null $occurred_at
   *   The time the event occurred; defaults to now.
   */
  protected function deliverSuppression(string $email, array $data = [], ?int $occurred_at = NULL): void {

    $suppression_id = 'sup-test-' . $this->randomMachineName();
    $data += [
      'id' => $suppression_id,
      'email' => $email,
      'scope' => 'team',
      'applies_to' => 'all',
      'reason' => 'hard_bounce',
    ];
    $this->postAndProcess('suppression.added', $data, $occurred_at);

    $suppressions = \Drupal::entityTypeManager()
      ->getStorage('lettermint_suppression')
      ->loadByProperties(['suppression_id' => $data['id']]);
    $suppression = reset($suppressions);
    $interface = LettermintSuppressionInterface::class;
    $this->assertInstanceOf($interface, $suppression);
    $this->markEntityForCleanup($suppression);
  }

  /**
   * Posts a signed webhook event and processes its stored row.
   *
   * @param string $type
   *   The event type.
   * @param array<string, mixed> $data
   *   The event data.
   * @param int|null $occurred_at
   *   The time the event occurred; defaults to now.
   */
  protected function postAndProcess(string $type, array $data, ?int $occurred_at = NULL): void {

    $envelope = $this->envelope($type, $data);
    if ($occurred_at !== NULL) {
      $envelope['timestamp'] = gmdate('Y-m-d\TH:i:s\Z', $occurred_at);
    }
    $this->assertSame(200, $this->postWebhook($envelope)->getStatusCode());

    $events = \Drupal::entityTypeManager()
      ->getStorage('lettermint_event')
      ->loadByProperties(['event_id' => $envelope['id']]);
    $event = reset($events);
    $this->assertInstanceOf(LettermintEventInterface::class, $event);
    $this->markEntityForCleanup($event);
    $this->eventRowIds[] = (int) $event->id();
    \Drupal::service('lettermint.event_processor')->process($event);
  }

  /**
   * Asserts the status of a run.
   */
  protected function assertStatus(CheckStatus $status, string $run_id): void {
    $this->assertSame($status, $this->checkRuns()->evaluate($run_id)->status);
  }

  /**
   * Gets the check runs service.
   */
  protected function checkRuns(): CheckRuns {
    return \Drupal::service('lettermint_checks.check_runs');
  }

}
