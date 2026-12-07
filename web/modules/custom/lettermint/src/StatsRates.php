<?php

namespace Drupal\lettermint;

/**
 * Turns the counts of Lettermint messages into rates.
 */
class StatsRates {

  /**
   * Calculates the rates of a row of counts.
   *
   * @param array<string, int> $counts
   *   A row of LettermintStats::counts().
   *
   * @return array<string, float|null>
   *   The rates, NULL where the denominator is 0.
   */
  public static function fromCounts(array $counts): array {

    $rates = [
      'delivery_rate' => ['delivered', 'sent'],
      'bounce_rate' => ['hard_bounced', 'sent'],
      'complaint_rate' => ['complaints', 'delivered'],
      'unsubscribe_rate' => ['unsubscribes', 'delivered'],
      'open_rate' => ['opened', 'open_tracked_delivered'],
      'privacy_open_rate' => ['privacy_only', 'open_tracked_delivered'],
      'click_rate' => ['clicked', 'click_tracked_delivered'],
      'click_to_open_rate' => ['both_tracked_clicked', 'both_tracked_engaged'],
    ];

    $result = [];
    foreach ($rates as $name => [$numerator, $denominator]) {
      $result[$name] = $counts[$denominator] > 0
        ? (float) $counts[$numerator] / $counts[$denominator]
        : NULL;
    }
    return $result;
  }

}
