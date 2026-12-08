<?php

namespace Drupal\lettermint_symfony_mailer;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\lettermint_symfony_mailer\Service\SymfonyCheckMailer;
use Drupal\lettermint_symfony_mailer\Service\SymfonyConfirmationMailer;
use Drupal\lettermint_symfony_mailer\Service\SymfonyLocalTestMailer;
use Drupal\lettermint_symfony_mailer\Service\SymfonyMailerTransport;

/**
 * Swaps the Lettermint services for their symfony_mailer versions.
 *
 * A service of the same ID in this module's services.yml would not reliably
 * win over the one of the other Lettermint modules, which depends on module
 * order.
 */
class LettermintSymfonyMailerServiceProvider extends ServiceProviderBase {

  /**
   * Makes the Lettermint services send and read through symfony_mailer.
   *
   * The transport service reads symfony_mailer's default transport. When
   * lettermint_campaign is installed, its confirmation mailer sends through
   * the mailer policy, when lettermint_checks is installed, its check mailer
   * sends through symfony_mailer, and when lettermint_broadcast is installed,
   * its local test mailer sends through the Symfony mailer service. Core runs
   * alter() in a compiler pass that is registered before symfony_mailer's
   * MailerPass, so that pass still finds #[MailerInfo] on the swapped class
   * and sets its base tag;
   * autowiring fills in the other arguments.
   */
  public function alter(ContainerBuilder $container): void {

    $container->getDefinition('lettermint_transactional.transport')
      ->setClass(SymfonyMailerTransport::class)
      ->setArguments([]);

    if ($container->hasDefinition('lettermint_campaign.confirmation_mailer')) {
      $container->getDefinition('lettermint_campaign.confirmation_mailer')
        ->setClass(SymfonyConfirmationMailer::class)
        ->setArguments([])
        ->setAutowired(TRUE);
    }

    if ($container->hasDefinition('lettermint_checks.check_mailer')) {
      $container->getDefinition('lettermint_checks.check_mailer')
        ->setClass(SymfonyCheckMailer::class)
        ->setArguments([])
        ->setAutowired(TRUE);
    }

    if ($container->hasDefinition('lettermint_broadcast.local_test_mailer')) {
      $container->getDefinition('lettermint_broadcast.local_test_mailer')
        ->setClass(SymfonyLocalTestMailer::class)
        ->setArguments([])
        ->setAutowired(TRUE);
    }
  }

}
