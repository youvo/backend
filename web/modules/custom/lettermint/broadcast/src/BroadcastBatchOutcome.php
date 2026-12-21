<?php

namespace Drupal\lettermint_broadcast;

use Lettermint\Exceptions\ApiException;
use Lettermint\Exceptions\AuthenticationException;
use Lettermint\Exceptions\ConflictException;
use Lettermint\Exceptions\ConnectionException;
use Lettermint\Exceptions\LettermintException;
use Lettermint\Exceptions\NotFoundException;
use Lettermint\Exceptions\PermissionException;
use Lettermint\Exceptions\RateLimitException;
use Lettermint\Exceptions\RedirectException;
use Lettermint\Exceptions\ServerException;
use Lettermint\Exceptions\TimeoutException;
use Lettermint\Exceptions\UnexpectedResponseException;
use Lettermint\Exceptions\ValidationException;

/**
 * What the result of a /send/batch request proves about each email.
 *
 * The groups hold batch indexes. An index in no group remains open, and the
 * queue action says what the worker does with the open emails:
 * - Success: every email is accepted.
 * - 429: the emails Lettermint lists as accepted are accepted; the item is
 *   delayed (QUEUE_DELAY).
 * - Timeout, connection error, 5xx, unreadable response or redirect: the
 *   outcome is unknown (QUEUE_BACKOFF). A 5xx settles the emails it lists as
 *   accepted.
 * - 408 and 425: Lettermint did not process the request yet; the emails it
 *   lists as accepted are accepted, the others are sent again after a
 *   back-off (QUEUE_BACKOFF).
 * - 409: nothing was sent. An email whose key may have sent it before, or
 *   was used with other content, is unknown. An email whose key is still
 *   being processed, and every email not in conflict, is retried
 *   (QUEUE_BACKOFF).
 *   Conflicts that name no email of the batch make every email unknown.
 * - 422: the emails Lettermint lists as accepted are accepted. The emails its
 *   field errors name failed, or else, when it lists accepted emails, the
 *   next one. The open ones are sent again at once (QUEUE_REQUEUE). A 422
 *   that names neither fails every email (QUEUE_REQUEUE with none open).
 * - 401 and 403: the token or the plan refuses every request. The emails
 *   listed as accepted are accepted, the others stay open, and the queue is
 *   suspended (QUEUE_SUSPEND).
 * - A route missing at Lettermint, because `drush lettermint:sync` didn't
 *   create it yet, refuses every batch of the campaign: suspended like 401
 *   and 403, so the messages wait for the sync instead of failing. See
 *   isMissingRoute() for how it is detected.
 * - Any other API error, such as 413, can't be pinned to an email: the
 *   emails listed as accepted are accepted and all others failed, so the
 *   queue moves on (QUEUE_REQUEUE with none open).
 * Other SDK exceptions, such as its own validation, are bugs: they are
 * thrown again.
 */
class BroadcastBatchOutcome {

  /**
   * The seconds a rate-limited item waits when Lettermint names no time.
   */
  const int RATE_LIMIT_DELAY = 60;

  /**
   * The HTTP statuses of a request Lettermint asks to send again later.
   *
   * 408 Request Timeout and 425 Too Early.
   */
  const array RETRY_LATER_STATUSES = [408, 425];

  /**
   * Queue action: a new item resends the open emails after a back-off.
   */
  const string QUEUE_BACKOFF = 'backoff';

  /**
   * Queue action: a new item sends the open emails at once.
   */
  const string QUEUE_REQUEUE = 'requeue';

  /**
   * Queue action: the item comes back unchanged after the delay.
   */
  const string QUEUE_DELAY = 'delay';

  /**
   * Queue action: the queue stops for this run; the item stays.
   */
  const string QUEUE_SUSPEND = 'suspend';

  /**
   * Creates an outcome.
   *
   * @param array<int, string|null> $accepted
   *   The accepted emails: their Lettermint message IDs by batch index.
   * @param int[] $failed
   *   The batch indexes of the emails Lettermint refused.
   * @param int[] $unknown
   *   The batch indexes of the emails that may or may not have been sent.
   * @param string|null $queueAction
   *   What the worker does with the open emails, one of the QUEUE_*
   *   constants, or NULL after a success.
   * @param int $delay
   *   The seconds of QUEUE_DELAY.
   * @param \Lettermint\Exceptions\LettermintException|null $exception
   *   The exception of the request, or NULL after a success.
   */
  public function __construct(
    public readonly array $accepted = [],
    public readonly array $failed = [],
    public readonly array $unknown = [],
    public readonly ?string $queueAction = NULL,
    public readonly int $delay = 0,
    public readonly ?LettermintException $exception = NULL,
  ) {}

  /**
   * Creates the outcome of a successful request.
   *
   * @param list<\Lettermint\Types\SendMailResponse> $responses
   *   The responses, in batch order.
   */
  public static function fromResponses(array $responses): static {
    $accepted = [];
    foreach ($responses as $index => $response) {
      $accepted[$index] = $response->message_id;
    }
    return new static(accepted: $accepted);
  }

  /**
   * Creates the outcome of a failed request.
   *
   * @param \Lettermint\Exceptions\LettermintException $e
   *   The exception of the request.
   * @param list<string> $keys
   *   The idempotency keys of the batch's emails, in batch order.
   *
   * @throws \Lettermint\Exceptions\LettermintException
   *   The exception, when it proves nothing about the emails.
   */
  public static function fromException(LettermintException $e, array $keys): static {

    if ($e instanceof RateLimitException) {
      $accepted = static::listedAccepted($e, $keys);
      $delay = $e->retryAfter ?? static::RATE_LIMIT_DELAY;
      return new static(accepted: $accepted, queueAction: static::QUEUE_DELAY, delay: $delay, exception: $e);
    }
    $unknown_outcome = $e instanceof TimeoutException
      || $e instanceof ConnectionException
      || $e instanceof ServerException
      || $e instanceof UnexpectedResponseException
      || $e instanceof RedirectException;
    if ($unknown_outcome) {
      $accepted = $e instanceof ServerException ? static::listedAccepted($e, $keys) : [];
      return new static(accepted: $accepted, queueAction: static::QUEUE_BACKOFF, exception: $e);
    }
    if ($e instanceof ConflictException) {
      return static::fromConflict($e, $keys);
    }
    $refused = $e instanceof ApiException && (
      $e instanceof AuthenticationException
      || $e instanceof PermissionException
      || static::isMissingRoute($e)
    );
    if ($refused) {
      $accepted = static::listedAccepted($e, $keys);
      return new static(accepted: $accepted, queueAction: static::QUEUE_SUSPEND, exception: $e);
    }
    if ($e instanceof ValidationException) {
      return static::fromValidation($e, $keys);
    }
    if ($e instanceof ApiException && in_array($e->status, static::RETRY_LATER_STATUSES, TRUE)) {
      $accepted = static::listedAccepted($e, $keys);
      return new static(accepted: $accepted, queueAction: static::QUEUE_BACKOFF, exception: $e);
    }
    if ($e instanceof ApiException) {
      return static::failRemaining($e, static::listedAccepted($e, $keys), $keys);
    }

    throw $e;
  }

  /**
   * Gets the HTTP status of the response, if there was one.
   */
  public function status(): ?int {
    $e = $this->exception;
    return match (TRUE) {
      $e instanceof ApiException => $e->status,
      $e instanceof UnexpectedResponseException => $e->status,
      $e instanceof RedirectException => $e->status,
      default => NULL,
    };
  }

  /**
   * Gets the error code of the API error, if there was one.
   */
  public function errorCode(): ?string {
    return $this->exception instanceof ApiException ? $this->exception->errorCode : NULL;
  }

  /* Conflicts. */

  /**
   * Creates the outcome of idempotency conflicts (409).
   *
   * The entries of `details.conflicts` name an email by its batch `index`,
   * or else by its `idempotency_key`.
   *
   * @param \Lettermint\Exceptions\ConflictException $e
   *   The exception of the request.
   * @param list<string> $keys
   *   The idempotency keys of the batch's emails, in batch order.
   */
  protected static function fromConflict(ConflictException $e, array $keys): static {

    $details = $e->details;
    $conflicts = is_array($details) && is_array($details['conflicts'] ?? NULL) ? $details['conflicts'] : [];
    $unknown = [];
    $all_matched = $conflicts !== [];
    foreach ($conflicts as $conflict) {
      $index = static::conflictIndex($conflict, $keys);
      if ($index === NULL) {
        $all_matched = FALSE;
        break;
      }
      $concurrent = ($conflict['reason'] ?? NULL) === 'concurrent_idempotent_requests';
      if (!$concurrent || ($conflict['outcome_unknown'] ?? FALSE) === TRUE) {
        $unknown[] = $index;
      }
    }

    // Without conflicts that name its emails, every email is in doubt.
    if (!$all_matched) {
      $unknown = array_keys($keys);
    }
    return new static(unknown: array_values(array_unique($unknown)), queueAction: static::QUEUE_BACKOFF, exception: $e);
  }

  /**
   * Gets the batch index of an idempotency conflict.
   *
   * @param mixed $conflict
   *   An entry of `details.conflicts`.
   * @param list<string> $keys
   *   The idempotency keys of the batch's emails, in batch order.
   *
   * @return int|null
   *   The batch index, or NULL when the entry names no email of the batch.
   */
  protected static function conflictIndex(mixed $conflict, array $keys): ?int {

    if (!is_array($conflict)) {
      return NULL;
    }
    $index = $conflict['index'] ?? NULL;
    if (is_int($index) && isset($keys[$index])) {
      return $index;
    }

    $key = $conflict['idempotency_key'] ?? NULL;
    $index = is_string($key) ? array_search($key, $keys, TRUE) : FALSE;
    return $index === FALSE ? NULL : $index;
  }

  /* Validation errors. */

  /**
   * Creates the outcome of a batch with invalid emails (422).
   *
   * Field errors keyed like `messages.N.field` or `N.field` name the failed
   * emails. Without them, Lettermint accepted the batch in order up to the
   * error: the emails it lists as accepted are accepted, and the next one
   * failed. A 422 that names neither can't be pinned to an email: every
   * email failed.
   *
   * @param \Lettermint\Exceptions\ValidationException $e
   *   The exception of the request.
   * @param list<string> $keys
   *   The idempotency keys of the batch's emails, in batch order.
   */
  protected static function fromValidation(ValidationException $e, array $keys): static {

    $accepted = static::listedAccepted($e, $keys);
    $failed = static::erroredIndexes($e, $keys);
    $details = $e->details;
    $lists_accepted = is_array($details) && is_array($details['accepted'] ?? NULL);
    if ($failed === [] && !$lists_accepted) {
      return static::failRemaining($e, [], $keys);
    }

    if ($failed === []) {
      $failed_index = $accepted === [] ? 0 : max(array_keys($accepted)) + 1;
      $failed = isset($keys[$failed_index]) ? [$failed_index] : [];
    }
    return new static(accepted: $accepted, failed: $failed, queueAction: static::QUEUE_REQUEUE, exception: $e);
  }

  /**
   * Gets the batch indexes that the field errors of a 422 name.
   *
   * @param \Lettermint\Exceptions\ValidationException $e
   *   The exception of the request.
   * @param list<string> $keys
   *   The idempotency keys of the batch's emails, in batch order.
   *
   * @return int[]
   *   The batch indexes, each once.
   */
  protected static function erroredIndexes(ValidationException $e, array $keys): array {
    $indexes = [];
    foreach (array_keys($e->errors ?? []) as $field) {
      if (preg_match('/^(?:messages\.)?(\d+)(\.|$)/', (string) $field, $matches) === 1 && isset($keys[(int) $matches[1]])) {
        $indexes[(int) $matches[1]] = (int) $matches[1];
      }
    }
    return array_values($indexes);
  }

  /* Errors without an email. */

  /**
   * Checks whether an API error says that the batch's route is missing.
   *
   * Lettermint doesn't document the error for an unknown route, and the SDK
   * lists no 404 for /send/batch (verify-live). So a route error is
   * recognized by every shape it may plausibly take:
   * - a 404: the endpoint exists, so it can only mean that something the
   *   batch names is missing, and the route is the only such thing;
   * - a 422 whose field errors name a `route` field, at the top level or
   *   per email (`route`, `0.route`, `messages.0.route`);
   * - a 422 whose error code or message names the route.
   * All emails of a batch share their route, so a route error is never
   * about a single email.
   */
  protected static function isMissingRoute(ApiException $e): bool {

    if ($e instanceof NotFoundException) {
      return TRUE;
    }
    if (!$e instanceof ValidationException) {
      return FALSE;
    }

    foreach (array_keys($e->errors ?? []) as $field) {
      if (preg_match('/(^|\.)route(\.|$)/', (string) $field) === 1) {
        return TRUE;
      }
    }
    $code_names_route = str_contains(strtolower((string) $e->errorCode), 'route');
    return $code_names_route || preg_match('/\broute\b/i', $e->getMessage()) === 1;
  }

  /**
   * Creates the outcome of an error that names no single email.
   *
   * The accepted emails are accepted, and all others failed: retrying them
   * would fail the same way and block the queue.
   *
   * @param \Lettermint\Exceptions\ApiException $e
   *   The exception of the request.
   * @param array<int, string|null> $accepted
   *   The accepted emails: their Lettermint message IDs by batch index.
   * @param list<string> $keys
   *   The idempotency keys of the batch's emails, in batch order.
   */
  protected static function failRemaining(ApiException $e, array $accepted, array $keys): static {
    $failed = array_values(array_diff(array_keys($keys), array_keys($accepted)));
    return new static(accepted: $accepted, failed: $failed, queueAction: static::QUEUE_REQUEUE, exception: $e);
  }

  /* Accepted emails. */

  /**
   * Gets the emails an API error lists as accepted before the error.
   *
   * @param \Lettermint\Exceptions\ApiException $e
   *   The exception of the request; `details.accepted` lists the `index` and
   *   `message_id` of each email accepted before the error.
   * @param list<string> $keys
   *   The idempotency keys of the batch's emails, in batch order.
   *
   * @return array<int, string|null>
   *   The Lettermint message IDs by batch index.
   */
  protected static function listedAccepted(ApiException $e, array $keys): array {
    $details = $e->details;
    $entries = is_array($details) && is_array($details['accepted'] ?? NULL) ? $details['accepted'] : [];
    $accepted = [];
    foreach ($entries as $entry) {
      if (isset($entry['index'], $keys[$entry['index']])) {
        $accepted[(int) $entry['index']] = $entry['message_id'] ?? NULL;
      }
    }
    return $accepted;
  }

}
