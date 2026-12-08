<?php

namespace Drupal\lettermint_broadcast\Service;

/**
 * Sends a test message of a broadcast through the site's own mail transport.
 *
 * Used on a development site that delivers its test messages locally, e.g. to
 * Mailpit, instead of to Lettermint.
 */
interface LocalTestMailerInterface {

  /**
   * Sends one message.
   *
   * @param string $from
   *   The sender address.
   * @param string[] $to
   *   The recipient addresses, as a list.
   * @param string $subject
   *   The subject.
   * @param string $html
   *   The HTML body.
   * @param string|null $text
   *   The plain text body, or NULL when the message has none.
   *
   * @throws \RuntimeException
   *   When the message could not be sent.
   */
  public function send(string $from, array $to, string $subject, string $html, ?string $text): void;

}
