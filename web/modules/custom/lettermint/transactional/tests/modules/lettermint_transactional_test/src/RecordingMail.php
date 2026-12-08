<?php

namespace Drupal\lettermint_transactional_test;

use Drupal\Core\Mail\Plugin\Mail\SymfonyMailer;

/**
 * Core's SMTP mail plugin that records the headers and body of the last mail.
 *
 * It records the headers it copies onto the email, so those it skips are left
 * out, and the formatted body.
 *
 * It builds its transport for every mail, so a test can change the mailer
 * DSN between mails.
 *
 * @phpstan-ignore classExtendsInternalClass.classExtendsInternalClass (Test seam.)
 */
class RecordingMail extends SymfonyMailer {

  /**
   * The State key of the headers and body of the last mail.
   */
  const string STATE_KEY = 'lettermint_transactional_test.mail';

  /**
   * Records the headers and body, then sends through a new transport.
   *
   * @param array<string, mixed> $message
   *   The message, as the mail manager passes it to the plugin.
   *
   * @return bool
   *   Whether the mail was sent.
   */
  public function mail(array $message): bool {

    $copied_headers = array_filter(
      $message['headers'],
      static fn (string $name): bool => !in_array(strtolower($name), static::SKIP_HEADERS, TRUE),
      ARRAY_FILTER_USE_KEY,
    );
    // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection
    \Drupal::state()->set(static::STATE_KEY, [
      'headers' => $copied_headers,
      'body' => $message['body'],
    ]);

    $this->mailer = NULL;
    return parent::mail($message);
  }

}
