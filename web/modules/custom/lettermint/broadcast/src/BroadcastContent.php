<?php

namespace Drupal\lettermint_broadcast;

/**
 * The mail a broadcast builder renders for one message.
 */
final readonly class BroadcastContent {

  public function __construct(
    public string $from,
    public string $subject,
    public string $html,
    public ?string $text = NULL,
  ) {}

}
