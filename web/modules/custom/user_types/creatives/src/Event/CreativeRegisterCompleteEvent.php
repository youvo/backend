<?php

namespace Drupal\creatives\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\creatives\Entity\Creative;

/**
 * Defines the event of a creative who completed the registration.
 *
 * Dispatched once the creative followed the one-time link of the
 * registration mail and set a password, so the address is proven.
 */
class CreativeRegisterCompleteEvent extends Event {

  /**
   * Constructs a CreativeRegisterCompleteEvent object.
   *
   * @param \Drupal\creatives\Entity\Creative $creative
   *   The creative.
   */
  public function __construct(
    protected Creative $creative,
  ) {}

  /**
   * Gets the creative.
   */
  public function getCreative(): Creative {
    return $this->creative;
  }

}
