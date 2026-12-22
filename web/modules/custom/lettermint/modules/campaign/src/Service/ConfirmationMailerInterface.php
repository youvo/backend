<?php

namespace Drupal\lettermint_campaign\Service;

use Drupal\Core\Session\AccountInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;

/**
 * Sends the mail that asks to confirm a subscription, and its reminder.
 */
interface ConfirmationMailerInterface {

  /**
   * Sends the confirmation mail, or its reminder, to the user's address.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user who subscribed.
   * @param \Drupal\lettermint_campaign\Entity\TopicInterface $topic
   *   The topic of the subscription.
   * @param string $confirm_url
   *   The absolute link that confirms the subscription.
   * @param bool $reminder
   *   Whether this is the reminder.
   *
   * @return bool
   *   Whether the mail was sent.
   */
  public function sendConfirmation(AccountInterface $account, TopicInterface $topic, string $confirm_url, bool $reminder): bool;

}
