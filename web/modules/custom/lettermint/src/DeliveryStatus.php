<?php

namespace Drupal\lettermint;

/**
 * The delivery outcomes of a message and their precedence.
 */
enum DeliveryStatus: string {

  case Delivered = 'delivered';
  case SoftBounced = 'soft_bounced';
  case HardBounced = 'hard_bounced';
  case Failed = 'failed';
  case Suppressed = 'suppressed';
  case PolicyRejected = 'policy_rejected';

  /**
   * Gets the rank of the status; a higher rank replaces a lower one.
   */
  public function rank(): int {
    return match ($this) {
      static::SoftBounced => 1,
      static::Delivered => 2,
      static::HardBounced, static::Failed, static::Suppressed, static::PolicyRejected => 3,
    };
  }

  /**
   * Resolves the status of a message when a new outcome arrives.
   *
   * Webhook events arrive in any order, so a later but weaker outcome, such
   * as a soft bounce after a delivery, must not replace a stronger one.
   */
  public static function resolve(?string $current, string $incoming): string {

    $current_rank = static::tryFrom((string) $current)?->rank() ?? 0;
    $incoming_rank = static::tryFrom($incoming)?->rank() ?? 0;

    // A hard bounce has the top rank and is the final word on the address,
    // so it also replaces the other top-rank statuses.
    if ($incoming_rank > $current_rank || $incoming === static::HardBounced->value) {
      return $incoming;
    }
    return (string) $current;
  }

}
