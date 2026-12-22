<?php

namespace Drupal\lettermint_campaign;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;

/**
 * Controls access to subscriptions and their fields.
 *
 * Users reach only their own subscriptions and change only the topic of a new
 * one and the status. The consent fields are written only by the subscription
 * manager, with access checks off.
 */
class SubscriptionAccessControlHandler extends EntityAccessControlHandler {

  /**
   * Checks the access to an operation on a subscription.
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {

    if (!$entity instanceof SubscriptionInterface) {
      return AccessResult::neutral();
    }
    if ($operation !== 'view' && $operation !== 'update' && $operation !== 'delete') {
      return AccessResult::neutral();
    }

    if ($account->hasPermission('administer lettermint subscriptions')) {
      return AccessResult::allowed()->cachePerPermissions();
    }

    // Users unsubscribe instead of deleting; the row stays as proof.
    if ($operation === 'delete') {
      return AccessResult::neutral()->cachePerPermissions();
    }
    $is_owner = $account->isAuthenticated()
      && $entity->getUserId() === (int) $account->id();
    return AccessResult::allowedIf($is_owner)
      ->cachePerPermissions()
      ->cachePerUser()
      ->addCacheableDependency($entity);
  }

  /**
   * Checks the access to create a subscription.
   *
   * Users create only their own subscriptions: the user defaults to the
   * current one, and field access refuses to set it.
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return AccessResult::allowedIf($account->isAuthenticated())
      ->addCacheContexts(['user.roles:authenticated']);
  }

  /**
   * Checks the access to a field of a subscription.
   */
  protected function checkFieldAccess($operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {

    if ($operation !== 'edit') {
      return AccessResult::allowed();
    }

    // Only the subscription manager writes the consent fields and the base
    // URL of the confirmation links, with access checks off. Nobody else
    // does, staff included.
    $field_name = $field_definition->getName();
    $consent_fields = [
      'subscribed_at',
      'confirmed_at',
      'unsubscribed_at',
      'reminded_at',
      'consent_version',
      'source',
      'revision_created',
      'base_url',
    ];
    if (in_array($field_name, $consent_fields, TRUE)) {
      return AccessResult::forbidden();
    }

    // The user and the topic of a row never change.
    $is_new = $items && $items->getEntity()->isNew();
    if ($account->hasPermission('administer lettermint subscriptions')) {
      if (($field_name === 'user' || $field_name === 'topic') && !$is_new) {
        return AccessResult::forbidden()->cachePerPermissions();
      }
      return AccessResult::allowed()->cachePerPermissions();
    }

    if ($field_name === 'status') {
      return AccessResult::allowed()->cachePerPermissions();
    }
    if ($field_name === 'topic' && $is_new) {
      return AccessResult::allowed()->cachePerPermissions();
    }
    return AccessResult::forbidden()->cachePerPermissions();
  }

}
