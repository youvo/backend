<?php

namespace Drupal\lettermint\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;
use Drupal\lettermint\Service\SuppressionMirror;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hook implementations of the lettermint module.
 */
class LettermintHooks {

  /**
   * The seconds between two suppression syncs.
   */
  const int SUPPRESSION_SYNC_INTERVAL = 86400;

  /**
   * The state key of the last suppression sync.
   */
  const string SUPPRESSION_SYNC_STATE = 'lettermint.suppression_sync';

  public function __construct(
    protected SuppressionMirror $suppressionMirror,
    protected StateInterface $state,
    protected TimeInterface $time,
    #[Autowire(service: 'logger.channel.lettermint')]
    protected LoggerInterface $logger,
  ) {}

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->syncSuppressions();
  }

  /**
   * Syncs the suppression mirror once a day.
   *
   * A failed sync is logged and retried on the next cron run. Without a
   * client nothing is recorded, so the first cron after a token is added
   * syncs.
   */
  protected function syncSuppressions(): void {

    $request_time = $this->time->getRequestTime();
    $last_sync = $this->state->get(static::SUPPRESSION_SYNC_STATE);
    if ($last_sync !== NULL && $request_time - $last_sync <= static::SUPPRESSION_SYNC_INTERVAL) {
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
      $this->state->set(static::SUPPRESSION_SYNC_STATE, $request_time);
    }
  }

}
