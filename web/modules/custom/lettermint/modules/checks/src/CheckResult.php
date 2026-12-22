<?php

namespace Drupal\lettermint_checks;

/**
 * The result of a check run: its status and what each message received.
 */
class CheckResult {

  /**
   * Constructs a result.
   *
   * @param \Drupal\lettermint_checks\CheckStatus $status
   *   The status.
   * @param array<int, array{received: list<array{event_id: string, event_type: \Drupal\lettermint\Event\WebhookEventType, occurred_at: int}>, met: bool}> $messages
   *   Per message ID: the webhook events that arrived with their event ID and
   *   the time they occurred, in the order they were processed, and whether its
   *   expectation is met.
   */
  public function __construct(
    public readonly CheckStatus $status,
    public readonly array $messages,
  ) {}

  /**
   * Creates the result of the evaluated messages of a run.
   *
   * A run without any message, such as one whose messages weren't created,
   * fails at once, manual or not. A manual run otherwise never passes or
   * fails. Once all expectations are met, it passes. Otherwise it waits until
   * it times out, then fails.
   *
   * @param array<int, array{received: list<array{event_id: string, event_type: \Drupal\lettermint\Event\WebhookEventType, occurred_at: int}>, met: bool}> $messages
   *   The evaluated messages, as in the constructor.
   * @param bool $manual
   *   Whether the scenario is manual.
   * @param bool $timed_out
   *   Whether the time to wait for the events has passed.
   */
  public static function fromMessages(array $messages, bool $manual, bool $timed_out): static {

    $met = array_column($messages, 'met');

    $status = match (TRUE) {
      !$met => CheckStatus::Failed,
      $manual => CheckStatus::Manual,
      !in_array(FALSE, $met, TRUE) => CheckStatus::Passed,
      $timed_out => CheckStatus::Failed,
      default => CheckStatus::Waiting,
    };
    return new static($status, $messages);
  }

}
