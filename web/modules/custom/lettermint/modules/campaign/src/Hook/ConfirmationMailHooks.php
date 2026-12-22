<?php

namespace Drupal\lettermint_campaign\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Hook implementations that word the confirmation mail of a subscription.
 */
class ConfirmationMailHooks {

  use StringTranslationTrait;

  /**
   * Implements hook_mail().
   *
   * Words the confirmation mail (key "subscription.confirmation") and its
   * reminder (key "subscription.reminder") in the langcode of the mail, with
   * the topic label and the confirmation link from the params.
   */
  #[Hook('mail')]
  public function mail(string $key, array &$message, array $params): void {
    $options = ['langcode' => $message['langcode']];
    $args = ['@topic' => $params['topic']];
    if ($key === 'subscription.reminder') {
      $subject = $this->t('Reminder: please confirm your subscription to @topic', $args, $options);
      $message['body'][] = $this->t('You have not confirmed your subscription to @topic yet. Please confirm it with this link:', $args, $options);
    }
    else {
      $subject = $this->t('Please confirm your subscription to @topic', $args, $options);
      $message['body'][] = $this->t('Thank you for subscribing to @topic. Please confirm it with this link:', $args, $options);
    }
    $message['subject'] = $subject;
    $message['body'][] = $params['confirm_url'];
    $message['body'][] = $this->t('The link is valid for 7 days. If you did not subscribe, ignore this mail.', [], $options);
  }

}
