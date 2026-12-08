<?php

namespace Drupal\lettermint_checks\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_checks\Mailer\CheckMailer;
use Drupal\symfony_mailer\EmailInterface;

/**
 * Hook implementations that flag the messages of check mails.
 */
class CheckMailHooks {

  /**
   * Implements hook_lettermint_transactional_message_alter().
   *
   * Flags the message of a check mail as test and tags it with its run and
   * scenario, so its webhook events count for the run and not in stats.
   */
  #[Hook('lettermint_transactional_message_alter')]
  public function lettermintTransactionalMessageAlter(LettermintMessageInterface $message, EmailInterface $email): void {
    if ($email->getTag() !== CheckMailer::TAG) {
      return;
    }
    $message->set('test', TRUE);
    $message->addTag('check', $email->getParam('check'));
    $message->addTag('check_scenario', $email->getParam('check_scenario'));
  }

}
