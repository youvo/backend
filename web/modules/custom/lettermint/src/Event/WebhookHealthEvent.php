<?php

namespace Drupal\lettermint\Event;

use Drupal\Component\EventDispatcher\Event;

/**
 * Dispatched when the problems of the webhook health check change.
 */
class WebhookHealthEvent extends Event {

  /**
   * Constructs the event.
   *
   * @param string[] $problems
   *   The problems of the latest check, empty when they were resolved.
   * @param list<array{id: string, event_type: string, status: string, created_at: string}> $failedDeliveries
   *   The failed deliveries since the check before.
   */
  public function __construct(
    protected array $problems,
    protected array $failedDeliveries,
  ) {}

  /**
   * Gets the problems of the latest check.
   *
   * @return string[]
   *   The problems, each a sentence that starts with a fixed prefix.
   */
  public function getProblems(): array {
    return $this->problems;
  }

  /**
   * Gets the failed deliveries since the check before.
   *
   * @return list<array{id: string, event_type: string, status: string, created_at: string}>
   *   The deliveries.
   */
  public function getFailedDeliveries(): array {
    return $this->failedDeliveries;
  }

}
