<?php

declare(strict_types=1);

namespace Drupal\Tests\youvo\Traits;

use Drupal\symfony_mailer\EmailInterface;
use Drupal\symfony_mailer\MailerPlusInterface;
use Drupal\symfony_mailer\Processor\CallbackEmailProcessor;

/**
 * Intercepts every mail of the test process without changing config.
 *
 * Adds processors to the mailer service that send each mail to a test
 * transport instead of the site transport and record it. Requests made
 * with RequestTrait run in the same process and are intercepted as well.
 * The Lettermint message saved for a mail is marked for cleanup.
 */
trait MailInterceptTrait {

  /**
   * The header that holds the UUID of the Lettermint message.
   *
   * The same as TransactionalMessages::METADATA_HEADER, written out so that
   * youvo has no dependency on lettermint_transactional.
   *
   * @see \Drupal\lettermint_transactional\Service\TransactionalMessages::METADATA_HEADER
   */
  const string LETTERMINT_MESSAGE_HEADER = 'X-LM-Metadata-message';

  /**
   * The intercepted mails, one entry per mail.
   *
   * @var array<int, array{tag: string, to: string[], reply_to: string[], subject: string, html: string, auto_submitted: ?string, lettermint_message: ?string}>
   */
  protected array $interceptedMails = [];

  /**
   * The transport DSN the intercepted mails are sent to.
   *
   * A Lettermint host keeps the mails tracked; the null transport ignores it.
   */
  protected string $mailTransportDsn = 'null://smtp.lettermint.co';

  /**
   * Starts intercepting mails.
   *
   * The transport is set before hook_mailer_build(), which decides on it.
   */
  protected function interceptMails(): void {
    $mailer = $this->container->get(MailerPlusInterface::class);
    $mailer->addProcessor(new CallbackEmailProcessor(
      weight: 100,
      id: 'test_mail_transport',
      build: function (EmailInterface $email): void {
        $email->setTransport($this->mailTransportDsn);
      },
    ));
    $mailer->addProcessor(new CallbackEmailProcessor(
      weight: 10000,
      id: 'test_mail_intercept',
      postRender: function (EmailInterface $email): void {
        $this->interceptedMails[] = [
          'tag' => $email->getTag(),
          'to' => array_map(static fn ($address) => $address->getEmail(), $email->getTo()),
          'reply_to' => array_map(static fn ($address) => $address->getEmail(), $email->getReplyTo()),
          'subject' => (string) $email->getSubject(),
          'html' => (string) $email->getHtmlBody(),
          'auto_submitted' => $email->getHeaders()->get('Auto-Submitted')?->getBodyAsString(),
          'lettermint_message' => $email->getHeaders()
            ->getHeaderBody(static::LETTERMINT_MESSAGE_HEADER),
        ];
      },
      postSend: function (EmailInterface $email): void {
        // The message is first saved in hook_mailer_post_send(), which runs
        // before this processor.
        $uuid = $email->getHeaders()
          ->getHeaderBody(static::LETTERMINT_MESSAGE_HEADER);
        if ($uuid === NULL) {
          return;
        }
        $message = $this->container
          ->get('entity.repository')
          ->loadEntityByUuid('lettermint_message', $uuid);
        if ($message !== NULL) {
          $this->markEntityForCleanup($message);
        }
      },
    ));
  }

  /**
   * Makes the following sends fail.
   *
   * The unknown scheme fails before any connection to the host.
   */
  protected function failMails(): void {
    $this->mailTransportDsn = 'fail://smtp.lettermint.co';
  }

}
