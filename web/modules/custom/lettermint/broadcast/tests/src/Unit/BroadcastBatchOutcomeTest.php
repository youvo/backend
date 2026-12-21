<?php

namespace Drupal\Tests\lettermint_broadcast\Unit;

use Drupal\lettermint_broadcast\BroadcastBatchOutcome;
use Drupal\Tests\UnitTestCase;
use Lettermint\Exceptions\ApiException;
use Lettermint\Exceptions\AuthenticationException;
use Lettermint\Exceptions\ConflictException;
use Lettermint\Exceptions\ConnectionException;
use Lettermint\Exceptions\LettermintException;
use Lettermint\Exceptions\LettermintValidationException;
use Lettermint\Exceptions\NotFoundException;
use Lettermint\Exceptions\PermissionException;
use Lettermint\Exceptions\RateLimitException;
use Lettermint\Exceptions\RedirectException;
use Lettermint\Exceptions\ServerException;
use Lettermint\Exceptions\TimeoutException;
use Lettermint\Exceptions\UnexpectedResponseException;
use Lettermint\Exceptions\ValidationException;
use Lettermint\Types\SendMailResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests what the result of a batch request proves about each email.
 */
#[CoversClass(BroadcastBatchOutcome::class)]
#[Group('lettermint_broadcast')]
class BroadcastBatchOutcomeTest extends UnitTestCase {

  /**
   * The idempotency keys of the three emails of the test batch.
   */
  const array KEYS = ['key-zero', 'key-one', 'key-two'];

  /**
   * Tests that a success accepts every email with its message ID.
   */
  public function testResponses(): void {
    $outcome = BroadcastBatchOutcome::fromResponses([
      new SendMailResponse(['message_id' => 'lm-0', 'status' => 'pending']),
      new SendMailResponse(['message_id' => 'lm-1', 'status' => 'pending']),
    ]);
    $this->assertSame([0 => 'lm-0', 1 => 'lm-1'], $outcome->accepted);
    $this->assertSame([], $outcome->failed);
    $this->assertSame([], $outcome->unknown);
    $this->assertNull($outcome->queueAction);
    $this->assertNull($outcome->exception);
  }

  /**
   * Tests how an SDK exception maps to groups and a queue action.
   *
   * @param \Lettermint\Exceptions\LettermintException $e
   *   The exception of the request.
   * @param array<int, string|null> $accepted
   *   The expected accepted emails.
   * @param int[] $failed
   *   The expected failed emails.
   * @param int[] $unknown
   *   The expected unknown emails.
   * @param string|null $queue_action
   *   The expected queue action.
   * @param int $delay
   *   The expected delay in seconds.
   */
  #[DataProvider('exceptions')]
  public function testException(LettermintException $e, array $accepted, array $failed, array $unknown, ?string $queue_action, int $delay = 0): void {
    $outcome = BroadcastBatchOutcome::fromException($e, static::KEYS);
    $this->assertSame($accepted, $outcome->accepted);
    $this->assertSame($failed, $outcome->failed);
    $this->assertSame($unknown, $outcome->unknown);
    $this->assertSame($queue_action, $outcome->queueAction);
    $this->assertSame($delay, $outcome->delay);
    $this->assertSame($e, $outcome->exception);
  }

  /**
   * Provides SDK exceptions with their expected outcomes.
   */
  public static function exceptions(): array {
    $accepted_first = ['accepted' => [['index' => 0, 'message_id' => 'lm-0']]];
    return [
      '429 with Retry-After' => [
        new RateLimitException(429, 'Too many requests.', retryAfter: 30),
        [], [], [], BroadcastBatchOutcome::QUEUE_DELAY, 30,
      ],
      '429 without Retry-After' => [
        new RateLimitException(429, 'Too many requests.'),
        [], [], [], BroadcastBatchOutcome::QUEUE_DELAY, 60,
      ],
      '429 with accepted' => [
        new RateLimitException(429, 'Too many requests.', NULL, $accepted_first),
        [0 => 'lm-0'], [], [], BroadcastBatchOutcome::QUEUE_DELAY, 60,
      ],
      'timeout' => [new TimeoutException(30.0), [], [], [], BroadcastBatchOutcome::QUEUE_BACKOFF],
      'connection' => [new ConnectionException('Reset.'), [], [], [], BroadcastBatchOutcome::QUEUE_BACKOFF],
      '5xx' => [new ServerException(503, 'Unavailable.'), [], [], [], BroadcastBatchOutcome::QUEUE_BACKOFF],
      '5xx with accepted' => [
        new ServerException(503, 'Unavailable.', NULL, $accepted_first),
        [0 => 'lm-0'], [], [], BroadcastBatchOutcome::QUEUE_BACKOFF,
      ],
      'unexpected response' => [
        new UnexpectedResponseException('Not JSON.', 202, '<html>'),
        [], [], [], BroadcastBatchOutcome::QUEUE_BACKOFF,
      ],
      'redirect' => [new RedirectException(302), [], [], [], BroadcastBatchOutcome::QUEUE_BACKOFF],
      '422 with accepted' => [
        new ValidationException(422, 'Invalid.', 'VALIDATION_ERROR', $accepted_first),
        [0 => 'lm-0'], [1], [], BroadcastBatchOutcome::QUEUE_REQUEUE,
      ],
      '422 with an empty accepted list' => [
        new ValidationException(422, 'Invalid.', 'VALIDATION_ERROR', ['accepted' => []]),
        [], [0], [], BroadcastBatchOutcome::QUEUE_REQUEUE,
      ],
      '422 with field errors' => [
        new ValidationException(422, 'Invalid.', 'VALIDATION_ERROR', [
          'accepted' => [['index' => 1, 'message_id' => 'lm-1']],
        ], NULL, [
          'messages.0.to' => ['The address is invalid.'],
          'messages.2' => ['The email is invalid.'],
          'messages.2.subject' => ['The subject is missing.'],
          'messages.7.to' => ['Out of the batch.'],
          'tags' => ['Not an email field.'],
        ]),
        [1 => 'lm-1'], [0, 2], [], BroadcastBatchOutcome::QUEUE_REQUEUE,
      ],
      '422 with top-level field errors' => [
        new ValidationException(422, 'Invalid.', 'VALIDATION_ERROR', NULL, NULL, [
          '0.to.0' => ['The address is invalid.'],
          '2.subject' => ['The subject is missing.'],
        ]),
        [], [0, 2], [], BroadcastBatchOutcome::QUEUE_REQUEUE,
      ],
      '422 naming no email' => [
        new ValidationException(422, 'Invalid.', 'VALIDATION_ERROR', NULL, NULL, ['from' => ['Unverified domain.']]),
        [], [0, 1, 2], [], BroadcastBatchOutcome::QUEUE_REQUEUE,
      ],
      '422 with a route field error' => [
        new ValidationException(422, 'Invalid.', 'VALIDATION_ERROR', NULL, NULL, ['route' => ['Unknown.']]),
        [], [], [], BroadcastBatchOutcome::QUEUE_SUSPEND,
      ],
      '422 with route errors per email' => [
        new ValidationException(422, 'Invalid.', 'VALIDATION_ERROR', $accepted_first, NULL, [
          '1.route' => ['The selected route is invalid.'],
          'messages.2.route' => ['The selected route is invalid.'],
        ]),
        [0 => 'lm-0'], [], [], BroadcastBatchOutcome::QUEUE_SUSPEND,
      ],
      '422 with a route error code' => [
        new ValidationException(422, 'Invalid.', 'ROUTE_NOT_FOUND'),
        [], [], [], BroadcastBatchOutcome::QUEUE_SUSPEND,
      ],
      '422 with a route message' => [
        new ValidationException(422, 'The Route "digest" does not exist.', 'VALIDATION_ERROR'),
        [], [], [], BroadcastBatchOutcome::QUEUE_SUSPEND,
      ],
      '422 naming routes in a word' => [
        new ValidationException(422, 'Rerouted addresses are invalid.', 'VALIDATION_ERROR', NULL, NULL, ['0.to' => ['Invalid.']]),
        [], [0], [], BroadcastBatchOutcome::QUEUE_REQUEUE,
      ],
      '422 with all accepted' => [
        new ValidationException(422, 'Invalid.', NULL, [
          'accepted' => [
            ['index' => 0, 'message_id' => 'lm-0'],
            ['index' => 1, 'message_id' => 'lm-1'],
            ['index' => 2, 'message_id' => 'lm-2'],
          ],
        ]),
        [0 => 'lm-0', 1 => 'lm-1', 2 => 'lm-2'], [], [], BroadcastBatchOutcome::QUEUE_REQUEUE,
      ],
      '401' => [new AuthenticationException(401, 'No.'), [], [], [], BroadcastBatchOutcome::QUEUE_SUSPEND],
      '403' => [new PermissionException(403, 'No.'), [], [], [], BroadcastBatchOutcome::QUEUE_SUSPEND],
      '403 with accepted' => [
        new PermissionException(403, 'No.', 'FEATURE_NOT_AVAILABLE', $accepted_first),
        [0 => 'lm-0'], [], [], BroadcastBatchOutcome::QUEUE_SUSPEND,
      ],
      '404' => [new NotFoundException(404, 'Gone.'), [], [], [], BroadcastBatchOutcome::QUEUE_SUSPEND],
      '408' => [new ApiException(408, 'Request Timeout'), [], [], [], BroadcastBatchOutcome::QUEUE_BACKOFF],
      '425 with accepted' => [
        new ApiException(425, 'Too Early', NULL, $accepted_first),
        [0 => 'lm-0'], [], [], BroadcastBatchOutcome::QUEUE_BACKOFF,
      ],
      '413 with accepted' => [
        new ApiException(413, 'Too large.', NULL, $accepted_first),
        [0 => 'lm-0'], [1, 2], [], BroadcastBatchOutcome::QUEUE_REQUEUE,
      ],
      '409 concurrent' => [
        static::conflict([
          ['index' => 0, 'reason' => 'concurrent_idempotent_requests', 'outcome_unknown' => FALSE],
          ['index' => 1, 'reason' => 'concurrent_idempotent_requests', 'outcome_unknown' => FALSE],
          ['index' => 2, 'reason' => 'concurrent_idempotent_requests', 'outcome_unknown' => FALSE],
        ]),
        [], [], [], BroadcastBatchOutcome::QUEUE_BACKOFF,
      ],
      '409 mixed' => [
        static::conflict([
          ['index' => 1, 'reason' => 'concurrent_idempotent_requests', 'outcome_unknown' => TRUE],
          ['index' => 2, 'reason' => 'invalid_idempotent_request', 'outcome_unknown' => FALSE],
        ]),
        [], [], [1, 2], BroadcastBatchOutcome::QUEUE_BACKOFF,
      ],
      '409 by key' => [
        static::conflict([
          ['idempotency_key' => 'key-one', 'reason' => 'invalid_idempotent_request', 'outcome_unknown' => FALSE],
        ]),
        [], [], [1], BroadcastBatchOutcome::QUEUE_BACKOFF,
      ],
      '409 unmatched' => [
        static::conflict([
          ['index' => 0, 'reason' => 'concurrent_idempotent_requests', 'outcome_unknown' => FALSE],
          ['idempotency_key' => 'key-other', 'reason' => 'concurrent_idempotent_requests', 'outcome_unknown' => FALSE],
        ]),
        [], [], [0, 1, 2], BroadcastBatchOutcome::QUEUE_BACKOFF,
      ],
      '409 without list' => [
        new ConflictException(409, 'Conflict.', 'IDEMPOTENCY_CONFLICT'),
        [], [], [0, 1, 2], BroadcastBatchOutcome::QUEUE_BACKOFF,
      ],
    ];
  }

  /**
   * Tests that the SDK's own validation is thrown again.
   */
  public function testValidationIsThrownAgain(): void {
    $e = new LettermintValidationException('Message tag values must match.', 'messages[1].tags');
    $this->expectExceptionObject($e);
    BroadcastBatchOutcome::fromException($e, static::KEYS);
  }

  /**
   * Tests the HTTP status and error code for the log.
   */
  public function testStatusAndErrorCode(): void {

    $api_error = BroadcastBatchOutcome::fromException(new ConflictException(409, 'Conflict.', 'IDEMPOTENCY_CONFLICT'), static::KEYS);
    $this->assertSame(409, $api_error->status());
    $this->assertSame('IDEMPOTENCY_CONFLICT', $api_error->errorCode());

    $redirect = BroadcastBatchOutcome::fromException(new RedirectException(302), static::KEYS);
    $this->assertSame(302, $redirect->status());
    $this->assertNull($redirect->errorCode());

    $timeout = BroadcastBatchOutcome::fromException(new TimeoutException(30.0), static::KEYS);
    $this->assertNull($timeout->status());
    $this->assertNull($timeout->errorCode());
  }

  /**
   * Builds a 409 with the given conflicts.
   *
   * @param array<int, array<string, mixed>> $conflicts
   *   The entries of `details.conflicts`.
   */
  protected static function conflict(array $conflicts): ConflictException {
    return new ConflictException(409, 'Conflict.', 'IDEMPOTENCY_CONFLICT', ['conflicts' => $conflicts]);
  }

}
