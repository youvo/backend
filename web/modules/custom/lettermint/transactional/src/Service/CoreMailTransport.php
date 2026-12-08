<?php

namespace Drupal\lettermint_transactional\Service;

use Drupal\Core\Config\ConfigFactoryInterface;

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
  ) {}

  /**
   * Checks whether the default transport of the site is a Lettermint one.
   *
   * The site's default mail plugin is the Lettermint one, and the host of
   * the mailer DSN it sends through is on Lettermint's domain.
   */
  public function defaultIsLettermint(): bool {
    $config = $this->configFactory->get('system.mail');
    return $config->get('interface.default') === static::MAIL_PLUGIN
      && $this->isLettermintHost((string) $config->get('mailer_dsn.host'));
  }

}
