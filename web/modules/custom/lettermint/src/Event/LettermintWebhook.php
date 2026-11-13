<?php

namespace Drupal\lettermint\Event;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The Lettermint webhook types the module dispatches as Drupal events.
 */
enum LettermintWebhook: string {

  // In the order of the Lettermint dashboard.
  case MessageCreated = 'message.created';
  case MessageSent = 'message.sent';
  case MessageDelivered = 'message.delivered';
  case MessageAutoReplied = 'message.auto_replied';
  case MessageHardBounced = 'message.hard_bounced';
  case MessageSoftBounced = 'message.soft_bounced';
  case MessageFailed = 'message.failed';
  case MessageSuppressed = 'message.suppressed';
  case MessagePolicyRejected = 'message.policy_rejected';
  case MessageOpened = 'message.opened';
  case MessageClicked = 'message.clicked';
  case MessageUnsubscribed = 'message.unsubscribed';
  case MessageSpamComplaint = 'message.spam_complaint';
  case SuppressionAdded = 'suppression.added';
  case SuppressionRemoved = 'suppression.removed';

  /**
   * Gets the group of the webhook.
   */
  public function group(): LettermintWebhookGroup {
    return match ($this) {
      static::MessageOpened,
      static::MessageClicked,
      static::MessageUnsubscribed,
      static::MessageSpamComplaint => LettermintWebhookGroup::Engagement,
      static::SuppressionAdded, static::SuppressionRemoved => LettermintWebhookGroup::Suppressions,
      default => LettermintWebhookGroup::Delivery,
    };
  }

  /**
   * Describes the webhook, in the words of the Lettermint dashboard.
   */
  public function description(): TranslatableMarkup {
    return match ($this) {
      static::MessageCreated => new TranslatableMarkup('Message accepted by Lettermint'),
      static::MessageSent => new TranslatableMarkup('Handed off to destination server'),
      static::MessageDelivered => new TranslatableMarkup('Successfully delivered'),
      static::MessageAutoReplied => new TranslatableMarkup('Recipient sent an automatic reply'),
      static::MessageHardBounced => new TranslatableMarkup('Permanently bounced'),
      static::MessageSoftBounced => new TranslatableMarkup('Temporarily bounced'),
      static::MessageFailed => new TranslatableMarkup('Sending failed'),
      static::MessageSuppressed => new TranslatableMarkup('Blocked by suppression list'),
      static::MessagePolicyRejected => new TranslatableMarkup('Rejected by policy'),
      static::MessageOpened => new TranslatableMarkup('Recipient opened the email'),
      static::MessageClicked => new TranslatableMarkup('Recipient clicked a link'),
      static::MessageUnsubscribed => new TranslatableMarkup('Recipient unsubscribed'),
      static::MessageSpamComplaint => new TranslatableMarkup('Marked as spam'),
      static::SuppressionAdded => new TranslatableMarkup('Suppression affecting this route added'),
      static::SuppressionRemoved => new TranslatableMarkup('Suppression affecting this route removed'),
    };
  }

  /**
   * Gets the Drupal event class of the webhook.
   *
   * Each case is named like its event class, without the Event suffix.
   *
   * @return class-string<\Drupal\lettermint\Event\LettermintWebhookEventBase>
   *   The event class.
   */
  public function eventClass(): string {
    return __NAMESPACE__ . '\\' . $this->name . 'Event';
  }

}
