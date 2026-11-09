<?php

namespace Drupal\lettermint\Event;

/**
 * The Lettermint webhook types the module dispatches as Drupal events.
 */
enum LettermintEventType: string {

  case MessageCreated = 'message.created';
  case MessageSent = 'message.sent';
  case MessageDelivered = 'message.delivered';
  case MessageSoftBounced = 'message.soft_bounced';
  case MessageHardBounced = 'message.hard_bounced';
  case MessageFailed = 'message.failed';
  case MessageSuppressed = 'message.suppressed';
  case MessagePolicyRejected = 'message.policy_rejected';
  case MessageSpamComplaint = 'message.spam_complaint';
  case MessageUnsubscribed = 'message.unsubscribed';
  case MessageOpened = 'message.opened';
  case MessageClicked = 'message.clicked';
  case MessageAutoReplied = 'message.auto_replied';
  case SuppressionAdded = 'suppression.added';
  case SuppressionRemoved = 'suppression.removed';

  /**
   * Gets the Drupal event class of the type.
   *
   * @return class-string<\Drupal\lettermint\Event\LettermintWebhookEventBase>
   *   The event class.
   */
  public function eventClass(): string {
    return match ($this) {
      self::MessageCreated => MessageCreatedEvent::class,
      self::MessageSent => MessageSentEvent::class,
      self::MessageDelivered => MessageDeliveredEvent::class,
      self::MessageSoftBounced => MessageSoftBouncedEvent::class,
      self::MessageHardBounced => MessageHardBouncedEvent::class,
      self::MessageFailed => MessageFailedEvent::class,
      self::MessageSuppressed => MessageSuppressedEvent::class,
      self::MessagePolicyRejected => MessagePolicyRejectedEvent::class,
      self::MessageSpamComplaint => MessageSpamComplaintEvent::class,
      self::MessageUnsubscribed => MessageUnsubscribedEvent::class,
      self::MessageOpened => MessageOpenedEvent::class,
      self::MessageClicked => MessageClickedEvent::class,
      self::MessageAutoReplied => MessageAutoRepliedEvent::class,
      self::SuppressionAdded => SuppressionAddedEvent::class,
      self::SuppressionRemoved => SuppressionRemovedEvent::class,
    };
  }

}
