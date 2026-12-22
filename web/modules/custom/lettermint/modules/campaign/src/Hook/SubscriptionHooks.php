<?php

namespace Drupal\lettermint_campaign\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Service\SubscriptionManager;

/**
 * Hook implementations that route every subscription change via the manager.
 *
 * A save the manager didn't make, such as a JSON:API write or a staff edit,
 * goes through the manager's logic before the save. After every save the
 * manager sends the confirmation mail when one is due, once the save's
 * transaction is committed.
 */
class SubscriptionHooks {

  public function __construct(
    protected AccountInterface $currentUser,
    protected SubscriptionManager $subscriptionManager,
  ) {}

  /**
   * Implements hook_ENTITY_TYPE_presave() for lettermint_subscription.
   *
   * The source is "staff" for holders of the admin permission and "api" for
   * everyone else. A refused write throws, and the caller of save() gets an
   * \Drupal\Core\Entity\EntityStorageException.
   */
  #[Hook('lettermint_subscription_presave')]
  public function lettermintSubscriptionPresave(SubscriptionInterface $subscription): void {
    if ($subscription->isSavedByManager()) {
      return;
    }
    $is_staff = $this->currentUser
      ->hasPermission('administer lettermint subscriptions');
    $source = $is_staff
      ? SubscriptionInterface::SOURCE_STAFF
      : SubscriptionInterface::SOURCE_API;
    $this->subscriptionManager->applyStatusWrite($subscription, $source);
  }

  /**
   * Implements hook_ENTITY_TYPE_insert() for lettermint_subscription.
   */
  #[Hook('lettermint_subscription_insert')]
  public function lettermintSubscriptionInsert(SubscriptionInterface $subscription): void {
    $this->subscriptionManager->sendDueConfirmation($subscription);
  }

  /**
   * Implements hook_ENTITY_TYPE_update() for lettermint_subscription.
   */
  #[Hook('lettermint_subscription_update')]
  public function lettermintSubscriptionUpdate(SubscriptionInterface $subscription): void {
    $this->subscriptionManager->sendDueConfirmation($subscription);
  }

}
