<?php

namespace Drupal\lettermint_campaign\Service;

use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;

/**
 * Sends the confirmation mail through Drupal's mail manager.
 *
 * ConfirmationMailHooks::mail() words the mail; the keys are "confirmation"
 * and "reminder".
 */
class ConfirmationMailer implements ConfirmationMailerInterface {

  public function __construct(
    protected MailManagerInterface $mailManager,
  ) {}

  /**
   * Sends the confirmation mail, or its reminder, to the user's address.
   *
   * The mail goes out in the user's preferred langcode. The account goes
   * with the params, so the Lettermint mail plugin links its message to the
   * user.
   */
  public function sendConfirmation(AccountInterface $account, TopicInterface $topic, string $confirm_url, bool $reminder): bool {
    $params = [
      'account' => $account,
      'topic' => (string) $topic->label(),
      'confirm_url' => $confirm_url,
    ];
    $key = $reminder ? 'reminder' : 'confirmation';
    $to = (string) $account->getEmail();
    $langcode = $account->getPreferredLangcode();
    $result = $this->mailManager
      ->mail('lettermint_campaign', $key, $to, $langcode, $params);
    return (bool) $result['result'];
  }

}
