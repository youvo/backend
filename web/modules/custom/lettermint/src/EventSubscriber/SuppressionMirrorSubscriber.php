<?php

namespace Drupal\lettermint\EventSubscriber;

use Drupal\lettermint\Event\SuppressionAddedEvent;
use Drupal\lettermint\Event\SuppressionRemovedEvent;
use Drupal\lettermint\Service\SuppressionMirror;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Keeps the suppression mirror up to date from the webhook events.
 */
class SuppressionMirrorSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected SuppressionMirror $suppressionMirror,
  ) {}

  /**
   * Gets the handled events.
   *
   * @return array<class-string, string>
   *   The handler method of each event class.
   */
  public static function getSubscribedEvents(): array {
    return [
      SuppressionAddedEvent::class => 'onAdded',
      SuppressionRemovedEvent::class => 'onRemoved',
    ];
  }

  /**
   * Mirrors an added suppression.
   *
   * The event is mapped to the shape of the Team API list, which the mirror
   * stores. A payload without an ID can't be mirrored.
   */
  public function onAdded(SuppressionAddedEvent $event): void {

    $suppression_id = $event->getSuppressionId();
    if ($suppression_id === NULL) {
      return;
    }

    $this->suppressionMirror->upsert([
      'id' => $suppression_id,
      'type' => $event->getSuppressionType(),
      'value' => $event->getValue(),
      'reason' => $event->getReason(),
      'scope' => $event->getScope(),
      'applies_to' => $event->getAppliesTo(),
      'route_id' => $event->getRouteId(),
      'created_at' => $event->getOccurredAt(),
    ]);
  }

  /**
   * Removes a suppression from the mirror.
   */
  public function onRemoved(SuppressionRemovedEvent $event): void {
    $suppression_id = $event->getSuppressionId();
    if ($suppression_id !== NULL) {
      $this->suppressionMirror->remove($suppression_id);
    }
  }

}
