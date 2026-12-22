<?php

namespace Drupal\youvo_lettermint\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\user\UserInterface;

/**
 * Hook implementations that respect the consent of users to mail tracking.
 */
class TrackingHooks {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_lettermint_message_tracking_alter().
   *
   * A user who withdrew the consent to mail tracking is not tracked, in every
   * mail. Users who never chose count as tracked, so an empty field does not
   * switch tracking off.
   */
  #[Hook('lettermint_message_tracking_alter')]
  public function lettermintMessageTrackingAlter(array &$tracking, LettermintMessageInterface $message): void {

    $user_id = $message->getUserId();
    if ($user_id === NULL) {
      return;
    }

    $user = $this->entityTypeManager->getStorage('user')->load($user_id);
    if (!$user instanceof UserInterface || !$user->hasField('field_mail_tracking')) {
      return;
    }

    $mail_tracking = $user->get('field_mail_tracking');
    if (!$mail_tracking->isEmpty() && !$mail_tracking->value) {
      $tracking = ['opens' => FALSE, 'clicks' => FALSE];
    }
  }

}
