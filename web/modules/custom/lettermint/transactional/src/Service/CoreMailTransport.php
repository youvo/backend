<?php

namespace Drupal\lettermint_transactional\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Mail\MailInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\lettermint_transactional\Plugin\Mail\LettermintMail;

/**
 * Tells whether the mails of Drupal's mail manager go through Lettermint.
 */
class CoreMailTransport implements LettermintTransportInterface {

  use LettermintDomainTrait;

  /**
   * The ID of the mail plugin that tracks the mails it sends.
   */
  const string MAIL_PLUGIN = 'lettermint';

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected MailManagerInterface $mailManager,
  ) {}

  /**
   * Checks whether the mails of a module and key go through Lettermint.
   *
   * The mail manager sends them with the Lettermint mail plugin, and the host
   * of the mailer DSN that plugin sends through is on Lettermint's domain.
   */
  public function sendsThroughLettermint(string $module, string $key): bool {
    $host = $this->configFactory->get('system.mail')->get('mailer_dsn.host');
    return $this->sendingPlugin($module, $key) instanceof LettermintMail
      && $this->isLettermintHost((string) $host);
  }

  /**
   * Gets the mail plugin that the mail manager sends a mail with.
   *
   * The mail manager of the contrib module mailsystem wraps a formatting and
   * a sending plugin in an adapter that keeps the sending plugin in its
   * protected property "instanceSender"; the plugin is read from there.
   *
   * @return \Drupal\Core\Mail\MailInterface|null
   *   The sending plugin, or NULL when the mail manager has none.
   */
  protected function sendingPlugin(string $module, string $key): ?MailInterface {

    $instance = $this->mailManager->getInstance([
      'module' => $module,
      'key' => $key,
    ]);
    if ($instance === FALSE) {
      return NULL;
    }

    $read_sender = \Closure::bind(
      static fn (object $adapter): mixed => $adapter->instanceSender ?? NULL,
      NULL,
      $instance::class,
    );
    $sender = $read_sender($instance);
    return $sender instanceof MailInterface ? $sender : $instance;
  }

}
