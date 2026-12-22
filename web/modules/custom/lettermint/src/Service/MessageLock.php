<?php

namespace Drupal\lettermint\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;

/**
 * Changes a message while no other process can write its row.
 *
 * Saving an entity writes all of its fields. Webhook events, the broadcast
 * worker and the privacy cleanup write the same messages at the same time, so
 * a copy loaded earlier would undo what another one wrote.
 */
class MessageLock {

  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Runs a callback with the stored state of a message, its row locked.
   *
   * @param int $message_id
   *   The entity ID of the message.
   * @param \Closure $callback
   *   Gets the message. It saves the message itself, if it changed it.
   *
   * @return mixed
   *   The result of the callback, or NULL when the message is gone.
   */
  public function withMessage(int $message_id, \Closure $callback): mixed {

    $transaction = $this->database->startTransaction();
    try {
      $query = $this->database->select('lettermint_message', 'm');
      $query->fields('m', ['id'])->condition('m.id', $message_id);
      // Core types forUpdate() as returning a condition, so it ends no chain.
      $query->forUpdate();
      $query->execute()->fetchField();
      // loadUnchanged() may still answer from the persistent entity cache.
      $storage = $this->entityTypeManager->getStorage('lettermint_message');
      $storage->resetCache([$message_id]);
      $message = $storage->load($message_id);
      $result = $message instanceof LettermintMessageInterface
        ? $callback($message)
        : NULL;
      $transaction->commitOrRelease();
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }

    return $result;
  }

}
