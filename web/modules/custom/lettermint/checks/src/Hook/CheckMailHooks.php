<?php

namespace Drupal\lettermint_checks\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_transactional\TransactionalMail;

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
  public function lettermintTransactionalMessageAlter(LettermintMessageInterface $message, TransactionalMail $mail): void {
    if ($mail->module !== 'lettermint_checks' || $mail->key !== 'check.delivery') {
      return;
    }
    $message->set('test', TRUE);
    $message->addTag('check', $mail->params['check']);
    $message->addTag('check_scenario', $mail->params['check_scenario']);
  }

}
