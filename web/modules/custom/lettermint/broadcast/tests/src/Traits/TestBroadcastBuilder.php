<?php

namespace Drupal\Tests\lettermint_broadcast\Traits;

use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_broadcast\BroadcastContent;
use Drupal\lettermint_broadcast\Plugin\BroadcastBuilder\BroadcastBuilderInterface;

/**
 * Builds broadcast messages in tests and records which ones it built.
 */
class TestBroadcastBuilder implements BroadcastBuilderInterface {

  /**
   * The IDs of the messages build() was called for, in call order.
   *
   * @var int[]
   */
  public array $builtIds = [];

  /**
   * The IDs of the messages for which build() throws.
   *
   * @var int[]
   */
  public array $failingIds = [];

  /**
   * Builds a mail with the message ID in its subject and adds a tag.
   */
  public function build(LettermintMessageInterface $message): BroadcastContent {

    $message_id = (int) $message->id();
    $this->builtIds[] = $message_id;
    if (in_array($message_id, $this->failingIds, TRUE)) {
      throw new \RuntimeException('The test builder fails for ' . $message->getEmail() . '.');
    }

    $message->addTag('builder', 'test');
    return new BroadcastContent(
      from: 'Broadcast Test <broadcast@example.org>',
      subject: 'Broadcast ' . $message_id,
      html: '<p>Broadcast ' . $message_id . '</p>',
      text: 'Broadcast ' . $message_id,
    );
  }

}
