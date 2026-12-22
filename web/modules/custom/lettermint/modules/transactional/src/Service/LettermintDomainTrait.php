<?php

namespace Drupal\lettermint_transactional\Service;

/**
 * Tells whether a transport host is on Lettermint's domain.
 *
 * @see \Drupal\lettermint_transactional\Service\LettermintTransportInterface
 */
trait LettermintDomainTrait {

  /**
   * Checks whether a transport DSN sends its mails through Lettermint.
   *
   * A plain DSN does when its host is on Lettermint's domain. Of Symfony's
   * failover() DSN only the first member counts, since it carries the mails
   * unless it fails. A roundrobin() DSN starts at a random member, so all its
   * members must be Lettermint. Nested failover() or roundrobin() members
   * don't count.
   */
  public function isLettermintDsn(string $dsn): bool {

    if (!preg_match('/^(failover|roundrobin)\((.*)\)/', trim($dsn), $matches)) {
      return $this->isLettermintHost((string) parse_url($dsn, PHP_URL_HOST));
    }

    $members = preg_split('/\s+/', trim($matches[2]));
    if ($matches[1] === 'failover') {
      return $this->isLettermintDsn($members[0]);
    }
    foreach ($members as $member) {
      if (!$this->isLettermintDsn($member)) {
        return FALSE;
      }
    }
    return TRUE;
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
