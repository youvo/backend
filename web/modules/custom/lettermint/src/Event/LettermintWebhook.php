<?php

namespace Drupal\lettermint\Event;

use Drupal\lettermint\Entity\LettermintEventInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintMessageLinkInterface;

/**
 * The Lettermint webhook types the module dispatches as Drupal events.
 */
enum LettermintWebhook: string {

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

  /**
   * Creates the Drupal event of the webhook for a stored event.
   */
  public function createEvent(LettermintEventInterface $event, ?LettermintMessageInterface $message, ?LettermintMessageLinkInterface $link): LettermintWebhookEventBase {
    return new ($this->eventClass())($event, $message, $link);
  }

}
