<?php

namespace Drupal\youvo_lettermint\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_transactional\TransactionalMail;
use Drupal\mailer\Mailer\YouvoMailerBase;

/**
 * Hook implementations that link youvo mails with their Lettermint messages.
 */
class TransactionalHooks {

  /**
   * Implements hook_lettermint_transactional_message_alter().
   *
   * The message takes the UUID of the correspondence, so the correspondence
   * finds its delivery status by its own UUID.
   */
  #[Hook('lettermint_transactional_message_alter')]
  public function lettermintTransactionalMessageAlter(LettermintMessageInterface $message, TransactionalMail $mail): void {
    $uuid = $mail->params[YouvoMailerBase::CORRESPONDENCE_PARAM] ?? NULL;
    if (is_string($uuid) && $uuid !== '') {
      $message->set('uuid', $uuid);
    }
  }

}
