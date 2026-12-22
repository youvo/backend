<?php

namespace Drupal\lettermint;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;
use Drupal\Core\Field\FieldStorageDefinitionInterface;

/**
 * Defines the storage schema of Lettermint messages.
 */
class LettermintMessageStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * Adds the indexes of the stats and health queries.
   *
   * Both filter by the accepted time range, the stats on top of it by test,
   * route and message type; the few rows in these columns narrow it enough.
   * The health check looks up recent unknown outcomes by status and time.
   */
  protected function getEntitySchema(ContentEntityTypeInterface $entity_type, $reset = FALSE): array {
    $schema = parent::getEntitySchema($entity_type, $reset);
    $table = $this->storage->getBaseTable();
    $schema[$table]['indexes']['lettermint_message__accepted_at'] = ['accepted_at'];
    $schema[$table]['indexes']['lettermint_message__status_unknown'] = ['status', 'outcome_unknown_at'];
    return $schema;
  }

  /**
   * Adds an index on the Lettermint message ID.
   *
   * Webhook events without our metadata find their message through it.
   * Queued messages have none yet, so the column stays nullable.
   */
  protected function getSharedTableFieldSchema(FieldStorageDefinitionInterface $storage_definition, $table_name, array $column_mapping): array {
    $schema = parent::getSharedTableFieldSchema($storage_definition, $table_name, $column_mapping);
    if ($table_name === $this->storage->getBaseTable() && $storage_definition->getName() === 'message_id') {
      $this->addSharedTableFieldIndex($storage_definition, $schema);
    }
    return $schema;
  }

}
