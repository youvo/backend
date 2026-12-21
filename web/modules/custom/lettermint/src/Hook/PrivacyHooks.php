<?php

namespace Drupal\lettermint\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;
use Drupal\lettermint\Service\PrivacyCleanup;
use Drupal\user\UserInterface;

/**
 * Hook implementations that remove personal data.
 */
class PrivacyHooks {

  /**
   * The seconds between two privacy cleanups.
   */
  const int CLEANUP_INTERVAL = 86400;

  /**
   * The state key of the last privacy cleanup.
   */
  const string CLEANUP_STATE = 'lettermint.privacy_cleanup';

  /**
   * The seconds a cron run may come earlier than the interval.
   *
   * Cron runs drift by seconds; without a margin an hourly crontab would skip
   * every other run.
   */
  const int CRON_MARGIN = 300;

  public function __construct(
    protected PrivacyCleanup $privacyCleanup,
    protected StateInterface $state,
    protected TimeInterface $time,
  ) {}

  /**
   * Implements hook_cron().
   *
   * Removes personal data from messages and events after 30 days, once a
   * day. A cleanup that runs out of time continues on the next cron run, so
   * a large campaign is caught up within a few runs.
   */
  #[Hook('cron')]
  public function cronPrivacyCleanup(): void {

    $request_time = $this->time->getRequestTime();
    $last_cleanup = $this->state->get(static::CLEANUP_STATE);
    if ($last_cleanup !== NULL && $request_time - $last_cleanup <= static::CLEANUP_INTERVAL - static::CRON_MARGIN) {
      return;
    }

    if ($this->privacyCleanup->run($request_time)) {
      $this->state->set(static::CLEANUP_STATE, $request_time);
    }
  }

  /**
   * Implements hook_user_delete().
   */
  #[Hook('user_delete')]
  public function userDelete(UserInterface $account): void {
    $this->privacyCleanup->anonymizeUser($account);
  }

}
