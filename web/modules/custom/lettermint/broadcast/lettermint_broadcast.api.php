<?php

/**
 * @file
 * Hooks provided by the Lettermint Broadcast module.
 */

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alters the definitions of the broadcast builder plugins.
 *
 * Broadcast builders are BroadcastBuilder plugins in
 * src/Plugin/BroadcastBuilder of a module, with the
 * \Drupal\lettermint_broadcast\Attribute\BroadcastBuilder attribute. They
 * implement
 * \Drupal\lettermint_broadcast\Plugin\BroadcastBuilder\BroadcastBuilderInterface
 * and render a queued broadcast message just before it is sent.
 *
 * @param array<string, array<string, mixed>> $definitions
 *   The plugin definitions, keyed by plugin ID.
 */
function hook_lettermint_broadcast_builder_info_alter(array &$definitions): void {
  unset($definitions['unwanted_builder']);
}

/**
 * @} End of "addtogroup hooks".
 */

/**
 * Mails of the Lettermint Broadcast module that a site may alter.
 *
 * With the setting deliver_tests_locally, test sends of broadcasts are
 * delivered through the site's own mail system instead of Lettermint. By
 * default they go through Drupal's mail manager: hook_mail_alter() for the
 * module "lettermint_broadcast" and the key "local_test" can change them. The
 * body is the plain text of the message, or else its HTML as a markup object,
 * which core's mail plugins convert to plain text. The setting expects a mail
 * transport other than Lettermint, such as a local mail catcher: through the
 * Lettermint mail plugin and a Lettermint host, the test would also be
 * tracked as a transactional message. A site that sends through another
 * mailer replaces the lettermint_broadcast.local_test_mailer service with a
 * LocalTestMailerInterface implementation.
 */
