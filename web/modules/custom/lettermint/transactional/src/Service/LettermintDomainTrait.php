<?php

namespace Drupal\lettermint_transactional\Service;

/**
 * Tells whether a transport host is on Lettermint's domain.
 *
 * @see \Drupal\lettermint_transactional\Service\LettermintTransportInterface
 */
trait LettermintDomainTrait {

  /**
   * Checks whether a transport DSN has its host on Lettermint's domain.
   */
  public function isLettermintDsn(string $dsn): bool {
    return $this->isLettermintHost((string) parse_url($dsn, PHP_URL_HOST));
  }

  /**
   * Checks whether a host is on Lettermint's domain.
   */
  protected function isLettermintHost(string $host): bool {
    $host = strtolower($host);
    return $host === LettermintTransportInterface::LETTERMINT_DOMAIN
      || str_ends_with($host, '.' . LettermintTransportInterface::LETTERMINT_DOMAIN);
  }

}
