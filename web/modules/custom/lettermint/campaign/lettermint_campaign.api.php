<?php

/**
 * @file
 * Hooks provided by the Lettermint Campaign module.
 */

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Decides who may use a topic.
 *
 * This is core's hook_ENTITY_TYPE_access() for the lettermint_topic entity
 * type. EntityAccessControlHandler::access() invokes it before the topic's
 * own access check, and a forbidden result of any module wins. By default
 * every authenticated user may view and subscribe to a topic.
 *
 * The operation "subscribe" is added by this module. A site uses it to decide
 * who may subscribe to a topic, for example only members of a group.
 *
 * @param \Drupal\lettermint_campaign\Entity\TopicInterface $topic
 *   The topic.
 * @param string $operation
 *   The operation: "view", "subscribe", "update" or "delete".
 * @param \Drupal\Core\Session\AccountInterface $account
 *   The account that wants to use the topic.
 *
 * @return \Drupal\Core\Access\AccessResultInterface
 *   The access result.
 */
function hook_lettermint_topic_access(TopicInterface $topic, string $operation, AccountInterface $account): AccessResultInterface {
  if ($operation === 'subscribe' && $topic->id() === 'members') {
    return AccessResult::forbiddenIf(!$account->hasPermission('access members area'))
      ->cachePerPermissions();
  }
  return AccessResult::neutral();
}

/**
 * @} End of "addtogroup hooks".
 */
