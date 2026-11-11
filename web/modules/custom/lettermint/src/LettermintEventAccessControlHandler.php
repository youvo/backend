<?php

namespace Drupal\lettermint;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Controls the access to stored Lettermint webhook events.
 *
 * Events are append-only. Code writes them with access checks off.
 */
class LettermintEventAccessControlHandler extends EntityAccessControlHandler {

  /**
   * Checks the access to an operation on an event.
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    return match ($operation) {
      'view' => AccessResult::allowedIfHasPermission($account, 'view lettermint messages'),
      default => AccessResult::neutral(),
    };
  }

  /**
   * Checks the access to create an event.
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return AccessResult::neutral();
  }

}
