<?php

namespace Drupal\lettermint;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;
use Drupal\Core\Field\FieldStorageDefinitionInterface;

/**
 * Defines the storage schema of mirrored Lettermint suppressions.
 */
class LettermintSuppressionStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * Adds a unique key on the suppression ID.
   *
   * It keeps one row per suppression at Lettermint.
   */
  protected function getEntitySchema(ContentEntityTypeInterface $entity_type, $reset = FALSE): array {
    $schema = parent::getEntitySchema($entity_type, $reset);
    $schema[$this->storage->getBaseTable()]['unique keys']['lettermint_suppression__suppression_id'] = ['suppression_id'];
    return $schema;
  }

  /**
   * Makes the suppression ID required and indexes the value.
   *
   * NULL never collides in a unique key, so a row without a suppression ID
   * would escape it. The value is indexed for the lookups by address.
   */
  protected function getSharedTableFieldSchema(FieldStorageDefinitionInterface $storage_definition, $table_name, array $column_mapping): array {

    $schema = parent::getSharedTableFieldSchema($storage_definition, $table_name, $column_mapping);
    if ($table_name !== $this->storage->getBaseTable()) {
      return $schema;
    }

    $field_name = $storage_definition->getName();
    if ($field_name === 'suppression_id') {
      $schema['fields']['suppression_id']['not null'] = TRUE;
    }
    if ($field_name === 'value') {
      $this->addSharedTableFieldIndex($storage_definition, $schema);
    }
    return $schema;
  }

}
