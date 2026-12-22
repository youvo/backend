<?php

namespace Drupal\lettermint_symfony_mailer\Service;

use Drupal\lettermint_broadcast\Service\LocalTestMailerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * Sends a local test message through the site's Symfony mailer.
 *
 * The message keeps its HTML body. The service provider gives this class to
 * lettermint_broadcast's local test mailer service.
 */
class SymfonyLocalTestMailer implements LocalTestMailerInterface {

  public function __construct(
    protected MailerInterface $mailer,
  ) {}

  /**
   * Sends one message as an HTML email.
   */
  public function send(string $from, array $to, string $subject, string $html, ?string $text): void {
    $email = (new Email())
      ->from($from)
      ->to(...$to)
      ->subject($subject)
      ->html($html);
    if ($text !== NULL) {
      $email->text($text);
    }
    $this->mailer->send($email);
  }

}
