<?php

namespace Drupal\lettermint_campaign\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\user\UserInterface;

/**
 * Hook implementations that remove the subscriptions of deleted users.
 */
class SubscriptionPrivacyHooks {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_user_predelete().
   *
   * Deletes the account's subscriptions, which are kept only while the
   * account exists.
   */
  #[Hook('user_predelete')]
  public function userPredeleteDeleteSubscriptions(UserInterface $account): void {

    $storage = $this->entityTypeManager->getStorage('lettermint_subscription');
    $subscription_ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('user', $account->id())
      ->execute();
    if ($subscription_ids === []) {
      return;
    }

    $storage->delete($storage->loadMultiple($subscription_ids));
  }

}
