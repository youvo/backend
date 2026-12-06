<?php

namespace Drupal\lettermint_broadcast\Service;

use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;

/**
 * Stores the built batch item of each broadcast message until it is settled.
 *
 * A message is built once. Every retry resends its stored item with the same
 * idempotency key, so Lettermint never sends it twice. An item holds the
 * recipient and the rendered mail: it expires after TTL seconds and is
 * deleted as soon as its message is settled.
 */
class BroadcastPayloads {

  /**
   * The key-value collection of the stored items, keyed by message UUID.
   */
  const string COLLECTION = 'lettermint_broadcast.payload';

  /**
   * The lifetime of a stored item, the idempotency window of Lettermint.
   */
  const int TTL = 86400;

  public function __construct(
    protected KeyValueExpirableFactoryInterface $keyValueExpirable,
  ) {}

  /**
   * Stores the batch item of a message.
   *
   * @param string $uuid
   *   The UUID of the message.
   * @param array<string, mixed> $item
   *   The batch item.
   */
  public function set(string $uuid, array $item): void {
    $this->store()->setWithExpire($uuid, $item, static::TTL);
  }

  /**
   * Deletes the batch items of messages.
   *
   * @param string[] $uuids
   *   The UUIDs of the messages.
   */
  public function delete(array $uuids): void {
    $this->store()->deleteMultiple($uuids);
  }

  /**
   * Gets the stored batch items of messages.
   *
   * @param string[] $uuids
   *   The UUIDs of the messages.
   *
   * @return array<string, array<string, mixed>>
   *   The batch items of the messages that have one, keyed by UUID.
   */
  public function getMultiple(array $uuids): array {
    return $this->store()->getMultiple($uuids);
  }

  /**
   * Gets the key-value collection.
   */
  protected function store(): KeyValueStoreExpirableInterface {
    return $this->keyValueExpirable->get(static::COLLECTION);
  }

}
