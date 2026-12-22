<?php

namespace Drupal\lettermint_campaign\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\lettermint\Service\MailRenderContext;
use Drupal\lettermint_campaign\Entity\TopicInterface;

/**
 * Sends the confirmation mail through Drupal's mail manager.
 *
 * ConfirmationMailHooks::mail() words the mail; the keys are
 * "subscription.confirmation" and "subscription.reminder", so the mail tag
 * matches the one of the symfony_mailer path.
 */
class ConfirmationMailer implements ConfirmationMailerInterface {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected MailManagerInterface $mailManager,
    protected MailRenderContext $renderContext,
  ) {}

  /**
   * Sends the confirmation mail, or its reminder, to the user's address.
   *
   * The mail goes out in the user's preferred langcode. The mail manager
   * switches no language, and cron sends the reminder in its own, so the mail
   * is sent in the render context of that langcode: the topic is loaded
   * again in it for its translated label. The account goes with the params,
   * so the Lettermint mail plugin links its message to the user.
   */
  public function sendConfirmation(AccountInterface $account, TopicInterface $topic, string $confirm_url, bool $reminder): bool {
    $langcode = $account->getPreferredLangcode();
    $send = function () use ($account, $topic, $confirm_url, $reminder, $langcode): bool {
      $translated_topic = $this->entityTypeManager
        ->getStorage('lettermint_topic')
        ->load($topic->id()) ?? $topic;
      $params = [
        'account' => $account,
        'topic' => (string) $translated_topic->label(),
        'confirm_url' => $confirm_url,
      ];
      $key = $reminder ? 'subscription.reminder' : 'subscription.confirmation';
      $to = (string) $account->getEmail();
      $result = $this->mailManager
        ->mail('lettermint_campaign', $key, $to, $langcode, $params);
      return (bool) $result['result'];
    };
    return $this->renderContext->run($langcode, $send);
  }

}
