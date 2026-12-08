<?php

namespace Drupal\lettermint_checks\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_checks\Service\CheckMailerInterface;
use Drupal\lettermint_transactional\TransactionalMail;

/**
 * Hook implementations that word the check mail and flag its message.
 */
class CheckMailHooks {

  /**
   * Implements hook_mail().
   *
   * Sets the fixed subject and plain text body of the check mail.
   */
  #[Hook('mail')]
  public function mail(string $key, array &$message, array $params): void {
    $message['subject'] = '[Check] Lettermint delivery check';
    $message['body'][] = 'This mail checks that Lettermint delivers the mails of the site and reports back. You can ignore it.';
  }

  /**
   * Implements hook_lettermint_transactional_message_alter().
   *
   * Flags the message of a check mail as test and tags it with its run and
   * scenario, so its webhook events count for the run and not in stats.
   */
  #[Hook('lettermint_transactional_message_alter')]
  public function lettermintTransactionalMessageAlter(LettermintMessageInterface $message, TransactionalMail $mail): void {
    if ($mail->module !== 'lettermint_checks' || $mail->key !== CheckMailerInterface::KEY) {
      return;
    }
    $message->set('test', TRUE);
    $message->addTag('check', $mail->params['check']);
    $message->addTag('check_scenario', $mail->params['check_scenario']);
  }

}
