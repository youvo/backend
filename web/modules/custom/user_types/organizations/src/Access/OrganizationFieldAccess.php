<?php

namespace Drupal\organizations\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\organizations\Entity\Organization;
use Drupal\youvo\Utility\FieldAccess;

/**
 * Provides field access methods for the organization user bundle.
 *
 * The entity access governs field access.
 * See \Drupal\organizations\OrganizationAccessControlHandler.
 *
 * The method checkFieldAccess() is used for field access control, when viewing
 * or editing the organization through the JSON:API or the administration. Also,
 * we use constants of this class when creating an organization prospect.
 * See \Drupal\organizations\Plugin\rest\resource\OrganizationCreateResource.
 *
 * Note that some fields (mail, pass and manager) are edited through special
 * endpoints, which have separate access controllers.
 * See \Drupal\organizations\Plugin\rest\resource\OrganizationManageResource
 * See \Drupal\user_types\Plugin\rest\resource\UserUpdateEmailResource.
 * See \Drupal\user_types\Plugin\rest\resource\UserUpdatePasswordResource.
 * These may have their own access handler.
 * See \Drupal\organizations\Access\OrganizationEntityAccess.
 * See \Drupal\user_types\Access\UserTypeAccess.
 *
 * The field projects is a computed field.
 * See \Drupal\projects\Plugin\Field\ComputedProjectReferenceFieldItemList.
 *
 * Note that the default access result is allowed.
 * See \Drupal\Core\Entity\EntityAccessControlHandler::checkFieldAccess().
 */
class OrganizationFieldAccess extends FieldAccess {

  const array EDIT_OWNER_OR_MANAGER = [
    'field_about',
    'field_aim',
    'field_avatar',
    'field_budget',
    'field_causes',
    'field_city',
    'field_contact',
    'field_count_fulltime',
    'field_count_volunteer',
    'field_country',
    'field_mail_tracking',
    'field_name',
    'field_phone',
    'field_portfolio',
    'field_publicity',
    'field_reachability',
    'field_short_name',
    'field_street',
    'field_url',
    'field_zip',
  ];

  const array VIEW_PUBLIC = [
    'created',
    'field_about',
    'field_aim',
    'field_avatar',
    'field_budget',
    'field_causes',
    'field_contact',
    'field_manager',
    'field_name',
    'field_portfolio',
    'field_publicity',
    'field_short_name',
    'field_url',
    'langcode',
    'projects',
    'uid',
  ];

  const array VIEW_PRIVATE = [
    'field_city',
    'field_count_fulltime',
    'field_count_volunteer',
    'field_country',
    'field_mail_tracking',
    'field_phone',
    'field_reachability',
    'field_referral',
    'field_street',
    'field_zip',
    'mail',
    'name',
  ];

  const string ROLES = 'roles';

  /**
   * {@inheritdoc}
   */
  public static function checkFieldAccess(
    ContentEntityInterface $entity,
    string $operation,
    FieldDefinitionInterface $field,
    AccountInterface $account,
  ): AccessResultInterface {

    // Only project fields should be controlled by this class.
    if (!$entity instanceof Organization) {
      return AccessResult::neutral();
    }

    // Administrators pass through, also for editing.
    if ($account->hasPermission('bypass organization field access')) {
      return AccessResult::neutral()->cachePerPermissions();
    }

    // Viewing the roles is allowed.
    if ($operation === 'view' && $field->getName() === self::ROLES) {
      return AccessResult::allowed()->cachePerPermissions();
    }

    // Viewing public fields is handled downstream.
    if ($operation === 'view' &&
      self::isFieldOfGroup($field, self::VIEW_PUBLIC)) {
      return AccessResult::neutral()->cachePerPermissions();
    }

    // Viewing private fields when owner or manager is handled downstream.
    if ($operation === 'view' &&
      self::isFieldOfGroup($field, self::VIEW_PRIVATE) &&
      $entity->isOwnerOrManager($account)) {
      return AccessResult::neutral()
        ->addCacheableDependency($entity)
        ->cachePerPermissions()
        ->cachePerUser();
    }

    // Editing fields when owner or manager is handled downstream. Note that
    // edit permissions are handled by the organization access handler.
    if ($operation === 'edit' &&
      self::isFieldOfGroup($field, self::EDIT_OWNER_OR_MANAGER)) {
      return AccessResult::neutral()->cachePerPermissions();
    }

    return AccessResult::forbidden()
      ->addCacheableDependency($entity)
      ->cachePerPermissions()
      ->cachePerUser();
  }

  /**
   * Checks the view access to a field of organizations in general.
   *
   * Filters and sorts are checked this way. Without it, a filter on a hidden
   * field like the phone reveals its value character by character. There is
   * no organization to own or manage here, so private fields stay closed.
   */
  public static function checkFieldAccessWithoutEntity(
    string $operation,
    FieldDefinitionInterface $field,
    AccountInterface $account,
  ): AccessResultInterface {

    if ($operation !== 'view') {
      return AccessResult::neutral();
    }

    // Administrators pass through.
    if ($account->hasPermission('bypass organization field access')) {
      return AccessResult::neutral()->cachePerPermissions();
    }

    // Viewing the roles is allowed.
    if ($field->getName() === self::ROLES) {
      return AccessResult::allowed()->cachePerPermissions();
    }

    // Viewing public fields is handled downstream.
    if (self::isFieldOfGroup($field, self::VIEW_PUBLIC)) {
      return AccessResult::neutral()->cachePerPermissions();
    }

    return AccessResult::forbidden()->cachePerPermissions();
  }

}
