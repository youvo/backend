<?php

namespace Drupal\lettermint\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;
use Drupal\lettermint\Service\SuppressionMirror;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hook implementations for the suppression mirror.
 */
class SuppressionHooks {

  /**
   * The seconds between two suppression syncs.
   */
  const int SYNC_INTERVAL = 86400;

  /**
   * The state key of the last suppression sync.
   */
  const string SYNC_STATE = 'lettermint.suppression_sync';

  /**
   * The seconds a cron run may come earlier than the interval.
   *
   * Cron runs drift by seconds; without a margin an hourly crontab would skip
   * every other run.
   */
  const int CRON_MARGIN = 300;

  public function __construct(
    #[Autowire(service: 'logger.channel.lettermint')]
    protected LoggerInterface $logger,
    protected StateInterface $state,
    protected SuppressionMirror $suppressionMirror,
    protected TimeInterface $time,
  ) {}

  /**
   * Implements hook_cron().
   *
   * Syncs the suppression mirror once a day. A failed sync is logged and
   * retried on the next cron run. Without a client nothing is recorded, so
   * the first cron after a token is added syncs.
   */
  #[Hook('cron')]
  public function cronSyncSuppressions(): void {

    $request_time = $this->time->getRequestTime();
    $last_sync = $this->state->get(static::SYNC_STATE);
    if ($last_sync !== NULL && $request_time - $last_sync <= static::SYNC_INTERVAL - static::CRON_MARGIN) {
      return;
    }

    try {
      $result = $this->suppressionMirror->sync();
    }
    catch (\Throwable $e) {
      $this->logger->error('The suppression sync failed: @class: @message', [
        '@class' => get_class($e),
        '@message' => $e->getMessage(),
      ]);
      return;
    }

    if ($result !== NULL) {
      $this->state->set(static::SYNC_STATE, $request_time);
    }
  }

}
