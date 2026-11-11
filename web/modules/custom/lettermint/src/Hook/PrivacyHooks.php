<?php

namespace Drupal\lettermint\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\lettermint\Service\PrivacyCleanup;
use Drupal\user\UserInterface;

/**
 * Hook implementations that remove personal data.
 */
class PrivacyHooks {

  public function __construct(
    protected PrivacyCleanup $privacyCleanup,
    protected TimeInterface $time,
  ) {}

  /**
   * Implements hook_cron().
   *
   * Removes personal data from messages and events after 30 days.
   */
  #[Hook('cron')]
  public function cronPrivacyCleanup(): void {
    $this->privacyCleanup->run($this->time->getRequestTime());
  }

  /**
   * Implements hook_user_delete().
   */
  #[Hook('user_delete')]
  public function userDelete(UserInterface $account): void {
    $this->privacyCleanup->anonymizeUser((int) $account->id());
  }

}
