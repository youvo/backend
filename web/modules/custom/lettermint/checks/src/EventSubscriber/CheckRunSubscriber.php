<?php

namespace Drupal\lettermint_checks\EventSubscriber;

use Drupal\lettermint\Event\LettermintWebhook;
use Drupal\lettermint\Event\LettermintWebhookEventBase;
use Drupal\lettermint\Event\SuppressionAddedEvent;
use Drupal\lettermint_checks\Service\CheckRuns;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Records each processed webhook event of a check message on its run.
 *
 * A message event counts through the message's "check" tag. A suppression
 * names no message but an address, so it counts for the check messages to
 * that address created within the hour before it.
 */
class CheckRunSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected CheckRuns $checkRuns,
  ) {}

  /**
   * Gets the handled events: the event class of every webhook.
   *
   * @return array<class-string, string>
   *   The handler method of each event class.
   */
  public static function getSubscribedEvents(): array {
    $events = [];
    foreach (LettermintWebhook::cases() as $webhook) {
      $events[$webhook->eventClass()] = 'onMessageEvent';
    }
    $events[SuppressionAddedEvent::class] = 'onSuppressionAdded';
    return $events;
  }

  /**
   * Records an event on the run of its message.
   *
   * Opens and clicks don't expose their message, so the message is found by
   * its entity ID, which every event carries.
   */
  public function onMessageEvent(LettermintWebhookEventBase $event): void {
    $message_id = $event->getMessageEntityId();
    if ($message_id === NULL) {
      return;
    }
    $webhook = LettermintWebhook::from($event->getType());
    $this->checkRuns->record(
      $message_id,
      $event->getEventId(),
      $webhook,
      $event->getOccurredAt(),
    );
  }

  /**
   * Records a suppression on the check messages of its address.
   *
   * The address is under "value" or "email", like the suppression mirror
   * reads it.
   */
  public function onSuppressionAdded(SuppressionAddedEvent $event): void {

    $data = $event->getData();
    $email = mb_strtolower((string) ($data['value'] ?? $data['email'] ?? ''));
    if ($email === '') {
      return;
    }

    $webhook = LettermintWebhook::SuppressionAdded;
    $occurred_at = $event->getOccurredAt();
    $message_ids = $this->checkRuns->openMessageIds($email, $occurred_at);
    foreach ($message_ids as $message_id) {
      $this->checkRuns->record(
        $message_id,
        $event->getEventId(),
        $webhook,
        $occurred_at,
      );
    }
  }

}
