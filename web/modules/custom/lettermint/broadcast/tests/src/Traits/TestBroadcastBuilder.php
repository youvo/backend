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
   * The IDs of the messages that get a tag value the SDK rejects.
   *
   * @var int[]
   */
  public array $invalidTagIds = [];

  /**
   * The extra headers of messages, keyed by message ID.
   *
   * @var array<int, array<string, string>>
   */
  public array $headers = [];

  /**
   * A callback that build() calls with each message before building it.
   *
   * Lets a test change the database while the worker builds a batch.
   */
  public ?\Closure $onBuild = NULL;

  /**
   * Builds a mail with the message ID in its subject and adds a tag.
   */
  public function build(LettermintMessageInterface $message): BroadcastContent {

    $message_id = (int) $message->id();
    $this->builtIds[] = $message_id;
    if ($this->onBuild !== NULL) {
      ($this->onBuild)($message);
    }
    if (in_array($message_id, $this->failingIds, TRUE)) {
      throw new \RuntimeException('The test builder fails for ' . $message->getEmail() . '.');
    }

    $invalid_tag = in_array($message_id, $this->invalidTagIds, TRUE);
    $message->addTag('builder', $invalid_tag ? 'not valid!' : 'test');
    return new BroadcastContent(
      from: 'Broadcast Test <broadcast@example.org>',
      subject: 'Broadcast ' . $message_id,
      html: '<p>Broadcast ' . $message_id . '</p>',
      text: 'Broadcast ' . $message_id,
      headers: $this->headers[$message_id] ?? [],
    );
  }

}
