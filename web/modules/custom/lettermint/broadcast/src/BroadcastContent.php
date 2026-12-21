<?php

namespace Drupal\lettermint_broadcast;

/**
 * The mail a broadcast builder renders for one message.
 */
final readonly class BroadcastContent {

  /**
   * Creates the content of a mail.
   *
   * @param string $from
   *   The sender, as "Name <address>" or an address.
   * @param string $subject
   *   The subject.
   * @param string $html
   *   The HTML body.
   * @param string|null $text
   *   The plain-text body, or NULL for none.
   * @param array<string, string> $headers
   *   Extra mail headers by name, such as List-Unsubscribe. Lettermint keeps
   *   them, except its own control headers.
   */
  public function __construct(
    public string $from,
    public string $subject,
    public string $html,
    public ?string $text = NULL,
    public array $headers = [],
  ) {}

}
