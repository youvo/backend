<?php

namespace Drupal\lettermint\Event;

/**
 * Maps the Lettermint webhook types to their Drupal event classes.
 */
final class LettermintEvents {

  const array CLASSES = [
    'message.created' => MessageCreatedEvent::class,
    'message.sent' => MessageSentEvent::class,
    'message.delivered' => MessageDeliveredEvent::class,
    'message.soft_bounced' => MessageSoftBouncedEvent::class,
    'message.hard_bounced' => MessageHardBouncedEvent::class,
    'message.failed' => MessageFailedEvent::class,
    'message.suppressed' => MessageSuppressedEvent::class,
    'message.policy_rejected' => MessagePolicyRejectedEvent::class,
    'message.spam_complaint' => MessageSpamComplaintEvent::class,
    'message.unsubscribed' => MessageUnsubscribedEvent::class,
    'message.opened' => MessageOpenedEvent::class,
    'message.clicked' => MessageClickedEvent::class,
    'message.auto_replied' => MessageAutoRepliedEvent::class,
    'suppression.added' => SuppressionAddedEvent::class,
    'suppression.removed' => SuppressionRemovedEvent::class,
  ];

  /**
   * Gets the event class of a webhook type.
   *
   * @return class-string<\Drupal\lettermint\Event\LettermintWebhookEventBase>|null
   *   The class, or NULL for an unknown type.
   */
  public static function classFor(string $type): ?string {
    return static::CLASSES[$type] ?? NULL;
  }

}
