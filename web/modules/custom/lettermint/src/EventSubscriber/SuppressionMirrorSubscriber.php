<?php

namespace Drupal\lettermint\EventSubscriber;

use Drupal\lettermint\Event\SuppressionAddedEvent;
use Drupal\lettermint\Event\SuppressionRemovedEvent;
use Drupal\lettermint\Service\SuppressionMirror;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Keeps the suppression mirror up to date from the webhooks.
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
   * A payload without an ID can't be mirrored. The event time stands in for
   * a missing creation time.
   */
  public function onAdded(SuppressionAddedEvent $event): void {
    if ($event->getSuppressionId() === NULL) {
      return;
    }
    $this->suppressionMirror->upsert($event->getData() + ['created_at' => $event->getOccurredAt()]);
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
