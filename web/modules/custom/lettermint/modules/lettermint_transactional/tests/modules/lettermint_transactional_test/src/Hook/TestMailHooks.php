<?php

namespace Drupal\lettermint_transactional_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_transactional\Plugin\Mail\LettermintMail;
use Drupal\lettermint_transactional\TransactionalMail;
use Drupal\lettermint_transactional_test\RecordingMail;

/**
 * Hook implementations for the tests of the Lettermint mail plugin.
 */
class TestMailHooks {

  /**
   * Implements hook_mail().
   *
   * The key notice sends a plain mail, with the Cc header from the params.
   */
  #[Hook('mail')]
  public function mail(string $key, array &$message, array $params): void {
    $message['subject'] = 'Notice';
    $message['body'][] = 'A test mail.';
    if (isset($params['cc'])) {
      $message['headers']['Cc'] = $params['cc'];
    }
  }

  /**
   * Implements hook_mail_backend_info_alter().
   *
   * Lets core's SMTP mail plugin record the headers and body it gets.
   */
  #[Hook('mail_backend_info_alter')]
  public function mailBackendInfoAlter(array &$definitions): void {
    $definitions[LettermintMail::INNER_PLUGIN_ID]['class'] = RecordingMail::class;
  }

  /**
   * Implements hook_lettermint_transactional_message_alter().
   *
   * Fails the bookkeeping of a mail with the param "fail_bookkeeping": the
   * tag name is invalid, so addTag() throws.
   */
  #[Hook('lettermint_transactional_message_alter')]
  public function lettermintTransactionalMessageAlter(LettermintMessageInterface $message, TransactionalMail $mail): void {
    if (isset($mail->params['fail_bookkeeping'])) {
      $message->addTag('invalid tag', 'value');
    }
  }

}
