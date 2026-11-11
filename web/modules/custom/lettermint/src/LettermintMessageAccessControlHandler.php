<?php

namespace Drupal\lettermint;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Controls the access to Lettermint messages and their links.
 *
 * Code creates and updates them with access checks off.
 */
class LettermintMessageAccessControlHandler extends EntityAccessControlHandler {

  /**
   * Checks the access to an operation on a message or link.
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    return match ($operation) {
      'view' => AccessResult::allowedIfHasPermission($account, 'view lettermint messages'),
      'update' => AccessResult::allowedIfHasPermission($account, 'administer lettermint'),
      'delete' => AccessResult::allowedIfHasPermission($account, 'administer lettermint'),
      default => AccessResult::neutral(),
    };
  }

  /**
   * Checks the access to create a message or link.
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return AccessResult::allowedIfHasPermission($account, 'administer lettermint');
  }

}
