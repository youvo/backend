<?php

namespace Drupal\lettermint\Entity;

use Drupal\Core\Config\Entity\ConfigEntityInterface;

/**
 * Provides an interface for Lettermint routes.
 */
interface LettermintRouteInterface extends ConfigEntityInterface {

  /**
   * The route type for transactional mails.
   */
  const string ROUTE_TYPE_TRANSACTIONAL = 'transactional';

  /**
   * The route type for broadcast mails.
   */
  const string ROUTE_TYPE_BROADCAST = 'broadcast';

  /**
   * Gets the route type.
   */
  public function getRouteType(): string;

  /**
   * Checks whether the route is transactional.
   */
  public function isTransactional(): bool;

  /**
   * Checks whether opens are tracked.
   */
  public function tracksOpens(): bool;

  /**
   * Checks whether clicks are tracked.
   */
  public function tracksClicks(): bool;

  /**
   * Checks whether this is the default route.
   */
  public function isDefault(): bool;

  /**
   * Loads the default route.
   *
   * @return static|null
   *   The transactional route flagged as default, or NULL if there is none.
   */
  public static function loadDefault(): ?static;

}
