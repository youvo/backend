<?php

namespace Drupal\lettermint;

use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;
use Drupal\Core\Field\FieldStorageDefinitionInterface;

/**
 * Defines the storage schema of Lettermint messages.
 */
class LettermintMessageStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * Adds an index on the Lettermint message ID.
   *
   * Webhooks without our metadata find their message through it. Queued
   * messages have none yet, so the column stays nullable.
   */
  protected function getSharedTableFieldSchema(FieldStorageDefinitionInterface $storage_definition, $table_name, array $column_mapping): array {
    $schema = parent::getSharedTableFieldSchema($storage_definition, $table_name, $column_mapping);
    if ($table_name === $this->storage->getBaseTable() && $storage_definition->getName() === 'message_id') {
      $this->addSharedTableFieldIndex($storage_definition, $schema);
    }
    return $schema;
  }

}
