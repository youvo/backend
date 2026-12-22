<?php

namespace Drupal\lettermint_dev\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\lettermint_dev\Service\RequestLog;

/**
 * Hook implementations that keep the request log small.
 */
class RequestLogHooks {

  /**
   * The seconds a logged delivery is kept.
   */
  const int MAX_AGE = 7 * 86400;

  public function __construct(
    protected RequestLog $requestLog,
    protected TimeInterface $time,
  ) {}

  /**
   * Implements hook_cron().
   *
   * Deletes the logged deliveries older than seven days, as their bodies can
   * hold personal data. It runs with the gate off as well, to clear the rows
   * of an earlier session.
   */
  #[Hook('cron')]
  public function cronPurgeRequestLog(): void {
    $this->requestLog->purge($this->time->getRequestTime() - static::MAX_AGE);
  }

}
