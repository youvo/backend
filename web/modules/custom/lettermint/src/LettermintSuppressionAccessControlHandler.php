<?php

namespace Drupal\lettermint;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Controls the access to mirrored Lettermint suppressions.
 *
 * Only code writes them, with access checks off.
 */
class LettermintSuppressionAccessControlHandler extends EntityAccessControlHandler {

  /**
   * Checks the access to an operation on a suppression.
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    return match ($operation) {
      'view' => AccessResult::allowedIfHasPermission($account, 'view lettermint messages'),
      'update' => AccessResult::forbidden(),
      'delete' => AccessResult::forbidden(),
      default => AccessResult::neutral(),
    };
  }

  /**
   * Checks the access to create a suppression.
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return AccessResult::forbidden();
  }

}
