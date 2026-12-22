<?php

namespace Drupal\lettermint_symfony_mailer\Service;

use Drupal\lettermint_transactional\Service\LettermintDomainTrait;
use Drupal\lettermint_transactional\Service\LettermintTransportInterface;
use Drupal\mailer_policy\Entity\MailerPolicy;
use Drupal\mailer_transport\Entity\Transport;

/**
 * Tells whether the mails of symfony_mailer go through Lettermint.
 */
class SymfonyMailerTransport implements LettermintTransportInterface {

  use LettermintDomainTrait;

  /**
   * Checks whether the mails of a module and key go through Lettermint.
   *
   * The mails are those of the symfony_mailer tag "module.key", or "module"
   * without a key. Their transport is the one the mailer policies of the tag
   * and its parents set, as symfony_mailer inherits them, otherwise the
   * default transport. The DSN of that transport must send through
   * Lettermint. Without building a mail, two things are not seen: a policy of
   * a single entity, and a transport that a build callback sets.
   */
  public function sendsThroughLettermint(string $module, string $key): bool {
    $tag = $key === '' ? $module : $module . '.' . $key;
    $policy_config = MailerPolicy::loadInheritedConfig($tag);
    $transport_id = $policy_config['email_transport']['value'] ?? NULL;
    $transport = is_string($transport_id)
      ? Transport::load($transport_id)
      : Transport::loadDefault();
    return $this->isLettermintDsn($transport?->getDsn() ?? '');
  }

}
