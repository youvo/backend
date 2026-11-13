<?php

namespace Drupal\lettermint\Entity;

use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Provides an interface for mirrored Lettermint suppressions.
 */
interface LettermintSuppressionInterface extends ContentEntityInterface {

  /**
   * Gets the ID of the suppression at Lettermint.
   */
  public function getSuppressionId(): string;

  /**
   * Gets the type: email, domain or extension.
   */
  public function getType(): string;

  /**
   * Gets the suppressed value, lowercased.
   */
  public function getValue(): string;

  /**
   * Gets the scope of the suppression.
   */
  public function getScope(): string;

  /**
   * Gets the Lettermint route ID, or NULL when the suppression has none.
   */
  public function getRouteId(): ?string;

  /**
   * Gets what the suppression applies to.
   */
  public function getAppliesTo(): string;

  /**
   * Gets the reason of the suppression.
   */
  public function getReason(): string;

  /**
   * Gets the time Lettermint created the suppression.
   */
  public function getCreatedAt(): int;

}
