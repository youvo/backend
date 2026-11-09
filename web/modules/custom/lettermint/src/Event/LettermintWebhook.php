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
   * Creates the Drupal event of the webhook for a stored event.
   *
   * Each case is named like its event class, without the Event suffix.
   */
  public function event(LettermintEventInterface $event, ?LettermintMessageInterface $message, ?LettermintMessageLinkInterface $link): LettermintWebhookEventBase {
    $class = __NAMESPACE__ . '\\' . $this->name . 'Event';
    return new $class($event, $message, $link);
  }

}
