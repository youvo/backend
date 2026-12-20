<?php

namespace Drupal\lettermint_dev\Service;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\lettermint\Entity\LettermintEventInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Event\LettermintWebhookEventBase;
use Drupal\lettermint\Service\SuppressionMirror;

/**
 * Captures the Lettermint rows a webhook event can change, and compares them.
 *
 * The rows are the event's message and its links, and the suppressions and
 * subscriptions of the event's address. Every field is kept: none of these
 * entity types has a changed field that would differ on every save.
 */
class RowSnapshots {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected SuppressionMirror $suppressionMirror,
  ) {}

  /**
   * Captures the field values of the rows of an event.
   *
   * The snapshot before the dispatch uses the statically cached entities: the
   * processor already handed them to the event, and a reload would replace
   * them in the cache, so listeners would load other objects than the event
   * holds. The snapshot after reloads the saved state.
   *
   * @param \Drupal\lettermint\Event\LettermintWebhookEventBase $event
   *   The dispatched event.
   * @param bool $reload
   *   Whether to reload the rows unchanged from storage.
   *
   * @return array<string, array<string, mixed>>
   *   The field values, keyed by entity type and ID, such as
   *   "lettermint_message:12".
   */
  public function capture(LettermintWebhookEventBase $event, bool $reload = FALSE): array {

    $ids = [];
    $message_id = $event->getMessageEntityId();
    if ($message_id !== NULL) {
      $ids['lettermint_message'] = [$message_id];
      $ids['lettermint_message_link'] = $this->entityTypeManager
        ->getStorage('lettermint_message_link')
        ->getQuery()
        ->accessCheck(FALSE)
        ->condition('message', $message_id)
        ->execute();
    }

    $address = $this->address($event);
    if ($address !== NULL) {
      $suppressions = $this->suppressionMirror->forEmail($address);
      $ids['lettermint_suppression'] = array_keys($suppressions);
    }
    // The campaign module, which defines subscriptions, is optional.
    if ($this->entityTypeManager->hasDefinition('lettermint_subscription')) {
      $ids['lettermint_subscription'] = $this->subscriptionIds($message_id, $address);
    }

    $snapshots = [];
    foreach ($ids as $entity_type_id => $entity_ids) {
      foreach ($this->load($entity_type_id, $entity_ids, $reload) as $entity) {
        $snapshots[$entity_type_id . ':' . $entity->id()] = $this->values($entity);
      }
    }
    return $snapshots;
  }

  /**
   * Compares two snapshots.
   *
   * A row that appears or disappears has NULL as its other side.
   *
   * @param array<string, array<string, mixed>> $before
   *   The snapshot before the dispatch.
   * @param array<string, array<string, mixed>> $after
   *   The snapshot after the dispatch.
   *
   * @return array<string, array<string, array{before: mixed, after: mixed}>>
   *   The changed fields of each changed row.
   */
  public function diff(array $before, array $after): array {
    $diff = [];
    foreach (array_keys($before + $after) as $row_key) {
      $before_row = $before[$row_key] ?? [];
      $after_row = $after[$row_key] ?? [];
      foreach (array_keys($before_row + $after_row) as $field) {
        $before_value = $before_row[$field] ?? NULL;
        $after_value = $after_row[$field] ?? NULL;
        if ($before_value !== $after_value) {
          $diff[$row_key][$field] = ['before' => $before_value, 'after' => $after_value];
        }
      }
    }
    return $diff;
  }

  /* Find the rows. */

  /**
   * Gets the lowercased address the envelope names.
   *
   * The stored event holds it as its recipient: the recipient of a message
   * event or the address of an email suppression.
   */
  protected function address(LettermintWebhookEventBase $event): ?string {

    $stored_events = $this->entityTypeManager
      ->getStorage('lettermint_event')
      ->loadByProperties(['event_id' => $event->getEventId()]);
    $stored_event = reset($stored_events);
    if (!$stored_event instanceof LettermintEventInterface) {
      return NULL;
    }

    $address = $stored_event->get('recipient')->value;
    return is_string($address) && $address !== '' ? mb_strtolower($address) : NULL;
  }

  /**
   * Gets the subscriptions of the message's user and of the address's users.
   *
   * @return array<int|string, int|string>
   *   The subscription IDs.
   */
  protected function subscriptionIds(?int $message_id, ?string $address): array {

    $user_ids = [];
    if ($message_id !== NULL) {
      $message = $this->entityTypeManager
        ->getStorage('lettermint_message')
        ->load($message_id);
      if ($message instanceof LettermintMessageInterface && $message->getUserId() !== NULL) {
        $user_ids[] = $message->getUserId();
      }
    }
    if ($address !== NULL) {
      // The mail field is case-insensitive, so the lowercased address matches.
      $address_user_ids = $this->entityTypeManager
        ->getStorage('user')
        ->getQuery()
        ->accessCheck(FALSE)
        ->condition('mail', $address)
        ->execute();
      $user_ids = [...$user_ids, ...array_values($address_user_ids)];
    }
    if (!$user_ids) {
      return [];
    }

    return $this->entityTypeManager
      ->getStorage('lettermint_subscription')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('user', $user_ids, 'IN')
      ->execute();
  }

  /* Read the rows. */

  /**
   * Loads rows, from the static cache or unchanged from storage.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   * @param array<int|string, int|string> $ids
   *   The entity IDs.
   * @param bool $reload
   *   Whether to reload the rows unchanged from storage.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface[]
   *   The loaded rows.
   */
  protected function load(string $entity_type_id, array $ids, bool $reload): array {
    $storage = $this->entityTypeManager->getStorage($entity_type_id);
    $entities = [];
    foreach ($ids as $id) {
      $entity = $reload ? $storage->loadUnchanged($id) : $storage->load($id);
      if ($entity instanceof ContentEntityInterface) {
        $entities[] = $entity;
      }
    }
    return $entities;
  }

  /**
   * Gets the field values of a row.
   *
   * Each field holds the main property of its item, a list of them for
   * several items, or NULL when it is empty.
   *
   * @return array<string, mixed>
   *   The values, keyed by field name.
   */
  protected function values(ContentEntityInterface $entity): array {
    $values = [];
    foreach ($entity->getFields() as $field_name => $items) {
      $property = $items->getFieldDefinition()
        ->getFieldStorageDefinition()
        ->getMainPropertyName();
      $item_values = array_column($items->getValue(), $property);
      $values[$field_name] = match (count($item_values)) {
        0 => NULL,
        1 => $item_values[0],
        default => $item_values,
      };
    }
    return $values;
  }

}
