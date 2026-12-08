<?php

namespace Drupal\lettermint_symfony_mailer;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\lettermint_symfony_mailer\Service\SymfonyMailerTransport;

/**
 * Swaps the Lettermint services for their symfony_mailer versions.
 *
 * A service of the same ID in this module's services.yml would not reliably
 * win over the one of lettermint_transactional, which depends on module order.
 */
class LettermintSymfonyMailerServiceProvider extends ServiceProviderBase {

  /**
   * Makes the transport service read symfony_mailer's default transport.
   */
  public function alter(ContainerBuilder $container): void {
    $container->getDefinition('lettermint_transactional.transport')
      ->setClass(SymfonyMailerTransport::class)
      ->setArguments([]);
  }

}
