<?php

namespace Drupal\lettermint_campaign;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;

/**
 * Defines the storage schema of subscriptions.
 */
class SubscriptionStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * Adds a unique key over the user and the topic.
   *
   * A user has at most one subscription per topic. The entity constraint
   * reports a duplicate before the database refuses it.
   */
  protected function getEntitySchema(ContentEntityTypeInterface $entity_type, $reset = FALSE): array {
    $schema = parent::getEntitySchema($entity_type, $reset);
    $schema[$this->storage->getBaseTable()]['unique keys'] += [
      'lettermint_subscription__user_topic' => ['user', 'topic'],
    ];
    return $schema;
  }

}
