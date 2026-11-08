<?php

namespace Drupal\lettermint;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRouteInterface;

/**
 * Decides whether opens and clicks of a message are tracked.
 */
class TrackingPolicy {

  public function __construct(
    protected ModuleHandlerInterface $moduleHandler,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Decides at send time whether the message is tracked.
   */
  public function decide(LettermintMessageInterface $message): bool {

    $tracked = FALSE;
    $route_id = $message->getRouteId();
    if ($route_id !== '') {
      $route = $this->entityTypeManager->getStorage('lettermint_route')->load($route_id);
      if ($route instanceof LettermintRouteInterface) {
        $tracked = $route->tracksOpens() || $route->tracksClicks();
      }
    }

    $this->moduleHandler->alter('lettermint_message_tracking', $tracked, $message);
    return $tracked;
  }

  /**
   * Checks whether engagement on a sent message is still recorded.
   *
   * Starts from the flag stored at send time, so a later change of the
   * route's setting doesn't drop engagement on messages already sent.
   */
  public function stillTracked(LettermintMessageInterface $message): bool {
    $tracked = $message->isTracked();
    $this->moduleHandler->alter('lettermint_message_tracking', $tracked, $message);
    return $tracked;
  }

}
