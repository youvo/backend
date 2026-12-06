<?php

namespace Drupal\Tests\lettermint_broadcast\ExistingSite;

use Drupal\Core\Queue\SuspendQueueException;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_broadcast\Service\BroadcastPayloads;
use Drupal\Tests\lettermint_broadcast\Traits\BroadcastTestTrait;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests that the broadcast worker builds, stores and sends a batch.
 */
#[Group('lettermint_broadcast')]
class BroadcastWorkerTest extends ExistingSiteBase {

  use BroadcastTestTrait;

  /**
   * Sets a sending token and the test builder.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->useTokens('lm_sending_test');
    $this->useTestBuilder();
  }

  /**
   * Deletes the stored payloads of the test's messages.
   */
  protected function tearDown(): void {
    $this->deleteBroadcastPayloads();
    parent::tearDown();
  }

  /**
   * Tests that queued messages are sent in one batch and accepted.
   */
  public function testSendsBatch(): void {

    $messages = [
      $this->createMessage(),
      $this->createMessage(['track_opens' => FALSE, 'track_clicks' => TRUE]),
      $this->createMessage(),
    ];
    $message_ids = array_map(static fn ($message) => (int) $message->id(), $messages);
    $lettermint_ids = [
      'lm-1-' . $this->randomMachineName(),
      'lm-2-' . $this->randomMachineName(),
      'lm-3-' . $this->randomMachineName(),
    ];
    $this->useResponses([$this->batchResponse($lettermint_ids)]);

    $this->processItem($message_ids);

    // One request with one item per message, keyed per item only.
    $this->assertCount(1, $this->history);
    $request = $this->history[0]['request'];
    $this->assertStringEndsWith('/send/batch', $request->getUri()->getPath());
    $this->assertFalse($request->hasHeader('Idempotency-Key'));
    $items = $this->requestItems(0);
    $this->assertCount(3, $items);
    foreach ($messages as $index => $message) {
      $item = $items[$index];
      $this->assertSame($message->getIdempotencyKey(), $item['idempotency_key']);
      $this->assertSame('broadcast-test', $item['route']);
      $this->assertSame([$message->getEmail()], $item['to']);
      $this->assertSame('Broadcast Test <broadcast@example.org>', $item['from']);
      $this->assertSame('Broadcast ' . $message->id(), $item['subject']);
      $this->assertSame('<p>Broadcast ' . $message->id() . '</p>', $item['html']);
      $this->assertSame('Broadcast ' . $message->id(), $item['text']);
      $this->assertSame(['message' => $message->uuid()], $item['metadata']);
      $this->assertSame([
        ['name' => 'campaign', 'value' => 'spring_2026'],
        ['name' => 'builder', 'value' => 'test'],
      ], $item['tags']);
    }
    $this->assertSame(['track_opens' => TRUE, 'track_clicks' => FALSE], $items[0]['settings']);
    $this->assertSame(['track_opens' => FALSE, 'track_clicks' => TRUE], $items[1]['settings']);

    // Every message is accepted with its ID, keeps the builder's tag, and no
    // payload is left.
    $request_time = \Drupal::time()->getRequestTime();
    foreach ($messages as $index => $message) {
      $stored_message = $this->reloadMessage($message);
      $this->assertSame(LettermintMessageInterface::STATUS_ACCEPTED, $stored_message->getStatus());
      $this->assertSame($lettermint_ids[$index], $stored_message->getMessageId());
      $accepted_at = (int) $stored_message->get('accepted_at')->value;
      $this->assertSame($request_time, $accepted_at);
      $this->assertSame('test', $stored_message->getTag('builder'));
    }
    $this->assertSame($message_ids, $this->builder->builtIds);
    $payloads = $this->container->get(BroadcastPayloads::class);
    $this->assertSame([], $payloads->getMultiple($this->messageUuids));
  }

  /**
   * Tests that the worker suspends the queue without a sending token.
   */
  public function testNoSendingTokenSuspends(): void {

    $this->useTokens(NULL, 'lm_team_test');
    $this->useResponses([]);
    $message = $this->createMessage();

    try {
      $this->processItem([(int) $message->id()]);
      $this->fail('The worker did not suspend the queue.');
    }
    catch (SuspendQueueException) {
    }

    $this->assertSame([], $this->history);
    $this->assertSame([], $this->builder->builtIds);
    $stored_message = $this->reloadMessage($message);
    $this->assertSame(LettermintMessageInterface::STATUS_QUEUED, $stored_message->getStatus());
    $this->assertSame($message->getIdempotencyKey(), $stored_message->getIdempotencyKey());
    $payloads = $this->container->get(BroadcastPayloads::class);
    $this->assertSame([], $payloads->getMultiple($this->messageUuids));
  }

  /**
   * Tests that settled and anonymized messages are neither built nor sent.
   */
  public function testSkipsSettledAndAnonymized(): void {

    $canceled = $this->createMessage([
      'status' => LettermintMessageInterface::STATUS_CANCELED,
    ]);
    $accepted = $this->createMessage([
      'status' => LettermintMessageInterface::STATUS_ACCEPTED,
      'message_id' => 'lm-earlier-' . $this->randomMachineName(),
    ]);
    $anonymized = $this->createMessage(['email' => NULL]);
    $this->useResponses([]);

    $this->processItem([
      (int) $canceled->id(),
      (int) $accepted->id(),
      (int) $anonymized->id(),
    ]);

    $this->assertSame([], $this->history);
    $this->assertSame([], $this->builder->builtIds);
    $stored_canceled = $this->reloadMessage($canceled);
    $this->assertSame(LettermintMessageInterface::STATUS_CANCELED, $stored_canceled->getStatus());
    $stored_accepted = $this->reloadMessage($accepted);
    $this->assertSame(LettermintMessageInterface::STATUS_ACCEPTED, $stored_accepted->getStatus());
    $stored_anonymized = $this->reloadMessage($anonymized);
    $this->assertSame(LettermintMessageInterface::STATUS_QUEUED, $stored_anonymized->getStatus());
  }

  /**
   * Tests that a failing builder fails only its message.
   */
  public function testBuilderFailureFailsOneMessage(): void {

    $first = $this->createMessage();
    $failing = $this->createMessage();
    $last = $this->createMessage();
    $this->builder->failingIds = [(int) $failing->id()];
    $lettermint_ids = ['lm-1-' . $this->randomMachineName(), 'lm-3-' . $this->randomMachineName()];
    $this->useResponses([$this->batchResponse($lettermint_ids)]);

    $this->processItem([
      (int) $first->id(),
      (int) $failing->id(),
      (int) $last->id(),
    ]);

    $items = $this->requestItems(0);
    $this->assertCount(2, $items);
    $this->assertSame(['message' => $first->uuid()], $items[0]['metadata']);
    $this->assertSame(['message' => $last->uuid()], $items[1]['metadata']);

    $stored_failing = $this->reloadMessage($failing);
    $this->assertSame(LettermintMessageInterface::STATUS_FAILED_TO_SEND, $stored_failing->getStatus());
    $stored_first = $this->reloadMessage($first);
    $this->assertSame(LettermintMessageInterface::STATUS_ACCEPTED, $stored_first->getStatus());
    $this->assertSame($lettermint_ids[0], $stored_first->getMessageId());
    $stored_last = $this->reloadMessage($last);
    $this->assertSame(LettermintMessageInterface::STATUS_ACCEPTED, $stored_last->getStatus());
    $this->assertSame($lettermint_ids[1], $stored_last->getMessageId());
  }

  /**
   * Tests that a message without an idempotency key gets one before sending.
   */
  public function testMissingKeyIsSet(): void {

    $message = $this->createMessage(['idempotency_key' => NULL]);
    $this->assertNull($message->getIdempotencyKey());
    $this->useResponses([$this->batchResponse(['lm-' . $this->randomMachineName()])]);

    $this->processItem([(int) $message->id()]);

    $key = 'message-' . $message->uuid();
    $this->assertSame($key, $this->requestItems(0)[0]['idempotency_key']);
    $stored_message = $this->reloadMessage($message);
    $this->assertSame($key, $stored_message->getIdempotencyKey());
  }

}
