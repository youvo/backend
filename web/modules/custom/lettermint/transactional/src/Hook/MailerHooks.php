<?php

namespace Drupal\lettermint_transactional\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\lettermint_transactional\Service\TransactionalMessages;
use Drupal\symfony_mailer\EmailInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hook implementations that track the mails of the site.
 *
 * Lettermint bookkeeping must never stop or fail a mail, so every failure is
 * logged and the mail goes on without it.
 */
class MailerHooks {

  public function __construct(
    #[Autowire(service: 'logger.channel.lettermint')]
    protected LoggerInterface $logger,
    protected TimeInterface $time,
    protected TransactionalMessages $transactionalMessages,
  ) {}

  /**
   * Implements hook_mailer_build().
   *
   * Builds the message of the email and adds the Lettermint headers.
   */
  #[Hook('mailer_build')]
  public function mailerBuild(EmailInterface $email): void {
    try {
      $message = $this->transactionalMessages->create($email);
      if ($message !== NULL) {
        $this->transactionalMessages->addHeaders($email, $message);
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
      $request_time = $this->time->getRequestTime();
      $this->transactionalMessages->markSent($email, $request_time);
    }
    catch (\Throwable $e) {
      $this->logFailure($email, $e);
    }
  }

  /**
   * Logs a failure of the bookkeeping.
   *
   * Leaves out the exception message: a failed query lists its arguments,
   * and those include the recipient address.
   */
  protected function logFailure(EmailInterface $email, \Throwable $e): void {
    $this->logger->error('Lettermint bookkeeping failed for the mail @tag: @class in @file:@line.', [
      '@tag' => $email->getTag(),
      '@class' => $e::class,
      '@file' => $e->getFile(),
      '@line' => $e->getLine(),
    ]);
  }

}
