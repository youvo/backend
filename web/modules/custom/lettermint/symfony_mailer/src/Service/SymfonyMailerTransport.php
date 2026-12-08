<?php

namespace Drupal\lettermint_symfony_mailer\Service;

use Drupal\lettermint_transactional\Service\LettermintDomainTrait;
use Drupal\lettermint_transactional\Service\LettermintTransportInterface;
use Drupal\mailer_transport\Entity\Transport;

/**
 * Tells whether the mails of symfony_mailer go through Lettermint.
 */
class SymfonyMailerTransport implements LettermintTransportInterface {

  use LettermintDomainTrait;

  /**
   * Checks whether the mails of a module and key go through Lettermint.
   *
   * Reads the default Transport entity of mailer_transport, which all mails
   * go through unless a mailer policy sets another transport.
   */
  public function sendsThroughLettermint(string $module, string $key): bool {
    return $this->isLettermintDsn(Transport::loadDefault()?->getDsn() ?? '');
  }

}
