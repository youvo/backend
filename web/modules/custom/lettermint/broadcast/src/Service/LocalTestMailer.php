<?php

namespace Drupal\lettermint_broadcast\Service;

use Drupal\Core\Language\LanguageDefault;
use Drupal\Core\Mail\MailManagerInterface;

/**
 * Sends a local test message through Drupal's mail manager.
 *
 * LocalTestMailHooks::mail() sets the sender, subject and body. The setting
 * deliver_tests_locally expects a mail transport other than Lettermint, such
 * as a local mail catcher. Through the Lettermint mail plugin and a Lettermint
 * host, the mail would also be tracked as a transactional message.
 */
class LocalTestMailer implements LocalTestMailerInterface {

  public function __construct(
    protected LanguageDefault $languageDefault,
    protected MailManagerInterface $mailManager,
  ) {}

  /**
   * Sends one message to its recipients in the default language of the site.
   */
  public function send(string $from, array $to, string $subject, string $html, ?string $text): void {
    $params = [
      'from' => $from,
      'subject' => $subject,
      'html' => $html,
      'text' => $text,
    ];
    $langcode = $this->languageDefault->get()->getId();
    $result = $this->mailManager
      ->mail('lettermint_broadcast', 'local_test', implode(', ', $to), $langcode, $params);
    if (!$result['result']) {
      throw new \RuntimeException('The local test message could not be sent.');
    }
  }

}
