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
   * Checks whether the default transport of the site is a Lettermint one.
   */
  public function defaultIsLettermint(): bool;

  /**
   * Checks whether a transport DSN has its host on Lettermint's domain.
   */
  public function isLettermintDsn(string $dsn): bool;

}
