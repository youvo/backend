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
   * Checks whether the default transport of the site is a Lettermint one.
   *
   * The default transport is the default Transport entity of
   * mailer_transport.
   */
  public function defaultIsLettermint(): bool {
    return $this->isLettermintDsn(Transport::loadDefault()?->getDsn() ?? '');
  }

}
