<?php

namespace Drupal\lettermint_broadcast\Hook;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRouteInterface;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint\Service\WebhookHealth;

/**
 * Hook implementations that add stalled broadcasts to the health check.
 */
class BroadcastHealthHooks {

  /**
   * The seconds a broadcast may wait without any acceptance.
   *
   * Twice the health check's delay: the check runs in cron before the queues,
   * and cron may run only hourly, so a broadcast enqueued just after a run
   * waits an hour.
   */
  const int PROGRESS_WINDOW = 2 * WebhookHealth::DELAY;

  /**
   * The seconds during which an unknown broadcast outcome is a problem.
   */
  const int UNKNOWN_WINDOW = 7 * 86400;

  public function __construct(
    protected LettermintClientFactory $clientFactory,
    protected Connection $database,
  ) {}

  /**
   * Implements hook_lettermint_health_problems_alter().
   *
   * A broadcast stalls when a message waits for more than PROGRESS_WINDOW
   * seconds and no broadcast message was accepted in that time, so a large
   * broadcast that keeps sending is fine. A recent unknown outcome counts
   * too. Test sends count for neither. Without a sending token the broadcast
   * queue waits by design, so nothing is checked.
   */
  #[Hook('lettermint_health_problems_alter')]
  public function lettermintHealthProblemsAlter(array &$problems, int $now): void {

    if (!$this->clientFactory->hasSendingToken()) {
      return;
    }

    $no_progress = $this->hasWaitingBroadcast($now)
      && !$this->hasRecentAcceptance($now);
    if ($no_progress || $this->hasRecentUnknownOutcome($now)) {
      $problems[] = 'Broadcast stalled: broadcast messages wait for sending with none accepted for more than two hours, or their outcome became unknown in the last seven days.';
    }
  }

  /**
   * Checks whether a non-test broadcast message waits for too long.
   */
  protected function hasWaitingBroadcast(int $now): bool {
    $waiting = $this->broadcastQuery()
      ->condition('m.status', LettermintMessageInterface::STATUS_QUEUED)
      ->condition('m.created', $now - static::PROGRESS_WINDOW, '<')
      ->execute()
      ->fetchField();
    return $waiting !== FALSE;
  }

  /**
   * Checks whether a non-test broadcast was accepted in the progress window.
   */
  protected function hasRecentAcceptance(int $now): bool {
    $window = [$now - static::PROGRESS_WINDOW, $now];
    $accepted = $this->broadcastQuery()
      ->condition('m.accepted_at', $window, 'BETWEEN')
      ->execute()
      ->fetchField();
    return $accepted !== FALSE;
  }

  /**
   * Checks whether a non-test broadcast outcome became unknown recently.
   */
  protected function hasRecentUnknownOutcome(int $now): bool {
    $window = [$now - static::UNKNOWN_WINDOW, $now];
    $unknown = $this->broadcastQuery()
      ->condition('m.status', LettermintMessageInterface::STATUS_OUTCOME_UNKNOWN)
      ->condition('m.outcome_unknown_at', $window, 'BETWEEN')
      ->execute()
      ->fetchField();
    return $unknown !== FALSE;
  }

  /**
   * Starts a query for one non-test broadcast message.
   */
  protected function broadcastQuery(): SelectInterface {
    return $this->database
      ->select('lettermint_message', 'm')
      ->fields('m', ['id'])
      ->condition('m.message_type', LettermintRouteInterface::ROUTE_TYPE_BROADCAST)
      ->condition('m.test', 0)
      ->range(0, 1);
  }

}
