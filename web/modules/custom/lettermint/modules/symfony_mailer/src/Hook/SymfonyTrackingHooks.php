<?php

namespace Drupal\lettermint_symfony_mailer\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\lettermint_transactional\Service\LettermintTransportInterface;
use Drupal\lettermint_transactional\Service\TransactionalMessages;
use Drupal\lettermint_transactional\TransactionalMail;
use Drupal\mailer_transport\Entity\Transport;
use Drupal\symfony_mailer\EmailInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hook implementations that track the mails of symfony_mailer.
 *
 * Only mails sent through a Lettermint transport are tracked. The transport
 * is resolved when the message is built, by hook_mailer_build() at the
 * default weight: a transport set by a mailer policy or by a build callback
 * with a lower weight is seen, one set later is not.
 *
 * Lettermint bookkeeping must never stop or fail a mail, so every failure is
 * logged and the mail goes on without it.
 */
class SymfonyTrackingHooks {

  /**
   * The header that holds the transport DSN or ID of the email.
   *
   * @see \Drupal\mailer_transport\MultiTransport::send()
   */
  const string TRANSPORT_HEADER = 'X-Transport';

  public function __construct(
    #[Autowire(service: 'logger.channel.lettermint')]
    protected LoggerInterface $logger,
    protected TimeInterface $time,
    protected TransactionalMessages $transactionalMessages,
    protected LettermintTransportInterface $transport,
  ) {}

  /**
   * Implements hook_mailer_build().
   *
   * Builds the message of the email and adds the Lettermint headers.
   */
  #[Hook('mailer_build')]
  public function mailerBuild(EmailInterface $email): void {
    try {
      if (!$this->sendsThroughLettermint($email)) {
        return;
      }
      $mail = $this->transactionalMail($email);
      $message = $this->transactionalMessages->create($mail);
      if ($message === NULL) {
        return;
      }
      $headers = $this->transactionalMessages->headers($message);
      foreach ($headers as $name => $value) {
        $email->addTextHeader($name, $value);
      }
      // Lettermint reads every tags header, so all tags go out.
      $tag_headers = $this->transactionalMessages->tagHeaders($message);
      foreach ($tag_headers as $value) {
        $email->addTextHeader(TransactionalMessages::TAGS_HEADER, $value);
      }
    }
    catch (\Throwable $e) {
      $this->logFailure($email, $e);
    }
  }

  /**
   * Implements hook_mailer_post_send().
   *
   * Saves the message of the email as accepted or failed.
   */
  #[Hook('mailer_post_send')]
  public function mailerPostSend(EmailInterface $email): void {
    try {
      $uuid = $email->getHeaders()
        ->getHeaderBody(TransactionalMessages::METADATA_HEADER);
      if ($uuid === NULL) {
        return;
      }
      $sent = $email->getError() === '';
      $request_time = $this->time->getRequestTime();
      $this->transactionalMessages->recordSendResult($uuid, $sent, $request_time);
    }
    catch (\Throwable $e) {
      $this->logFailure($email, $e);
    }
  }

  /* Transport and mail. */

  /**
   * Checks whether the email goes through a Lettermint transport.
   *
   * Resolves the transport like MultiTransport::send(): the header holds a
   * DSN when it contains a colon, otherwise the ID of a transport, and no
   * header means the default transport.
   *
   * @see \Drupal\mailer_transport\MultiTransport::send()
   */
  protected function sendsThroughLettermint(EmailInterface $email): bool {
    // EmailInterface::getTransport() fails without the header.
    $dsn = $email->getHeaders()->getHeaderBody(static::TRANSPORT_HEADER) ?? '';
    if (!str_contains($dsn, ':')) {
      $transport = $dsn ? Transport::load($dsn) : Transport::loadDefault();
      $dsn = $transport?->getDsn() ?? '';
    }
    return $this->transport->isLettermintDsn($dsn);
  }

  /**
   * Describes the email as a mailer-neutral mail.
   *
   * The tag of the email holds module and key, split at its first dot.
   */
  protected function transactionalMail(EmailInterface $email): TransactionalMail {
    [$module, $key] = explode('.', $email->getTag(), 2) + [1 => ''];
    $account = $email->getAccount();
    return new TransactionalMail(
      $module,
      $key,
      $this->addresses($email->getTo()),
      $this->addresses($email->getCc()),
      $this->addresses($email->getBcc()),
      $account->isAuthenticated() ? $account : NULL,
      $email->getParams(),
      $email->getLangcode(),
    );
  }

  /**
   * Gets the plain addresses of a list of addresses.
   *
   * @param \Drupal\symfony_mailer\AddressInterface[] $addresses
   *   The addresses.
   *
   * @return list<string>
   *   The email addresses.
   */
  protected function addresses(array $addresses): array {
    $emails = [];
    foreach ($addresses as $address) {
      $emails[] = $address->getEmail();
    }
    return $emails;
  }

  /* Logging. */

  /**
   * Logs a failure of the bookkeeping.
   *
   * Leaves out the exception message: a failed query lists its arguments,
   * and those include the recipient address.
   */
  protected function logFailure(EmailInterface $email, \Throwable $e): void {
    $this->logger
      ->error('Lettermint bookkeeping failed for the mail @tag: @class in @file:@line.', [
        '@tag' => $email->getTag(),
        '@class' => $e::class,
        '@file' => $e->getFile(),
        '@line' => $e->getLine(),
      ]);
  }

}
