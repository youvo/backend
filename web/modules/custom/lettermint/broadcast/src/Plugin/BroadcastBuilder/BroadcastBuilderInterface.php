<?php

namespace Drupal\lettermint_broadcast\Plugin\BroadcastBuilder;

use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_broadcast\BroadcastContent;

/**
 * Renders a broadcast message just before it is sent.
 *
 * The worker calls build() just before sending, usually once per message. A
 * worker that ran past its lease may build a message again, so the content
 * must be the same every time for a message: Lettermint rejects different
 * content under the same idempotency key. A builder may add tags to the
 * message but must not save it. It may throw, which fails only that message.
 */
interface BroadcastBuilderInterface {

  /**
   * Builds the mail of a message.
   *
   * @param \Drupal\lettermint\Entity\LettermintMessageInterface $message
   *   The message to build.
   *
   * @return \Drupal\lettermint_broadcast\BroadcastContent
   *   The sender, subject and body of the mail.
   */
  public function build(LettermintMessageInterface $message): BroadcastContent;

}
