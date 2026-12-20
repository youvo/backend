<?php

namespace Drupal\lettermint_transactional\Service;

/**
 * Tells whether the mails of the site go through Lettermint.
 */
interface LettermintTransportInterface {

  /**
   * The domain of Lettermint's SMTP hosts.
   */
  const string LETTERMINT_DOMAIN = 'lettermint.co';

  /**
   * Checks whether the mails of a module and key go through Lettermint.
   *
   * @param string $module
   *   The module that sends the mails.
   * @param string $key
   *   The key of the mails within the module.
   */
  public function sendsThroughLettermint(string $module, string $key): bool;

  /**
   * Checks whether a transport DSN sends its mails through Lettermint.
   *
   * @see \Drupal\lettermint_transactional\Service\LettermintDomainTrait::isLettermintDsn()
   */
  public function isLettermintDsn(string $dsn): bool;

}
