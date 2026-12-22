<?php

namespace Drupal\lettermint\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRouteInterface;

/**
 * Decides whether opens and clicks of a message are tracked.
 */
class TrackingPolicy {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * Decides at send time whether opens and clicks of the message are tracked.
   *
   * @return array{opens: bool, clicks: bool}
   *   The tracking settings.
   */
  public function decide(LettermintMessageInterface $message): array {

    $tracking = ['opens' => FALSE, 'clicks' => FALSE];
    $route_slug = $message->getRouteSlug();
    if ($route_slug !== '') {
      $route = $this->entityTypeManager
        ->getStorage('lettermint_route')
        ->load($route_slug);
      if ($route instanceof LettermintRouteInterface) {
        $tracking = [
          'opens' => $route->tracksOpens(),
          'clicks' => $route->tracksClicks(),
        ];
      }
    }

    $this->moduleHandler->alter('lettermint_message_tracking', $tracking, $message);
    return $tracking;
  }

  /**
   * Checks whether opens and clicks of a sent message are still recorded.
   *
   * Starts from the settings stored at send time, so a later change of the
   * route's settings doesn't drop engagement on messages already sent.
   *
   * @return array{opens: bool, clicks: bool}
   *   The tracking settings.
   */
  public function stillTracked(LettermintMessageInterface $message): array {
    $tracking = [
      'opens' => $message->tracksOpens(),
      'clicks' => $message->tracksClicks(),
    ];
    $this->moduleHandler->alter('lettermint_message_tracking', $tracking, $message);
    return $tracking;
  }

}
