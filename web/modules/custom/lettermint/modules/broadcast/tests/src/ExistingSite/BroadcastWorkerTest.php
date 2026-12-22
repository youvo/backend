<?php

namespace Drupal\Tests\lettermint_broadcast\ExistingSite;

use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_broadcast\Plugin\QueueWorker\BroadcastWorker;
use Drupal\lettermint_broadcast\Service\BroadcastPayloads;
use Drupal\lettermint_broadcast\Service\LocalTestMailerInterface;
use Drupal\Tests\lettermint_broadcast\Traits\BroadcastTestTrait;
use Lettermint\Exceptions\ValidationException;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests that the broadcast worker sends a batch and settles its messages.
 */
#[Group('lettermint_broadcast')]
class BroadcastWorkerTest extends ExistingSiteBase {

  use BroadcastTestTrait;

  /**
   * Sets a sending token, the test builder, the queue double and a log.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->useTokens('lm_sending_test');
    $this->useTestBuilder();
    $this->useRecordingQueue();
    $this->captureLogs();
  }

  /**
   * Replaces the local test mailer with one that records the messages.
   */
  protected function useRecordingMailer(): object {
    $mailer = new class() implements LocalTestMailerInterface {

      /**
       * The sent messages.
       *
       * @var array<int, array{from: string, to: string[], subject: string, html: string, text: string|null}>
       */
      public array $sent = [];

      /**
       * Records the message.
       */
      public function send(string $from, array $to, string $subject, string $html, ?string $text): void {
        $this->sent[] = compact('from', 'to', 'subject', 'html', 'text');
      }

    };
    $this->container->set('lettermint_broadcast.local_test_mailer', $mailer);
    return $mailer;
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
    $headers = [
      'List-Unsubscribe' => '<https://example.org/unsubscribe?a=1&b=2>',
      'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
    ];
    $this->builder->headers[$message_ids[0]] = $headers;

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
    // The builder's headers go as an object; without any, the key is left out.
    $this->assertSame($headers, $items[0]['headers']);
    $this->assertArrayNotHasKey('headers', $items[1]);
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
    $this->assertSame([], $this->storedPayloads());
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
    $this->assertSame([], $this->storedPayloads());
  }

  /**
   * Tests that a site that delivers tests locally sends them itself.
   *
   * The messages are built and accepted as for Lettermint, without an ID.
   */
  public function testLocalTestDelivery(): void {

    $this->useLocalTestDelivery();
    $this->useResponses([]);
    $mailer = $this->useRecordingMailer();
    $messages = [
      $this->createMessage(['test' => TRUE]),
      $this->createMessage(['test' => TRUE]),
    ];
    $message_ids = array_map(static fn ($message) => (int) $message->id(), $messages);

    $this->processItem($message_ids);

    $this->assertSame([], $this->history);
    $this->assertCount(2, $mailer->sent);
    foreach ($messages as $index => $message) {
      $sent = $mailer->sent[$index];
      $this->assertSame([$message->getEmail()], $sent['to']);
      $this->assertSame('Broadcast Test <broadcast@example.org>', $sent['from']);
      $this->assertSame('Broadcast ' . $message->id(), $sent['subject']);
      $this->assertSame('<p>Broadcast ' . $message->id() . '</p>', $sent['html']);
      $stored_message = $this->reloadMessage($message);
      $this->assertSame(LettermintMessageInterface::STATUS_ACCEPTED, $stored_message->getStatus());
      $this->assertNull($stored_message->getMessageId());
    }
    $this->assertSame([], $this->storedPayloads());
  }

  /**
   * Tests that real messages wait on a site that delivers tests locally.
   */
  public function testLocalTestDeliveryDelaysRealMessages(): void {

    $this->useLocalTestDelivery();
    $this->useResponses([]);
    $mailer = $this->useRecordingMailer();
    $test_message = $this->createMessage(['test' => TRUE]);
    $real_message = $this->createMessage();

    try {
      $this->processItem([(int) $test_message->id(), (int) $real_message->id()]);
      $this->fail('The worker did not delay the item.');
    }
    catch (DelayedRequeueException) {
    }

    $this->assertSame([], $mailer->sent);
    $this->assertSame([], $this->builder->builtIds);
    foreach ([$test_message, $real_message] as $message) {
      $stored_message = $this->reloadMessage($message);
      $this->assertSame(LettermintMessageInterface::STATUS_QUEUED, $stored_message->getStatus());
    }
  }

  /**
   * Tests that settled and anonymized messages are not sent.
   *
   * An anonymized message that was still queued is canceled.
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
    $this->assertSame(LettermintMessageInterface::STATUS_CANCELED, $stored_anonymized->getStatus());
  }

  /**
   * Tests that a cancel while the message is built is not undone.
   *
   * The sender cancels with a database update, which the worker's loaded
   * copy doesn't see.
   */
  public function testCancelDuringBuildIsKept(): void {

    $message = $this->createMessage();
    $this->builder->onBuild = $this->cancelStep($message);
    $this->useResponses([]);

    $this->processItem([(int) $message->id()]);

    $this->assertSame([], $this->history);
    $stored_message = $this->reloadMessage($message);
    $this->assertSame(LettermintMessageInterface::STATUS_CANCELED, $stored_message->getStatus());
    $this->assertNull($stored_message->getAttemptedAt());
    $this->assertSame([], $this->storedPayloads());
  }

  /**
   * Tests that an account deletion while the message is built is not undone.
   *
   * The message loses its user and address in the database; it is canceled
   * instead of sent, and the address is not stored again.
   */
  public function testAnonymizationDuringBuildIsKept(): void {

    $user = $this->createUser();
    $message = $this->createMessage(['user' => $user->id()]);
    $this->builder->onBuild = $this->anonymizeStep($message);
    $this->useResponses([]);

    $this->processItem([(int) $message->id()]);

    $this->assertSame([], $this->history);
    $stored_message = $this->reloadMessage($message);
    $this->assertSame(LettermintMessageInterface::STATUS_CANCELED, $stored_message->getStatus());
    $this->assertNull($stored_message->getEmail());
    $this->assertNull($stored_message->getUserId());
    $this->assertSame([], $this->storedPayloads());
  }

  /**
   * Tests that a message canceled after it was built is not sent.
   *
   * The first message is built and stored, then canceled while the second
   * one is built: only the attempt mark before the request can stop it.
   */
  public function testCancelAfterBuildIsKept(): void {

    $canceled = $this->createMessage();
    $sent = $this->createMessage();
    $cancel = $this->cancelStep($canceled);
    $sent_id = (int) $sent->id();
    $this->builder->onBuild = static function (LettermintMessageInterface $message) use ($cancel, $sent_id): void {
      if ((int) $message->id() === $sent_id) {
        $cancel();
      }
    };
    $lettermint_id = 'lm-2-' . $this->randomMachineName();
    $this->useResponses([$this->batchResponse([$lettermint_id])]);

    $this->processItem([(int) $canceled->id(), $sent_id]);

    $this->assertCount(1, $this->history);
    $items = $this->requestItems(0);
    $this->assertCount(1, $items);
    $this->assertSame(['message' => $sent->uuid()], $items[0]['metadata']);
    $stored_canceled = $this->reloadMessage($canceled);
    $this->assertSame(LettermintMessageInterface::STATUS_CANCELED, $stored_canceled->getStatus());
    $this->assertNull($stored_canceled->getAttemptedAt());
    $stored_sent = $this->reloadMessage($sent);
    $this->assertSame(LettermintMessageInterface::STATUS_ACCEPTED, $stored_sent->getStatus());
    $this->assertNotNull($stored_sent->getAttemptedAt());
    $this->assertSame([], $this->storedPayloads());
  }

  /**
   * Tests that messages another runner just attempted are left to it.
   *
   * The payload stays for the other runner's retry, and the item stays queued
   * in case that runner fails.
   */
  public function testMessageOfOtherRunnerIsKept(): void {

    $first = $this->createMessage();
    $second = $this->createMessage();
    $attempted_at = \Drupal::time()->getRequestTime() - 5;
    $attempt = $this->updateStep($first, ['attempted_at' => $attempted_at]);
    $second_id = (int) $second->id();
    $this->builder->onBuild = static function (LettermintMessageInterface $message) use ($attempt, $second_id): void {
      if ((int) $message->id() === $second_id) {
        $attempt();
      }
    };
    $this->useResponses([]);

    try {
      $this->processItem([(int) $first->id(), $second_id]);
      $this->fail('The worker did not delay the item.');
    }
    catch (DelayedRequeueException $e) {
      $this->assertSame(BroadcastWorker::OTHER_RUNNER_DELAY, $e->getDelay());
    }

    $this->assertSame([], $this->history);
    $stored_first = $this->reloadMessage($first);
    $this->assertSame(LettermintMessageInterface::STATUS_QUEUED, $stored_first->getStatus());
    $this->assertSame($attempted_at, $stored_first->getAttemptedAt());
    // The second one was not sent, so a cancel still reaches it.
    $this->assertNull($this->reloadMessage($second)->getAttemptedAt());
    $this->assertEqualsCanonicalizing([$first->uuid(), $second->uuid()], array_keys($this->storedPayloads()));
  }

  /**
   * Tests that a message with a Lettermint message ID ends as accepted.
   *
   * Its created event was processed while it was queued, so the ID proves
   * that Lettermint accepted it, whatever the retries tell.
   */
  public function testReportedMessageIsAccepted(): void {

    $request_time = \Drupal::time()->getRequestTime();
    $given_up = $this->createMessage([
      'attempted_at' => $request_time - 23 * 3600 - 1,
      'message_id' => 'lm-1-' . $this->randomMachineName(),
    ]);
    $this->storePayload($given_up);
    $without_payload = $this->createMessage([
      'attempted_at' => $request_time - 60,
      'message_id' => 'lm-2-' . $this->randomMachineName(),
    ]);
    $this->useResponses([$this->timeoutResponse()]);

    $this->processItem([(int) $given_up->id(), (int) $without_payload->id()], ['attempt' => 4]);

    $this->assertCount(1, $this->history);
    foreach ([$given_up, $without_payload] as $message) {
      $stored_message = $this->reloadMessage($message);
      $this->assertSame(LettermintMessageInterface::STATUS_ACCEPTED, $stored_message->getStatus());
      $this->assertSame($message->getMessageId(), $stored_message->getMessageId());
      $this->assertFalse($stored_message->get('accepted_at')->isEmpty());
    }
    $this->assertSame([], $this->requeuedItems);
    $this->assertSame([], $this->storedPayloads());
  }

  /**
   * Tests that a message anonymized after it was built is not sent.
   *
   * The first message is built and stored, then loses its user and address
   * while the second one is built: it is canceled and its payload, which
   * holds the address, is deleted.
   */
  public function testAnonymizationAfterBuildIsKept(): void {

    $user = $this->createUser();
    $anonymized = $this->createMessage(['user' => $user->id()]);
    $sent = $this->createMessage();
    $anonymize = $this->anonymizeStep($anonymized);
    $sent_id = (int) $sent->id();
    $this->builder->onBuild = static function (LettermintMessageInterface $message) use ($anonymize, $sent_id): void {
      if ((int) $message->id() === $sent_id) {
        $anonymize();
      }
    };
    $lettermint_id = 'lm-2-' . $this->randomMachineName();
    $this->useResponses([$this->batchResponse([$lettermint_id])]);

    $this->processItem([(int) $anonymized->id(), $sent_id]);

    $this->assertCount(1, $this->history);
    $items = $this->requestItems(0);
    $this->assertCount(1, $items);
    $this->assertSame(['message' => $sent->uuid()], $items[0]['metadata']);
    $stored_anonymized = $this->reloadMessage($anonymized);
    $this->assertSame(LettermintMessageInterface::STATUS_CANCELED, $stored_anonymized->getStatus());
    $this->assertNull($stored_anonymized->getAttemptedAt());
    $this->assertNull($stored_anonymized->getEmail());
    $this->assertSame([], $this->storedPayloads());
  }

  /**
   * Tests that an account deletion during the request is not undone.
   *
   * The message is attempted already, so it is settled, but without its
   * user and address.
   */
  public function testAnonymizationDuringSendIsKept(): void {

    $user = $this->createUser();
    $message = $this->createMessage(['user' => $user->id()]);
    $lettermint_id = 'lm-1-' . $this->randomMachineName();
    $anonymize = $this->anonymizeStep($message);
    $response = $this->batchResponse([$lettermint_id]);
    $this->useResponses([
      static function () use ($anonymize, $response) {
        $anonymize();
        return $response;
      },
    ]);

    $this->processItem([(int) $message->id()]);

    $this->assertCount(1, $this->history);
    $stored_message = $this->reloadMessage($message);
    $this->assertSame(LettermintMessageInterface::STATUS_ACCEPTED, $stored_message->getStatus());
    $this->assertSame($lettermint_id, $stored_message->getMessageId());
    $this->assertNull($stored_message->getEmail());
    $this->assertNull($stored_message->getUserId());
    $this->assertSame([], $this->storedPayloads());
  }

  /**
   * Tests that a failing builder, also by a bad tag, fails only its message.
   */
  public function testBuilderFailureFailsOneMessage(): void {

    $first = $this->createMessage();
    $failing = $this->createMessage();
    $bad_tag = $this->createMessage();
    $last = $this->createMessage();
    $this->builder->failingIds = [(int) $failing->id()];
    $this->builder->invalidTagIds = [(int) $bad_tag->id()];
    $lettermint_ids = ['lm-1-' . $this->randomMachineName(), 'lm-4-' . $this->randomMachineName()];
    $this->useResponses([$this->batchResponse($lettermint_ids)]);

    $this->processItem([
      (int) $first->id(),
      (int) $failing->id(),
      (int) $bad_tag->id(),
      (int) $last->id(),
    ]);

    $items = $this->requestItems(0);
    $this->assertCount(2, $items);
    $this->assertSame(['message' => $first->uuid()], $items[0]['metadata']);
    $this->assertSame(['message' => $last->uuid()], $items[1]['metadata']);

    foreach ([$failing, $bad_tag] as $message) {
      $stored_message = $this->reloadMessage($message);
      $this->assertSame(LettermintMessageInterface::STATUS_FAILED_TO_SEND, $stored_message->getStatus());
    }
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

  /**
   * Tests that a retry after a timeout resends the stored payloads.
   */
  public function testTimeoutRetriesStoredPayload(): void {

    $messages = [$this->createMessage(), $this->createMessage()];
    $message_ids = array_map(static fn ($message) => (int) $message->id(), $messages);
    $lettermint_ids = ['lm-1-' . $this->randomMachineName(), 'lm-2-' . $this->randomMachineName()];
    $this->useResponses([
      $this->timeoutResponse(),
      $this->batchResponse($lettermint_ids),
    ]);

    $this->processItem($message_ids);

    // The messages stay queued, and a new item retries them in a minute.
    $request_time = \Drupal::time()->getRequestTime();
    $this->assertSame([
      [
        'messages' => $message_ids,
        'builder' => 'test_builder',
        'attempt' => 1,
        'not_before' => $request_time + 60,
      ],
    ], $this->requeuedItems);
    foreach ($messages as $message) {
      $stored_message = $this->reloadMessage($message);
      $this->assertSame(LettermintMessageInterface::STATUS_QUEUED, $stored_message->getStatus());
      $this->assertSame($request_time, $stored_message->getAttemptedAt());
    }

    // The retry sends the same body without building again.
    $retry = $this->requeuedItems[0];
    $this->processItem($retry['messages'], ['not_before' => $request_time - 1] + $retry);

    $this->assertCount(2, $this->history);
    $first_body = (string) $this->history[0]['request']->getBody();
    $second_body = (string) $this->history[1]['request']->getBody();
    $this->assertSame($first_body, $second_body);
    $this->assertSame($message_ids, $this->builder->builtIds);
    foreach ($messages as $index => $message) {
      $stored_message = $this->reloadMessage($message);
      $this->assertSame(LettermintMessageInterface::STATUS_ACCEPTED, $stored_message->getStatus());
      $this->assertSame($lettermint_ids[$index], $stored_message->getMessageId());
    }
    $this->assertCount(1, $this->requeuedItems);
    $this->assertSame([], $this->storedPayloads());
  }

  /**
   * Tests that retries wait 1, 5, 15 and then 60 minutes.
   */
  public function testBackoff(): void {

    $message = $this->createMessage();
    $this->storePayload($message);
    $this->useResponses(array_fill(0, 5, $this->timeoutResponse()));
    $request_time = \Drupal::time()->getRequestTime();

    $delays = [0 => 1, 1 => 5, 2 => 15, 3 => 60, 4 => 60];
    foreach ($delays as $attempt => $minutes) {
      $this->processItem([(int) $message->id()], ['attempt' => $attempt]);
      $retry = $this->requeuedItems[$attempt];
      $this->assertSame($attempt + 1, $retry['attempt']);
      $this->assertSame($request_time + $minutes * 60, $retry['not_before']);
    }

    $this->assertCount(5, $this->history);
    $this->assertSame([], $this->builder->builtIds);
    $stored_message = $this->reloadMessage($message);
    $this->assertSame(LettermintMessageInterface::STATUS_QUEUED, $stored_message->getStatus());
  }

  /**
   * Tests that a timeout a day after a message's first attempt gives it up.
   */
  public function testUnknownAfterOneDay(): void {

    $request_time = \Drupal::time()->getRequestTime();
    $old_messages = [
      $this->createMessage(['attempted_at' => $request_time - 23 * 3600 - 1]),
      $this->createMessage(['attempted_at' => $request_time - 23 * 3600 - 1]),
    ];
    $recent = $this->createMessage(['attempted_at' => $request_time - 60]);
    foreach ([...$old_messages, $recent] as $message) {
      $this->storePayload($message);
    }
    $this->useResponses([$this->timeoutResponse()]);

    $this->processItem([
      (int) $old_messages[0]->id(),
      (int) $old_messages[1]->id(),
      (int) $recent->id(),
    ], ['attempt' => 4]);

    $this->assertCount(1, $this->history);
    foreach ($old_messages as $message) {
      $stored_message = $this->reloadMessage($message);
      $this->assertSame(LettermintMessageInterface::STATUS_OUTCOME_UNKNOWN, $stored_message->getStatus());
    }
    $stored_recent = $this->reloadMessage($recent);
    $this->assertSame(LettermintMessageInterface::STATUS_QUEUED, $stored_recent->getStatus());
    $this->assertSame([
      [
        'messages' => [(int) $recent->id()],
        'builder' => 'test_builder',
        'attempt' => 5,
        'not_before' => $request_time + 3600,
      ],
    ], $this->requeuedItems);
    $this->assertSame([$recent->uuid()], array_keys($this->storedPayloads()));
  }

  /**
   * Tests that a 422 accepts the listed, fails the next and requeues the rest.
   */
  public function testPartialAcceptance(): void {

    $accepted = $this->createMessage();
    $failed = $this->createMessage();
    $rest = $this->createMessage();
    foreach ([$accepted, $failed, $rest] as $message) {
      $this->storePayload($message);
    }
    $lettermint_id = 'lm-1-' . $this->randomMachineName();
    $this->useResponses([
      $this->errorResponse(422, 'The second email is invalid.', [
        'accepted' => [['index' => 0, 'message_id' => $lettermint_id]],
      ]),
    ]);

    $this->processItem([
      (int) $accepted->id(),
      (int) $failed->id(),
      (int) $rest->id(),
    ], ['attempt' => 2]);

    $this->assertCount(1, $this->history);
    $stored_accepted = $this->reloadMessage($accepted);
    $this->assertSame(LettermintMessageInterface::STATUS_ACCEPTED, $stored_accepted->getStatus());
    $this->assertSame($lettermint_id, $stored_accepted->getMessageId());
    $stored_failed = $this->reloadMessage($failed);
    $this->assertSame(LettermintMessageInterface::STATUS_FAILED_TO_SEND, $stored_failed->getStatus());
    $stored_rest = $this->reloadMessage($rest);
    $this->assertSame(LettermintMessageInterface::STATUS_QUEUED, $stored_rest->getStatus());
    $this->assertSame([
      [
        'messages' => [(int) $rest->id()],
        'builder' => 'test_builder',
        'attempt' => 2,
        'not_before' => 0,
      ],
    ], $this->requeuedItems);
    $this->assertSame([$rest->uuid()], array_keys($this->storedPayloads()));
  }

  /**
   * Tests that an API error naming no message fails the rest of the batch.
   *
   * The queue moves on: nothing is suspended or queued again.
   */
  public function testOtherApiErrorFailsBatch(): void {

    $accepted = $this->createMessage();
    $unsent = $this->createMessage();
    $lettermint_id = 'lm-1-' . $this->randomMachineName();
    $this->useResponses([
      $this->errorResponse(413, 'Payload too large.', [
        'accepted' => [['index' => 0, 'message_id' => $lettermint_id]],
      ]),
    ]);

    $this->processItem([(int) $accepted->id(), (int) $unsent->id()]);

    $this->assertCount(1, $this->history);
    $stored_accepted = $this->reloadMessage($accepted);
    $this->assertSame(LettermintMessageInterface::STATUS_ACCEPTED, $stored_accepted->getStatus());
    $this->assertSame($lettermint_id, $stored_accepted->getMessageId());
    $stored_unsent = $this->reloadMessage($unsent);
    $this->assertSame(LettermintMessageInterface::STATUS_FAILED_TO_SEND, $stored_unsent->getStatus());
    $this->assertSame([], $this->requeuedItems);
    $this->assertSame([], $this->storedPayloads());
    $this->assertStringContainsString('HTTP 413', implode("\n", $this->loggedErrors()));
  }

  /**
   * Tests that a refused token suspends the queue and keeps messages unsent.
   *
   * A 401 proves that Lettermint accepted nothing, so the attempt doesn't
   * count: once the payload expired, the message is built again and sent
   * instead of becoming outcome_unknown. An earlier attempt keeps its time.
   */
  public function testRefusedTokenKeepsMessagesRetryable(): void {

    $request_time = \Drupal::time()->getRequestTime();
    $fresh = $this->createMessage();
    $retried = $this->createMessage(['attempted_at' => $request_time - 600]);
    $this->storePayload($retried);
    $lettermint_id = 'lm-1-' . $this->randomMachineName();
    $this->useResponses([
      $this->errorResponse(401, 'Invalid token.'),
      $this->batchResponse([$lettermint_id]),
    ]);

    try {
      $this->processItem([(int) $fresh->id(), (int) $retried->id()], ['attempt' => 1]);
      $this->fail('The worker did not suspend the queue.');
    }
    catch (SuspendQueueException) {
    }

    $stored_fresh = $this->reloadMessage($fresh);
    $this->assertSame(LettermintMessageInterface::STATUS_QUEUED, $stored_fresh->getStatus());
    $this->assertNull($stored_fresh->getAttemptedAt());
    $stored_retried = $this->reloadMessage($retried);
    $this->assertSame($request_time - 600, $stored_retried->getAttemptedAt());
    $this->assertSame([], $this->requeuedItems);
    $this->assertStringContainsString('HTTP 401', implode("\n", $this->loggedErrors()));

    // The payload expires during a long outage; the message is built again.
    $this->container
      ->get(BroadcastPayloads::class)
      ->delete([$fresh->uuid()]);
    $this->processItem([(int) $fresh->id()]);

    $this->assertCount(2, $this->history);
    $this->assertSame([(int) $fresh->id(), (int) $fresh->id()], $this->builder->builtIds);
    $stored_fresh = $this->reloadMessage($fresh);
    $this->assertSame(LettermintMessageInterface::STATUS_ACCEPTED, $stored_fresh->getStatus());
    $this->assertSame($lettermint_id, $stored_fresh->getMessageId());
  }

  /**
   * Tests that an API error echoing the recipient logs none of it.
   */
  public function testErrorLogHasNoRecipient(): void {

    $message = $this->createMessage();
    $email = $message->getEmail();
    $this->assertNotNull($email);
    $this->useResponses([
      $this->errorResponse(422, 'Recipient rejected: ' . $email, ['accepted' => []]),
    ]);

    $this->processItem([(int) $message->id()]);

    $stored_message = $this->reloadMessage($message);
    $this->assertSame(LettermintMessageInterface::STATUS_FAILED_TO_SEND, $stored_message->getStatus());
    $this->assertStringContainsString(ValidationException::class, implode("\n", $this->loggedErrors()));
    $logged = var_export($this->logRecords, TRUE);
    $this->assertStringNotContainsStringIgnoringCase($email, $logged);
    $this->assertStringNotContainsStringIgnoringCase('Recipient rejected', $logged);
  }

  /**
   * Tests that a skipped message loses its stored payload.
   */
  public function testSkippedMessageLosesPayload(): void {

    $canceled = $this->createMessage([
      'status' => LettermintMessageInterface::STATUS_CANCELED,
    ]);
    $this->storePayload($canceled);
    $this->useResponses([]);

    $this->processItem([(int) $canceled->id()]);

    $this->assertSame([], $this->history);
    $this->assertSame([], $this->storedPayloads());
  }

  /**
   * Tests that a message without a payload after an attempt is not built.
   */
  public function testMissingPayloadAfterAttemptIsUnknown(): void {

    $request_time = \Drupal::time()->getRequestTime();
    $message = $this->createMessage(['attempted_at' => $request_time - 60]);
    $this->useResponses([]);

    $this->processItem([(int) $message->id()], ['attempt' => 1]);

    $this->assertSame([], $this->history);
    $this->assertSame([], $this->builder->builtIds);
    $stored_message = $this->reloadMessage($message);
    $this->assertSame(LettermintMessageInterface::STATUS_OUTCOME_UNKNOWN, $stored_message->getStatus());
    $unknown_at = (int) $stored_message->get('outcome_unknown_at')->value;
    $this->assertSame($request_time, $unknown_at);
    $this->assertSame([], $this->requeuedItems);
    $errors = implode("\n", $this->loggedErrors());
    $this->assertStringContainsString('no stored payload', $errors);
    $this->assertStringContainsString((string) $message->id(), $errors);
  }

  /**
   * Tests that a rate limit settles the listed accepted and delays the item.
   */
  public function testRateLimitDelays(): void {

    $accepted = $this->createMessage();
    $waiting = $this->createMessage();
    $lettermint_id = 'lm-1-' . $this->randomMachineName();
    $this->useResponses([
      $this->errorResponse(429, 'Too many requests.', [
        'accepted' => [['index' => 0, 'message_id' => $lettermint_id]],
      ], ['Retry-After' => '30']),
    ]);

    try {
      $this->processItem([(int) $accepted->id(), (int) $waiting->id()]);
      $this->fail('The worker did not delay the item.');
    }
    catch (DelayedRequeueException $e) {
      $this->assertSame(30, $e->getDelay());
    }

    $this->assertCount(1, $this->history);
    $stored_accepted = $this->reloadMessage($accepted);
    $this->assertSame(LettermintMessageInterface::STATUS_ACCEPTED, $stored_accepted->getStatus());
    $this->assertSame($lettermint_id, $stored_accepted->getMessageId());
    $stored_waiting = $this->reloadMessage($waiting);
    $this->assertSame(LettermintMessageInterface::STATUS_QUEUED, $stored_waiting->getStatus());
    $this->assertSame([$waiting->uuid()], array_keys($this->storedPayloads()));
    $this->assertSame([], $this->requeuedItems);
  }

  /**
   * Tests that an item is delayed until its not_before time.
   */
  public function testNotBeforeDelays(): void {

    $message = $this->createMessage();
    $this->useResponses([]);
    $request_time = \Drupal::time()->getRequestTime();

    try {
      $this->processItem([(int) $message->id()], ['not_before' => $request_time + 120]);
      $this->fail('The worker did not delay the item.');
    }
    catch (DelayedRequeueException $e) {
      $this->assertSame(120, $e->getDelay());
    }

    $this->assertSame([], $this->history);
    $this->assertSame([], $this->builder->builtIds);
  }

  /**
   * Tests that an unexpected failure is logged and thrown without its message.
   */
  public function testUnexpectedFailureIsSanitized(): void {

    $message = $this->createMessage();
    $email = $message->getEmail();
    $this->assertNotNull($email);
    $failure = new \RuntimeException('SQLSTATE[22001]: Data too long, values: ' . $email);
    $payloads = $this->createMock(BroadcastPayloads::class);
    $payloads->method('getMultiple')->willReturn([]);
    $payloads->method('set')->willThrowException($failure);
    $this->container->set('lettermint_broadcast.payloads', $payloads);
    $this->useResponses([]);

    try {
      $this->processItem([(int) $message->id()]);
      $this->fail('The worker did not throw.');
    }
    catch (\RuntimeException $e) {
      $this->assertNotSame($failure, $e);
      $this->assertNull($e->getPrevious());
      $this->assertStringNotContainsStringIgnoringCase($email, $e->getMessage());
    }

    $this->assertSame([], $this->history);
    $this->assertStringContainsString(\RuntimeException::class, implode("\n", $this->loggedErrors()));
    $logged = var_export($this->logRecords, TRUE);
    $this->assertStringNotContainsStringIgnoringCase($email, $logged);
    $this->assertStringNotContainsString('SQLSTATE', $logged);
  }

  /**
   * Builds a step that cancels a message in the database.
   *
   * It updates the row and resets the entity cache as the campaign sender
   * does, without touching the worker's loaded copy.
   */
  protected function cancelStep(LettermintMessageInterface $message): \Closure {
    return $this->updateStep($message, [
      'status' => LettermintMessageInterface::STATUS_CANCELED,
    ]);
  }

  /**
   * Builds a step that removes a message's user and address in the database.
   *
   * It updates the row and resets the entity cache as PrivacyCleanup does on
   * an account deletion, without touching the worker's loaded copy.
   */
  protected function anonymizeStep(LettermintMessageInterface $message): \Closure {
    return $this->updateStep($message, ['user' => NULL, 'email' => NULL]);
  }

  /**
   * Builds a step that updates a message's row and resets its entity cache.
   *
   * @param \Drupal\lettermint\Entity\LettermintMessageInterface $message
   *   The message.
   * @param array<string, mixed> $fields
   *   The new values of the columns.
   */
  protected function updateStep(LettermintMessageInterface $message, array $fields): \Closure {
    $database = $this->container->get('database');
    $storage = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_message');
    $message_id = $message->id();
    return static function () use ($database, $storage, $message_id, $fields): void {
      $database->update('lettermint_message')
        ->fields($fields)
        ->condition('id', $message_id)
        ->execute();
      $storage->resetCache([$message_id]);
    };
  }

}
