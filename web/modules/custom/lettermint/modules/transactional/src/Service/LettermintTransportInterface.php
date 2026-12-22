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
   * The answer is the mailer's: the mail plugin the mail manager picks for
   * the module and key, or with the Lettermint Symfony Mailer submodule the
   * transport the mailer policies of the tag "module.key" set. Either way,
   * the transport must send through a Lettermint host. Mail-specific choices
   * made while a mail is built are not seen.
   *
   * @param string $module
   *   The module that sends the mails.
   * @param string $key
   *   The key of the mails within the module, as in hook_mail(); for
   *   symfony_mailer, the rest of the tag after the module.
   */
  public function sendsThroughLettermint(string $module, string $key): bool;

  /**
   * Checks whether a transport DSN sends its mails through Lettermint.
   *
   * @see \Drupal\lettermint_transactional\Service\LettermintDomainTrait::isLettermintDsn()
   */
  public function isLettermintDsn(string $dsn): bool;

}
