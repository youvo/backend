<?php

namespace Drupal\lettermint\EventSubscriber;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\lettermint\DeliveryStatus;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintMessageLinkInterface;
use Drupal\lettermint\Event\MessageClickedEvent;
use Drupal\lettermint\Event\MessageCreatedEvent;
use Drupal\lettermint\Event\MessageDeliveredEvent;
use Drupal\lettermint\Event\MessageFailedEvent;
use Drupal\lettermint\Event\MessageHardBouncedEvent;
use Drupal\lettermint\Event\MessageOpenedEvent;
use Drupal\lettermint\Event\MessagePolicyRejectedEvent;
use Drupal\lettermint\Event\MessageSoftBouncedEvent;
use Drupal\lettermint\Event\MessageSpamComplaintEvent;
use Drupal\lettermint\Event\MessageSuppressedEvent;
use Drupal\lettermint\Event\MessageUnsubscribedEvent;
use Drupal\lettermint\Event\WebhookEventBase;
use Drupal\lettermint\Service\MessageLock;
use Drupal\lettermint\Service\TrackingPolicy;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Writes delivery state, times and engagement counts onto messages and links.
 *
 * Webhook events arrive late, out of order and repeated, so every write keeps
 * the earliest time, lets the stronger delivery status win and recounts opens
 * and clicks from the stored events instead of adding one.
 */
class MessageAccumulatorSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected MessageLock $messageLock,
    protected TrackingPolicy $trackingPolicy,
  ) {}

  /**
   * Gets the handled events.
   *
   * @return array<class-string, string>
   *   The handler method of each event class.
   */
  public static function getSubscribedEvents(): array {
    return [
      MessageCreatedEvent::class => 'onCreated',
      MessageDeliveredEvent::class => 'onDelivered',
      MessageSoftBouncedEvent::class => 'onSoftBounced',
      MessageHardBouncedEvent::class => 'onHardBounced',
      MessageFailedEvent::class => 'onFailed',
      MessageSuppressedEvent::class => 'onSuppressed',
      MessagePolicyRejectedEvent::class => 'onPolicyRejected',
      MessageSpamComplaintEvent::class => 'onSpamComplaint',
      MessageUnsubscribedEvent::class => 'onUnsubscribed',
      MessageOpenedEvent::class => 'onOpened',
      MessageClickedEvent::class => 'onClicked',
    ];
  }

  /**
   * Stores the Lettermint message ID when the send response didn't.
   *
   * The event proves that Lettermint accepted the message, so a message whose
   * send outcome was unknown becomes accepted.
   */
  public function onCreated(MessageCreatedEvent $event): void {

    $message_id = $event->getMessageId();
    if (empty($message_id)) {
      return;
    }

    $this->withMessage($event, function (LettermintMessageInterface $message) use ($event, $message_id): void {
      $status = $message->getStatus();
      if ($status === LettermintMessageInterface::STATUS_OUTCOME_UNKNOWN) {
        $message->markAccepted($message_id, $event->getOccurredAt())->save();
        return;
      }
      if (empty($message->getMessageId())) {
        $message->setMessageId($message_id)->save();
      }
    });
  }

  /**
   * Records a delivery.
   */
  public function onDelivered(MessageDeliveredEvent $event): void {
    $this->withMessage($event, function (LettermintMessageInterface $message) use ($event): void {
      $this->setEarliest($message, 'delivered_at', $event->getOccurredAt());
      $this->resolveDeliveryStatus($message, DeliveryStatus::Delivered);
      $message->save();
    });
  }

  /**
   * Records a soft bounce.
   */
  public function onSoftBounced(MessageSoftBouncedEvent $event): void {
    $this->withMessage($event, function (LettermintMessageInterface $message) use ($event): void {
      $this->resolveDeliveryStatus($message, DeliveryStatus::SoftBounced);
      $this->setBounceReason($message, DeliveryStatus::SoftBounced, $event->getData());
      $message->save();
    });
  }

  /**
   * Records a hard bounce.
   */
  public function onHardBounced(MessageHardBouncedEvent $event): void {
    $this->withMessage($event, function (LettermintMessageInterface $message) use ($event): void {
      $this->setEarliest($message, 'hard_bounced_at', $event->getOccurredAt());
      $this->resolveDeliveryStatus($message, DeliveryStatus::HardBounced);
      $this->setBounceReason($message, DeliveryStatus::HardBounced, $event->getData());
      $message->save();
    });
  }

  /**
   * Records a failed delivery.
   */
  public function onFailed(MessageFailedEvent $event): void {
    $this->updateDeliveryStatus($event, DeliveryStatus::Failed);
  }

  /**
   * Records a message that a suppression blocked.
   */
  public function onSuppressed(MessageSuppressedEvent $event): void {
    $this->updateDeliveryStatus($event, DeliveryStatus::Suppressed);
  }

  /**
   * Records a message that a policy rejected.
   */
  public function onPolicyRejected(MessagePolicyRejectedEvent $event): void {
    $this->updateDeliveryStatus($event, DeliveryStatus::PolicyRejected);
  }

  /**
   * Records a spam complaint.
   */
  public function onSpamComplaint(MessageSpamComplaintEvent $event): void {
    $this->withMessage($event, function (LettermintMessageInterface $message) use ($event): void {
      $this->setEarliest($message, 'spam_complaint_at', $event->getOccurredAt());
      $message->save();
    });
  }

  /**
   * Records an unsubscription; the delivery status stays.
   */
  public function onUnsubscribed(MessageUnsubscribedEvent $event): void {
    $this->withMessage($event, function (LettermintMessageInterface $message) use ($event): void {
      $this->setEarliest($message, 'unsubscribed_at', $event->getOccurredAt());
      $message->save();
    });
  }

  /**
   * Records an open and recounts the opens of the message.
   */
  public function onOpened(MessageOpenedEvent $event): void {
    $this->withEngagedMessage($event, 'opens', function (LettermintMessageInterface $message) use ($event): void {
      $is_privacy_open = $event->countsForMetrics() && $event->isPrivacyProxy();
      if ($is_privacy_open && !$this->isSuperseded($event)) {
        $this->setEarliest($message, 'privacy_opened_at', $event->getOccurredAt());
      }
      $opens = $this->humanEngagement($event, 'message', (int) $message->id());
      $message->set('open_count', $opens['count']);
      $message->set('opened_at', $opens['first']);
      $message->save();
    });
  }

  /**
   * Records a click and recounts the clicks of the message and the link.
   */
  public function onClicked(MessageClickedEvent $event): void {
    $this->withEngagedMessage($event, 'clicks', function (LettermintMessageInterface $message) use ($event): void {

      $clicks = $this->humanEngagement($event, 'message', (int) $message->id());
      $message->set('click_count', $clicks['count']);
      $message->set('clicked_at', $clicks['first']);
      $message->save();

      $link_id = $event->getLinkId();
      if ($link_id === NULL) {
        return;
      }
      $link = $this->entityTypeManager
        ->getStorage('lettermint_message_link')
        ->loadUnchanged($link_id);
      if (!$link instanceof LettermintMessageLinkInterface) {
        return;
      }
      $link_clicks = $this->humanEngagement($event, 'link', $link_id);
      $link->set('click_count', $link_clicks['count']);
      $link->set('clicked_at', $link_clicks['first']);
      $link->save();
    });
  }

  /* Messages. */

  /**
   * Runs a callback with the locked message of an event, if it has one.
   *
   * @param \Drupal\lettermint\Event\WebhookEventBase $event
   *   The event.
   * @param \Closure $callback
   *   Gets the message, and saves it itself.
   */
  protected function withMessage(WebhookEventBase $event, \Closure $callback): void {
    $message_id = $event->getMessageEntityId();
    if ($message_id !== NULL) {
      $this->messageLock->withMessage($message_id, $callback);
    }
  }

  /**
   * Runs a callback with the locked message of an open or click that counts.
   *
   * Nothing runs when the event doesn't count or the message doesn't track
   * this kind. A revision that no longer counts still runs the callback, so
   * the recount drops the earlier revision.
   *
   * @param \Drupal\lettermint\Event\WebhookEventBase $event
   *   The open or click event.
   * @param 'opens'|'clicks' $kind
   *   The kind of engagement.
   * @param \Closure $callback
   *   Gets the message, and saves it itself.
   */
  protected function withEngagedMessage(WebhookEventBase $event, string $kind, \Closure $callback): void {

    if (!$event->countsForMetrics() && !$event->hasEarlierRevision()) {
      return;
    }

    $this->withMessage($event, function (LettermintMessageInterface $message) use ($kind, $callback): void {
      $tracked_at_send = $kind === 'opens' ? $message->tracksOpens() : $message->tracksClicks();
      if ($tracked_at_send && $this->trackingPolicy->stillTracked($message)[$kind]) {
        $callback($message);
      }
    });
  }

  /* Delivery status and times. */

  /**
   * Sets the delivery status of the event's message, if it wins.
   */
  protected function updateDeliveryStatus(WebhookEventBase $event, DeliveryStatus $status): void {
    $this->withMessage($event, function (LettermintMessageInterface $message) use ($status): void {
      $this->resolveDeliveryStatus($message, $status);
      $message->save();
    });
  }

  /**
   * Sets the delivery status of a message, if it wins.
   */
  protected function resolveDeliveryStatus(LettermintMessageInterface $message, DeliveryStatus $status): void {
    $message->set('delivery_status', DeliveryStatus::resolve($message->getDeliveryStatus(), $status->value));
  }

  /**
   * Sets the bounce reason from the response of the receiving server.
   *
   * Only when the bounce's status won, so that the reason always belongs to
   * the stored status and a soft bounce keeps a hard bounce's reason.
   *
   * @param \Drupal\lettermint\Entity\LettermintMessageInterface $message
   *   The message, with the resolved delivery status.
   * @param \Drupal\lettermint\DeliveryStatus $status
   *   The status of the bounce.
   * @param array<string, mixed> $data
   *   The data of the bounce event.
   */
  protected function setBounceReason(LettermintMessageInterface $message, DeliveryStatus $status, array $data): void {
    $reason = $data['response']['content'] ?? NULL;
    if ($message->getDeliveryStatus() === $status->value && is_string($reason) && $reason !== '') {
      $message->set('bounce_reason', $reason);
    }
  }

  /**
   * Sets a time field, unless it holds an earlier time.
   */
  protected function setEarliest(FieldableEntityInterface $entity, string $field, int $time): void {
    $current = $entity->get($field)->value;
    if ($current === NULL || $time < (int) $current) {
      $entity->set($field, $time);
    }
  }

  /* Engagement. */

  /**
   * Checks whether a higher revision of the open or click was stored.
   *
   * A revision that arrives late carries an outdated classification, so it
   * must not set the time of the first privacy open.
   */
  protected function isSuperseded(WebhookEventBase $event): bool {
    $tracking_event_id = $event->getTrackingEventId();
    $message_id = $event->getMessageId();
    if (empty($tracking_event_id) || empty($message_id)) {
      return FALSE;
    }
    $count = $this->database
      ->select('lettermint_event', 'e')
      ->condition('e.tracking_event_id', $tracking_event_id)
      ->condition('e.message_id', $message_id)
      ->condition('e.classification_revision', $event->getClassificationRevision(), '>')
      ->countQuery()
      ->execute()
      ->fetchField();
    return $count > 0;
  }

  /**
   * Counts the human opens or clicks of a message or link.
   *
   * The time of the first one is recomputed along with the count, so a
   * revision that no longer counts also takes back its time.
   *
   * The current event is not saved as processed yet and has no message or
   * link reference in the database, so it is included by its envelope ID.
   *
   * @param \Drupal\lettermint\Event\WebhookEventBase $event
   *   The open or click event being processed.
   * @param 'message'|'link' $column
   *   The column that references the counted entity.
   * @param int $id
   *   The ID of the message or link.
   *
   * @return array{count: int, first: int|null}
   *   The number of human opens or clicks and the time of the first one.
   */
  protected function humanEngagement(WebhookEventBase $event, string $column, int $id): array {

    $fields = [
      'id',
      'tracking_event_id',
      'classification_revision',
      'classification',
      'counts_for_metrics',
      'occurred_at',
    ];
    $query = $this->database
      ->select('lettermint_event', 'e')
      ->fields('e', $fields)
      ->condition('e.type', $event->getType());
    $processed = $query->andConditionGroup()
      ->condition('e.' . $column, $id)
      ->condition('e.processed', 1);
    $query->condition($query->orConditionGroup()
      ->condition($processed)
      ->condition('e.event_id', $event->getEventId()));
    $rows = $query->execute()->fetchAll();

    // Lettermint revises the classification of an open or click under the
    // same tracking event ID, so only the highest revision of each counts,
    // with the earliest time among its copies. A row without a tracking
    // event ID counts on its own.
    $latest = [];
    foreach ($rows as $row) {
      $key = (string) $row->tracking_event_id !== '' ? $row->tracking_event_id : 'row-' . $row->id;
      $current = $latest[$key] ?? NULL;
      $revision = (int) $row->classification_revision;
      $current_revision = $current === NULL ? -1 : (int) $current->classification_revision;
      $is_higher = $revision > $current_revision;
      $is_earlier_copy = $revision === $current_revision
        && (int) $row->occurred_at < (int) $current->occurred_at;
      if ($is_higher || $is_earlier_copy) {
        $latest[$key] = $row;
      }
    }

    $times = [];
    foreach ($latest as $row) {
      if ($row->counts_for_metrics && $row->classification !== 'privacy_proxy') {
        $times[] = (int) $row->occurred_at;
      }
    }
    return ['count' => count($times), 'first' => $times ? min($times) : NULL];
  }

}
