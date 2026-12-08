<?php

/**
 * @file
 * Hooks provided by the Lettermint Transactional module.
 */

use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_transactional\TransactionalMail;

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alters the message of a mail before it is saved.
 *
 * Runs before the mail is sent, after the `mail` tag is added and before the
 * tracking policy decides, so an implementation may set the UUID or add tags
 * the policy acts on. The message is saved after the send.
 *
 * LettermintMessageInterface::addTag() throws for a tag outside Lettermint's
 * rules. The mail is still sent, but without its message: it isn't tracked.
 *
 * @param \Drupal\lettermint\Entity\LettermintMessageInterface $message
 *   The unsaved message.
 * @param \Drupal\lettermint_transactional\TransactionalMail $mail
 *   The mail, as its mailer describes it.
 */
function hook_lettermint_transactional_message_alter(LettermintMessageInterface $message, TransactionalMail $mail): void {
  if ($mail->module === 'user') {
    $message->addTag('topic', 'account');
  }
}

/**
 * @} End of "addtogroup hooks".
 */
