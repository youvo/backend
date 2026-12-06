<?php

namespace Drupal\lettermint_campaign\Mailer;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\symfony_mailer\Address;
use Drupal\symfony_mailer\Attribute\MailerInfo;
use Drupal\symfony_mailer\Component\ComponentMailerBase;

/**
 * Sends the mail that asks to confirm a subscription, and its reminder.
 *
 * The subject and body come from the mailer policy, so a site words and lays
 * out the mail like its other mails.
 */
#[MailerInfo(
  base_tag: 'lettermint_campaign.subscription',
  label: new TranslatableMarkup('Lettermint subscription'),
  sub_defs: [
    'confirmation' => new TranslatableMarkup('Confirmation'),
    'reminder' => new TranslatableMarkup('Reminder to confirm'),
  ],
  required_config: ['email_subject', 'email_body'],
  variables: [
    'topic' => new TranslatableMarkup('Label of the topic'),
    'confirm_url' => new TranslatableMarkup('Link that confirms the subscription'),
    'reminder' => new TranslatableMarkup('Whether this is the reminder'),
  ],
)]
class ConfirmationMailer extends ComponentMailerBase {

  /**
   * Sends the confirmation mail, or its reminder, to the user's address.
   */
  public function sendConfirmation(AccountInterface $account, TopicInterface $topic, string $confirm_url, bool $reminder): bool {
    $address = new Address($account->getEmail() ?? '', '', $account->getPreferredLangcode(), $account);
    return $this->newEmail($reminder ? 'reminder' : 'confirmation')
      ->setVariables([
        'topic' => $topic->label(),
        'confirm_url' => $confirm_url,
        'reminder' => $reminder,
      ])
      ->setTo($address)
      ->send();
  }

}
