<?php

namespace Drupal\lettermint_checks;

/**
 * An expected outcome of a check message, with alternatives.
 *
 * Each alternative lists webhook events and state conditions. The expectation
 * is met when one alternative is met: all its events arrived and the message
 * state passes all its conditions. A condition maps a message field name to
 * the value it must equal, or to TRUE when the field must be set.
 *
 * An unexpected outcome never meets an expectation: it doesn't bring the
 * expected events, and a delivery_status condition reads the status the
 * message resolved to, so a later hard bounce beats an earlier delivery.
 */
class CheckExpectation {

  /**
   * Constructs an expectation.
   *
   * @param list<array{events: list<\Drupal\lettermint\Event\WebhookEventType>, state: array<string, string|true>}> $alternatives
   *   The alternatives, each with its webhook events and state conditions.
   */
  public function __construct(
    public readonly array $alternatives,
  ) {}

  /**
   * Creates an expectation of webhook events and state conditions.
   *
   * @param list<\Drupal\lettermint\Event\WebhookEventType> $event_types
   *   The types of the webhook events that must all arrive.
   * @param array<string, string|true> $state
   *   The state conditions that must all pass.
   */
  public static function events(array $event_types, array $state = []): static {
    return new static([['events' => $event_types, 'state' => $state]]);
  }

  /**
   * Adds an alternative of webhook events and state conditions.
   *
   * @param list<\Drupal\lettermint\Event\WebhookEventType> $event_types
   *   The types of the webhook events that must all arrive.
   * @param array<string, string|true> $state
   *   The state conditions that must all pass.
   */
  public function orEvents(array $event_types, array $state = []): static {
    $alternative = ['events' => $event_types, 'state' => $state];
    return new static([...$this->alternatives, $alternative]);
  }

  /**
   * Checks whether one alternative is met by what a message received.
   *
   * @param \Drupal\lettermint\Event\WebhookEventType[] $received
   *   The types of the webhook events that arrived for the message.
   * @param array<string, mixed> $state
   *   The state of the message, keyed like the conditions.
   */
  public function isMet(array $received, array $state): bool {
    foreach ($this->alternatives as $alternative) {
      $all_arrived = TRUE;
      foreach ($alternative['events'] as $event_type) {
        $all_arrived = $all_arrived && in_array($event_type, $received, TRUE);
      }
      if ($all_arrived && $this->passes($alternative['state'], $state)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Gets the state keys the conditions of all alternatives test.
   *
   * @return string[]
   *   The state keys.
   */
  public function stateKeys(): array {
    $keys = [];
    foreach ($this->alternatives as $alternative) {
      $keys = [...$keys, ...array_keys($alternative['state'])];
    }
    return array_values(array_unique($keys));
  }

  /**
   * Checks whether a state passes conditions.
   *
   * @param array<string, string|true> $conditions
   *   The conditions.
   * @param array<string, mixed> $state
   *   The state of the message.
   */
  protected function passes(array $conditions, array $state): bool {
    foreach ($conditions as $key => $expected) {
      $actual = $state[$key] ?? NULL;
      $passes = $expected === TRUE
        ? !empty($actual)
        : (string) $actual === $expected;
      if (!$passes) {
        return FALSE;
      }
    }
    return TRUE;
  }

}
