<?php

namespace Drupal\lettermint_symfony_mailer\Service;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint_campaign\Entity\Topic;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Service\ConfirmationMailerInterface;
use Drupal\symfony_mailer\Address;
use Drupal\symfony_mailer\Attribute\MailerInfo;
use Drupal\symfony_mailer\Component\ComponentMailerBase;
use Drupal\symfony_mailer\EmailInterface;

/**
 * Sends the confirmation mail of a subscription through symfony_mailer.
 *
 * The subject and body come from the mailer policy, so a site words and lays
 * out the mail like its other mails. The service provider gives this class to
 * lettermint_campaign's confirmation mailer service.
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
class SymfonyConfirmationMailer extends ComponentMailerBase implements ConfirmationMailerInterface {

  /**
   * Sends the confirmation mail, or its reminder, to the user's address.
   *
   * The mail's tag is lettermint_campaign.subscription.confirmation or
   * lettermint_campaign.subscription.reminder. symfony_mailer renders it in
   * the address's langcode, the user's preferred one; build() reads the
   * topic label in it.
   */
  public function sendConfirmation(AccountInterface $account, TopicInterface $topic, string $confirm_url, bool $reminder): bool {
    $address = new Address($account->getEmail() ?? '', '', $account->getPreferredLangcode(), $account);
    return $this->newEmail($reminder ? 'reminder' : 'confirmation')
      ->setParam('topic_id', $topic->id())
      ->setVariables([
        'confirm_url' => $confirm_url,
        'reminder' => $reminder,
      ])
      ->setTo($address)
      ->send();
  }

  /**
   * Sets the topic label in the language of the mail.
   *
   * The symfony_mailer module switches to the mail's language only around
   * the build phase, so a label read before send() would be in the sending
   * process's language, such as cron's for the reminder. The topic is loaded
   * again here, under the switched config override language.
   */
  public function build(EmailInterface $email): void {
    $topic = Topic::load($email->getParam('topic_id'));
    $email->setVariable('topic', $topic?->label());
  }

}
