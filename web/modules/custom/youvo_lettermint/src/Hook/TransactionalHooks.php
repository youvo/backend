<?php

namespace Drupal\youvo_lettermint\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\mailer\Mailer\YouvoMailerBase;
use Drupal\symfony_mailer\EmailInterface;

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
  public function lettermintTransactionalMessageAlter(LettermintMessageInterface $message, EmailInterface $email): void {
    $uuid = $email->getParam(YouvoMailerBase::CORRESPONDENCE_PARAM);
    if (is_string($uuid) && $uuid !== '') {
      $message->set('uuid', $uuid);
    }
  }

}
