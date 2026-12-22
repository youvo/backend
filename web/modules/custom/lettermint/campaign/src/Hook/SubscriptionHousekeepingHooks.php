<?php

namespace Drupal\lettermint_campaign\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;
use Drupal\lettermint_campaign\Service\SubscriptionManager;

/**
 * Hook implementations that remind and end unconfirmed subscriptions.
 */
class SubscriptionHousekeepingHooks {

  /**
   * The seconds between two runs of each job.
   */
  const int INTERVAL = 86400;

  /**
   * The state key of the last reminder run.
   */
  const string REMIND_STATE = 'lettermint_campaign.remind_pending';

  /**
   * The state key of the last deletion run.
   */
  const string DELETE_STATE = 'lettermint_campaign.delete_pending';

  /**
   * The seconds a cron run may come earlier than the interval.
   *
   * Cron runs drift by seconds; without a margin an hourly crontab would skip
   * every other run.
   */
  const int CRON_MARGIN = 300;

  public function __construct(
    protected StateInterface $state,
    protected SubscriptionManager $subscriptionManager,
    protected TimeInterface $time,
  ) {}

  /**
   * Implements hook_cron().
   *
   * Reminds pending subscriptions once to confirm, once a day. A run that
   * hit the limit leaves the timestamp, so the next cron run goes on.
   */
  #[Hook('cron')]
  public function cronRemindPending(): void {

    $request_time = $this->time->getRequestTime();
    $last_run = $this->state->get(static::REMIND_STATE);
    if ($last_run !== NULL && $request_time - $last_run <= static::INTERVAL - static::CRON_MARGIN) {
      return;
    }

    $reminded = $this->subscriptionManager->remindPending($request_time);
    if ($reminded < SubscriptionManager::HOUSEKEEPING_LIMIT) {
      $this->state->set(static::REMIND_STATE, $request_time);
    }
  }

  /**
   * Implements hook_cron().
   *
   * Ends pending subscriptions whose last link expired, once a day; see
   * SubscriptionManager::deletePending(). A run that hit the limit leaves
   * the timestamp, so the next cron run goes on.
   */
  #[Hook('cron')]
  public function cronDeletePending(): void {

    $request_time = $this->time->getRequestTime();
    $last_run = $this->state->get(static::DELETE_STATE);
    if ($last_run !== NULL && $request_time - $last_run <= static::INTERVAL - static::CRON_MARGIN) {
      return;
    }

    $deleted = $this->subscriptionManager->deletePending($request_time);
    if ($deleted < SubscriptionManager::HOUSEKEEPING_LIMIT) {
      $this->state->set(static::DELETE_STATE, $request_time);
    }
  }

}
