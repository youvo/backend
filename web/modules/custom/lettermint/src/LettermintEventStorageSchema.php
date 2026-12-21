<?php

namespace Drupal\lettermint;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;
use Drupal\Core\Field\FieldStorageDefinitionInterface;

/**
 * Defines the storage schema of Lettermint webhook events.
 */
class LettermintEventStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * Adds a unique key on the event ID and an index on the queue lookups.
   *
   * Lettermint retries a delivery with the same envelope ID. The key lets
   * concurrent deliveries of one envelope store it once. The health check
   * looks for old unprocessed events by processed and created.
   */
  protected function getEntitySchema(ContentEntityTypeInterface $entity_type, $reset = FALSE): array {
    $schema = parent::getEntitySchema($entity_type, $reset);
    $table = $this->storage->getBaseTable();
    $schema[$table]['unique keys']['lettermint_event__event_id'] = ['event_id'];
    $schema[$table]['indexes']['lettermint_event__processed_created'] = ['processed', 'created'];
    return $schema;
  }

  /**
   * Makes the event ID required and indexes the tracking event ID.
   *
   * NULL never collides in a unique key, so a row without an event ID would
   * escape the deduplication.
   */
  protected function getSharedTableFieldSchema(FieldStorageDefinitionInterface $storage_definition, $table_name, array $column_mapping): array {

    $schema = parent::getSharedTableFieldSchema($storage_definition, $table_name, $column_mapping);
    if ($table_name !== $this->storage->getBaseTable()) {
      return $schema;
    }

    $field_name = $storage_definition->getName();
    if ($field_name === 'event_id') {
      $schema['fields']['event_id']['not null'] = TRUE;
    }
    if ($field_name === 'tracking_event_id') {
      $this->addSharedTableFieldIndex($storage_definition, $schema);
    }
    return $schema;
  }

}
