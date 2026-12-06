<?php

/**
 * @file
 * Hooks provided by the Lettermint Transactional module.
 */

use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\symfony_mailer\EmailInterface;

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alters the message of a mail before it is saved.
 *
 * Runs in the build phase of the mail, after the tracking policy and the
 * `mail` tag, so an implementation may set the UUID, add tags or switch
 * tracking off. The message is saved after the send.
 *
 * LettermintMessageInterface::addTag() throws for a tag outside Lettermint's
 * rules. The mail is still sent, but without its message: it isn't tracked.
 *
 * @param \Drupal\lettermint\Entity\LettermintMessageInterface $message
 *   The unsaved message.
 * @param \Drupal\symfony_mailer\EmailInterface $email
 *   The email in its build phase.
 */
function hook_lettermint_transactional_message_alter(LettermintMessageInterface $message, EmailInterface $email): void {
  if ($email->getTag(0) === 'user') {
    $message->addTag('topic', 'account');
  }
}

/**
 * @} End of "addtogroup hooks".
 */
