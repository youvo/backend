<?php

namespace Drupal\lettermint_transactional_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\lettermint_transactional\Plugin\Mail\LettermintMail;
use Drupal\lettermint_transactional_test\HeaderRecordingMail;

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
   * Lets core's SMTP mail plugin record the headers it gets.
   */
  #[Hook('mail_backend_info_alter')]
  public function mailBackendInfoAlter(array &$definitions): void {
    $definitions[LettermintMail::INNER_PLUGIN]['class'] = HeaderRecordingMail::class;
  }

}
