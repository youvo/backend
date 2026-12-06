<?php

namespace Drupal\lettermint\EventSubscriber;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\lettermint\DeliveryStatus;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintMessageLinkInterface;
use Drupal\lettermint\Event\LettermintWebhookEventBase;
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
use Drupal\lettermint\Service\TrackingPolicy;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Writes delivery state, times and engagement counts onto messages and links.
 *
 * Webhooks arrive late, out of order and repeated, so every write keeps the
 * earliest time, lets the stronger delivery status win and recounts opens and
 * clicks from the stored events instead of adding one.
 */
class MessageAccumulatorSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected Connection $database,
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
    $message = $this->loadMessage($event);
    if (empty($message_id) || $message === NULL) {
      return;
    }

    $status = $message->getStatus();
    if ($status === LettermintMessageInterface::STATUS_OUTCOME_UNKNOWN) {
      $message->markAccepted($message_id, $event->getOccurredAt())->save();
      return;
    }
    if (empty($message->getMessageId())) {
      $message->setMessageId($message_id)->save();
    }
  }

  /**
   * Records a delivery.
   */
  public function onDelivered(MessageDeliveredEvent $event): void {
    $message = $this->loadMessage($event);
    if ($message === NULL) {
      return;
    }
    $this->setEarliest($message, 'delivered_at', $event->getOccurredAt());
    $this->resolveDeliveryStatus($message, DeliveryStatus::Delivered);
    $message->save();
  }

  /**
   * Records a soft bounce.
   */
  public function onSoftBounced(MessageSoftBouncedEvent $event): void {
    $message = $this->loadMessage($event);
    if ($message === NULL) {
      return;
    }
    $this->resolveDeliveryStatus($message, DeliveryStatus::SoftBounced);
    $this->setBounceReason($message, DeliveryStatus::SoftBounced, $event->getData());
    $message->save();
  }

  /**
   * Records a hard bounce.
   */
  public function onHardBounced(MessageHardBouncedEvent $event): void {
    $message = $this->loadMessage($event);
    if ($message === NULL) {
      return;
    }
    $this->setEarliest($message, 'hard_bounced_at', $event->getOccurredAt());
    $this->resolveDeliveryStatus($message, DeliveryStatus::HardBounced);
    $this->setBounceReason($message, DeliveryStatus::HardBounced, $event->getData());
    $message->save();
  }

  /**
   * Records a failed delivery.
   */
  public function onFailed(MessageFailedEvent $event): void {
    $this->updateDeliveryStatus($event, DeliveryStatus::Failed);
  }

  /**
   * Records a delivery to a suppressed address.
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
    $message = $this->loadMessage($event);
    if ($message === NULL) {
      return;
    }
    $this->setEarliest($message, 'spam_complaint_at', $event->getOccurredAt());
    $message->save();
  }

  /**
   * Records an unsubscription; the delivery status stays.
   */
  public function onUnsubscribed(MessageUnsubscribedEvent $event): void {
    $message = $this->loadMessage($event);
    if ($message === NULL) {
      return;
    }
    $this->setEarliest($message, 'unsubscribed_at', $event->getOccurredAt());
    $message->save();
  }

  /**
   * Records an open and recounts the opens of the message.
   */
  public function onOpened(MessageOpenedEvent $event): void {

    $message = $this->loadEngagedMessage($event, 'opens');
    if ($message === NULL) {
      return;
    }

    if (!$this->isSuperseded($event)) {
      $field = $event->isPrivacyProxy() ? 'privacy_opened_at' : 'opened_at';
      $this->setEarliest($message, $field, $event->getOccurredAt());
    }
    $message->set('open_count', $this->countHuman($event, 'message', (int) $message->id()));
    $message->save();
  }

  /**
   * Records a click and recounts the clicks of the message and the link.
   */
  public function onClicked(MessageClickedEvent $event): void {

    $message = $this->loadEngagedMessage($event, 'clicks');
    if ($message === NULL) {
      return;
    }

    $superseded = $this->isSuperseded($event);
    if (!$superseded) {
      $this->setEarliest($message, 'clicked_at', $event->getOccurredAt());
    }
    $message->set('click_count', $this->countHuman($event, 'message', (int) $message->id()));
    $message->save();

    $link_id = $event->getLinkId();
    if ($link_id === NULL) {
      return;
    }
    $link = $this->entityTypeManager->getStorage('lettermint_message_link')->loadUnchanged($link_id);
    if (!$link instanceof LettermintMessageLinkInterface) {
      return;
    }
    if (!$superseded) {
      $this->setEarliest($link, 'clicked_at', $event->getOccurredAt());
    }
    $link->set('click_count', $this->countHuman($event, 'link', $link_id));
    $link->save();
  }

  /**
   * Loads the current state of the event's message.
   */
  protected function loadMessage(LettermintWebhookEventBase $event): ?LettermintMessageInterface {
    $message_id = $event->getMessageEntityId();
    if ($message_id === NULL) {
      return NULL;
    }
    $message = $this->entityTypeManager->getStorage('lettermint_message')->loadUnchanged($message_id);
    return $message instanceof LettermintMessageInterface ? $message : NULL;
  }

  /**
   * Loads the message of an open or click that counts.
   *
   * @param \Drupal\lettermint\Event\LettermintWebhookEventBase $event
   *   The open or click event.
   * @param 'opens'|'clicks' $kind
   *   The kind of engagement.
   *
   * @return \Drupal\lettermint\Entity\LettermintMessageInterface|null
   *   The message, or NULL when the event doesn't count or the message
   *   doesn't track this kind.
   */
  protected function loadEngagedMessage(LettermintWebhookEventBase $event, string $kind): ?LettermintMessageInterface {

    if (!$event->countsForMetrics()) {
      return NULL;
    }
    $message = $this->loadMessage($event);
    if ($message === NULL) {
      return NULL;
    }

    $tracked_at_send = $kind === 'opens' ? $message->tracksOpens() : $message->tracksClicks();
    if (!$tracked_at_send || !$this->trackingPolicy->stillTracked($message)[$kind]) {
      return NULL;
    }
    return $message;
  }

  /**
   * Sets the delivery status of the event's message, if it wins.
   */
  protected function updateDeliveryStatus(LettermintWebhookEventBase $event, DeliveryStatus $status): void {
    $message = $this->loadMessage($event);
    if ($message === NULL) {
      return;
    }
    $this->resolveDeliveryStatus($message, $status);
    $message->save();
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

  /**
   * Checks whether a higher revision of the open or click was stored.
   *
   * A revision that arrives late carries an outdated classification, so it
   * must not set the time of the first open or click.
   */
  protected function isSuperseded(LettermintWebhookEventBase $event): bool {
    $tracking_event_id = $event->getTrackingEventId();
    $message_id = $event->getMessageId();
    if (empty($tracking_event_id) || empty($message_id)) {
      return FALSE;
    }
    $count = $this->database->select('lettermint_event', 'e')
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
   * The current event is not saved as processed yet and has no message or
   * link reference in the database, so it is included by its envelope ID.
   *
   * @param \Drupal\lettermint\Event\LettermintWebhookEventBase $event
   *   The open or click event being processed.
   * @param 'message'|'link' $column
   *   The column that references the counted entity.
   * @param int $id
   *   The ID of the message or link.
   */
  protected function countHuman(LettermintWebhookEventBase $event, string $column, int $id): int {

    $query = $this->database->select('lettermint_event', 'e')
      ->fields('e', ['id', 'tracking_event_id', 'classification_revision', 'classification', 'counts_for_metrics'])
      ->condition('e.type', $event->getType());
    $processed = $query->andConditionGroup()
      ->condition('e.' . $column, $id)
      ->condition('e.processed', 1);
    $query->condition($query->orConditionGroup()
      ->condition($processed)
      ->condition('e.event_id', $event->getEventId()));
    $rows = $query->execute()->fetchAll();

    // Lettermint revises the classification of an open or click under the
    // same tracking event ID, so only the highest revision of each counts. A
    // row without a tracking event ID counts on its own.
    $latest = [];
    foreach ($rows as $row) {
      $key = (string) $row->tracking_event_id !== '' ? $row->tracking_event_id : 'row-' . $row->id;
      if (!isset($latest[$key]) || (int) $row->classification_revision > (int) $latest[$key]->classification_revision) {
        $latest[$key] = $row;
      }
    }

    $count = 0;
    foreach ($latest as $row) {
      if ($row->counts_for_metrics && $row->classification !== 'privacy_proxy') {
        $count++;
      }
    }
    return $count;
  }

}
