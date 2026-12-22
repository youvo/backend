<?php

namespace Drupal\lettermint_transactional\Plugin\Mail;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Mail\Attribute\Mail;
use Drupal\Core\Mail\MailInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_transactional\Service\LettermintDomainTrait;
use Drupal\lettermint_transactional\Service\TransactionalMessages;
use Drupal\lettermint_transactional\TransactionalMail;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Mime\Address;

/**
 * Sends mails through core's SMTP mail plugin and tracks them.
 *
 * Wraps the mail plugin of core that sends through the mailer DSN of
 * system.mail. When the host of that DSN is on Lettermint's domain, each mail
 * becomes a Lettermint message: its headers go with the mail, and the message
 * is saved as accepted or failed after the send.
 *
 * Only mails of Drupal's mail manager reach this plugin, so a mail is never
 * tracked by another mailer adapter as well.
 *
 * Lettermint bookkeeping must never stop or fail a mail, so every failure is
 * logged and the mail goes on without it.
 */
#[Mail(
  id: self::PLUGIN_ID,
  label: new TranslatableMarkup('Lettermint (tracked SMTP)'),
)]
class LettermintMail implements MailInterface, ContainerFactoryPluginInterface {

  use LettermintDomainTrait;

  /**
   * The ID of this mail plugin.
   */
  const string PLUGIN_ID = 'lettermint';

  /**
   * The ID of core's mail plugin that sends through the mailer DSN.
   */
  const string INNER_PLUGIN_ID = 'symfony_mailer';

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected MailInterface $innerMail,
    protected LoggerInterface $logger,
    protected TimeInterface $time,
    protected TransactionalMessages $transactionalMessages,
  ) {}

  /**
   * Creates the plugin with core's SMTP mail plugin inside.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $mail_manager = $container->get('plugin.manager.mail');
    /** @var \Drupal\Core\Mail\MailInterface $inner_mail */
    $inner_mail = $mail_manager->createInstance(static::INNER_PLUGIN_ID);
    return new static(
      $container->get('config.factory'),
      $inner_mail,
      $container->get('logger.channel.lettermint'),
      $container->get('datetime.time'),
      $container->get('lettermint_transactional.messages'),
    );
  }

  /**
   * Formats the message like core's SMTP mail plugin.
   *
   * @param array<string, mixed> $message
   *   The message, as the mail manager passes it to the plugin.
   *
   * @return array<string, mixed>
   *   The formatted message.
   */
  public function format(array $message): array {
    return $this->innerMail->format($message);
  }

  /**
   * Sends the message through core's SMTP mail plugin and tracks it.
   *
   * @param array<string, mixed> $message
   *   The message, as the mail manager passes it to the plugin.
   *
   * @return bool
   *   Whether core's plugin sent the mail.
   */
  public function mail(array $message): bool {

    $uuid = NULL;
    try {
      $lettermint_message = $this->createMessage($message);
      if ($lettermint_message !== NULL) {
        $headers = $this->headers($lettermint_message);
        $message['headers'] = $headers + $message['headers'];
        $uuid = $lettermint_message->uuid();
      }
    }
    catch (\Throwable $e) {
      $this->logFailure($message, $e);
    }

    $sent = $this->innerMail->mail($message);

    if ($uuid !== NULL) {
      try {
        $request_time = $this->time->getRequestTime();
        $this->transactionalMessages->recordSendResult($uuid, $sent, $request_time);
      }
      catch (\Throwable $e) {
        $this->logFailure($message, $e);
      }
    }
    return $sent;
  }

  /* Transport and mail. */

  /**
   * Builds the Lettermint message of a mail through Lettermint.
   *
   * @param array<string, mixed> $message
   *   The message, as the mail manager passes it to the plugin.
   *
   * @return \Drupal\lettermint\Entity\LettermintMessageInterface|null
   *   The unsaved message, or NULL when the mail is not tracked.
   */
  protected function createMessage(array $message): ?LettermintMessageInterface {
    if (!$this->sendsThroughLettermint()) {
      return NULL;
    }
    $mail = $this->transactionalMail($message);
    return $this->transactionalMessages->create($mail);
  }

  /**
   * Gets the Lettermint headers of a message, with one tags header.
   *
   * The headers of the mail manager are keyed by name, so the tags header
   * goes out once. Tags that don't fit into it are left out of the mail,
   * with a warning; the message still records them.
   *
   * @return array<string, string>
   *   The header values, keyed by header name.
   */
  protected function headers(LettermintMessageInterface $lettermint_message): array {
    $headers = $this->transactionalMessages->headers($lettermint_message);
    $tag_headers = $this->transactionalMessages
      ->tagHeaders($lettermint_message);
    if ($tag_headers) {
      $headers[TransactionalMessages::TAGS_HEADER] = $tag_headers[0];
    }
    if (count($tag_headers) > 1) {
      $this->logger
        ->warning('Tags of the Lettermint message @uuid are left out of the mail: they don\'t fit into one header.', [
          '@uuid' => $lettermint_message->uuid(),
        ]);
    }
    return $headers;
  }

  /**
   * Checks whether the mailer DSN of the site has a Lettermint host.
   */
  protected function sendsThroughLettermint(): bool {
    $host = $this->configFactory->get('system.mail')->get('mailer_dsn.host');
    return $this->isLettermintHost((string) $host);
  }

  /**
   * Describes the message of the mail manager as a mailer-neutral mail.
   *
   * @param array<string, mixed> $message
   *   The message, as the mail manager passes it to the plugin.
   */
  protected function transactionalMail(array $message): TransactionalMail {
    $headers = array_change_key_case($message['headers']);
    $account = $message['params']['account'] ?? NULL;
    return new TransactionalMail(
      $message['module'],
      $message['key'],
      $this->addresses($message['to']),
      $this->addresses($headers['cc'] ?? ''),
      $this->addresses($headers['bcc'] ?? ''),
      $account instanceof AccountInterface && $account->isAuthenticated() ? $account : NULL,
      $message['params'],
      $message['langcode'],
    );
  }

  /**
   * Gets the plain addresses of an address list.
   *
   * Splits the list like core's mail plugin, by commas outside double quotes.
   *
   * @param string $list
   *   The comma separated addresses, each possibly with a display name.
   *
   * @return list<string>
   *   The email addresses.
   */
  protected function addresses(string $list): array {
    $emails = [];
    foreach (str_getcsv($list, escape: '\\') as $entry) {
      $entry = trim((string) $entry);
      if ($entry !== '') {
        $emails[] = Address::create($entry)->getAddress();
      }
    }
    return $emails;
  }

  /* Logging. */

  /**
   * Logs a failure of the bookkeeping.
   *
   * Leaves out the exception message: a failed query lists its arguments,
   * and those include the recipient address.
   *
   * @param array<string, mixed> $message
   *   The message, as the mail manager passes it to the plugin.
   * @param \Throwable $e
   *   The failure.
   */
  protected function logFailure(array $message, \Throwable $e): void {
    $this->logger
      ->error('Lettermint bookkeeping failed for the mail @mail: @class in @file:@line.', [
        '@mail' => $message['id'],
        '@class' => $e::class,
        '@file' => $e->getFile(),
        '@line' => $e->getLine(),
      ]);
  }

}
