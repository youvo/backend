<?php

namespace Drupal\lettermint_campaign;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Controls access to topics.
 *
 * Other modules narrow the "subscribe" operation with
 * hook_lettermint_topic_access().
 */
class TopicAccessControlHandler extends EntityAccessControlHandler {

  /**
   * Checks access to view, subscribe to, update or delete a topic.
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    if ($operation === 'view' || $operation === 'subscribe') {
      return AccessResult::allowedIf($account->isAuthenticated())
        ->addCacheContexts(['user.roles:authenticated']);
    }
    if ($operation === 'update' || $operation === 'delete') {
      return AccessResult::allowedIfHasPermission($account, 'administer lettermint topics');
    }
    return AccessResult::neutral();
  }

  /**
   * Checks access to create a topic.
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return AccessResult::allowedIfHasPermission($account, 'administer lettermint topics');
  }

}
