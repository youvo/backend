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
 * the policy acts on. The message is saved after the send. The mail goes out
 * on the route the message records, in the X-Lettermint-Route header.
 *
 * LettermintMessageInterface::addTag() throws for a tag outside Lettermint's
 * rules. The mail is still sent, but without its message: it isn't tracked.
 *
 * The mail is the same on every path, whichever mailer sends it: a
 * hook_mail() message of Drupal's mail manager, or the mail of a mailer
 * adapter such as the Lettermint Symfony Mailer submodule.
 *
 * @param \Drupal\lettermint\Entity\LettermintMessageInterface $message
 *   The unsaved message.
 * @param \Drupal\lettermint_transactional\TransactionalMail $mail
 *   The mail, as its mailer describes it. Its public properties are "module"
 *   and "key" (the hook_mail() module and key; the key is empty when the mail
 *   has none), "to", "cc" and "bcc" (lists of addresses), "account" (the
 *   recipient's account, or NULL), "params" and "langcode". A symfony_mailer
 *   email has its tag split at the first dot into module and key, so a mail
 *   keeps its key only where its mailer tag is "module.key". mailId() gives
 *   "module.key", or "module" without a key. The message's "mail" tag holds
 *   it with every character other than letters, digits, "_" and "-" replaced
 *   by "-", cut to 64 characters: "module-key".
 */
function hook_lettermint_transactional_message_alter(LettermintMessageInterface $message, TransactionalMail $mail): void {
  if ($mail->module === 'user') {
    $message->addTag('topic', 'account');
  }
}

/**
 * @} End of "addtogroup hooks".
 */
