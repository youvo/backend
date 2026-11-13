<?php

namespace Drupal\lettermint\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;
use Drupal\lettermint\Service\WebhookHealth;

/**
 * Hook implementations for the webhook health check.
 */
class WebhookHealthHooks {

  /**
   * The seconds between two webhook health checks.
   */
  const int CHECK_INTERVAL = 3600;

  /**
   * The seconds a cron run may come earlier than the interval.
   *
   * Cron runs drift by seconds; without a margin an hourly crontab would skip
   * every other run.
   */
  const int CRON_MARGIN = 300;

  public function __construct(
    protected StateInterface $state,
    protected TimeInterface $time,
    protected WebhookHealth $webhookHealth,
  ) {}

  /**
   * Implements hook_cron().
   *
   * Checks the webhook health once an hour. Without a team token or a webhook
   * ID nothing is recorded, so the first cron after they are added checks.
   */
  #[Hook('cron')]
  public function cronCheckWebhookHealth(): void {

    $request_time = $this->time->getRequestTime();
    $checked_at = $this->state->get(WebhookHealth::STATE)['checked_at'] ?? NULL;
    if ($checked_at !== NULL && $request_time - $checked_at <= static::CHECK_INTERVAL - static::CRON_MARGIN) {
      return;
    }

    $this->webhookHealth->run($request_time);
  }

}
