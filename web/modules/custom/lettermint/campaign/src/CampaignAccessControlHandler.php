<?php

namespace Drupal\lettermint_campaign;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\lettermint_campaign\Entity\CampaignInterface;

/**
 * Controls access to campaigns.
 *
 * Staff with any campaign permission or the stats permission see the
 * campaigns; with the stats permission alone, the list offers only the
 * stats. Editing is allowed while the campaign is a draft or scheduled,
 * deleting while it is a draft or canceled before sending started.
 * Scheduling, unscheduling and canceling need the permission to send and a
 * status the transition is allowed from; test sends need it and a draft or
 * scheduled campaign.
 */
class CampaignAccessControlHandler extends EntityAccessControlHandler {

  /**
   * Checks the access to an operation on a campaign.
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {

    if (!$entity instanceof CampaignInterface) {
      return AccessResult::neutral();
    }

    if ($operation === 'view') {
      $has_permission = $account->hasPermission('create lettermint campaigns')
        || $account->hasPermission('edit lettermint campaigns')
        || $account->hasPermission('delete lettermint campaigns')
        || $account->hasPermission('send lettermint campaigns')
        || $account->hasPermission('view lettermint stats');
      return AccessResult::allowedIf($has_permission)->cachePerPermissions();
    }

    if ($operation === 'update') {
      $allowed = $account->hasPermission('edit lettermint campaigns')
        && $entity->isEditable();
      return AccessResult::allowedIf($allowed)
        ->cachePerPermissions()
        ->addCacheableDependency($entity);
    }

    // A campaign canceled after sending started keeps its messages, link
    // rows and stats, so it stays as a record.
    if ($operation === 'delete') {
      $status = $entity->getStatus();
      $allowed = $account->hasPermission('delete lettermint campaigns')
        && ($status === CampaignInterface::STATUS_DRAFT || $status === CampaignInterface::STATUS_CANCELED)
        && $entity->getSendingStartedAt() === NULL;
      return AccessResult::allowedIf($allowed)
        ->cachePerPermissions()
        ->addCacheableDependency($entity);
    }

    if ($operation === 'schedule' || $operation === 'unschedule' || $operation === 'cancel') {
      $allowed = $account->hasPermission('send lettermint campaigns')
        && $entity->canTransition($operation);
      return AccessResult::allowedIf($allowed)
        ->cachePerPermissions()
        ->addCacheableDependency($entity);
    }

    if ($operation === 'test_send') {
      $status = $entity->getStatus();
      $allowed = $account->hasPermission('send lettermint campaigns')
        && ($status === CampaignInterface::STATUS_DRAFT || $status === CampaignInterface::STATUS_SCHEDULED);
      return AccessResult::allowedIf($allowed)
        ->cachePerPermissions()
        ->addCacheableDependency($entity);
    }

    return AccessResult::neutral();
  }

  /**
   * Checks the access to create a campaign.
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return AccessResult::allowedIfHasPermission($account, 'create lettermint campaigns');
  }

}
