<?php

namespace Drupal\lettermint_campaign;

use Drupal\Core\Entity\EntityInterface;

/**
 * An entity that a promotion selected for a recipient, and why.
 */
readonly class PromotionItem {

  /**
   * Constructs a promotion item.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The promoted entity.
   * @param string $reason
   *   Why the recipient gets it, such as "editorial" or "skills". Stored on
   *   the message's link row and used to group the stats.
   */
  public function __construct(
    public EntityInterface $entity,
    public string $reason,
  ) {}

}
