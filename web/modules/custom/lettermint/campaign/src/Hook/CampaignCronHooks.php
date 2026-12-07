<?php

namespace Drupal\lettermint_campaign\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Service\CampaignSender;
use Drupal\lettermint_campaign\Service\CampaignStats;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hook implementations that start, settle and close campaigns on cron.
 */
class CampaignCronHooks {

  /**
   * The seconds after sending when a campaign is closed.
   */
  const int CLOSE_AFTER = 30 * 86400;

  /**
   * The seconds between two runs of the close cron.
   */
  const int CLOSE_SENT_INTERVAL = 86400;

  /**
   * The state key of the last run of the close cron.
   */
  const string CLOSE_SENT_STATE = 'lettermint_campaign.close_sent_last_run';

  /**
   * The seconds a cron run may come earlier than the interval.
   *
   * Cron runs drift by seconds; without a margin an hourly crontab would skip
   * every other run.
   */
  const int CRON_MARGIN = 300;

  public function __construct(
    protected CampaignSender $campaignSender,
    protected CampaignStats $campaignStats,
    protected EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'logger.channel.lettermint')]
    protected LoggerInterface $logger,
    protected StateInterface $state,
    protected TimeInterface $time,
  ) {}

  /**
   * Implements hook_cron().
   *
   * Starts the scheduled campaigns that are due, on every run. The sender
   * loads each one again and skips it when it changed meanwhile. A campaign
   * that fails to start is logged and left scheduled, so it doesn't block
   * the others.
   */
  #[Hook('cron')]
  public function cronStartScheduled(): void {

    $storage = $this->entityTypeManager->getStorage('lettermint_campaign');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('status', CampaignInterface::STATUS_SCHEDULED)
      ->condition('scheduled_at', $this->time->getRequestTime(), '<=')
      ->sort('scheduled_at')
      ->execute();

    foreach ($storage->loadMultiple($ids) as $campaign) {
      if (!$campaign instanceof CampaignInterface) {
        continue;
      }
      try {
        $this->campaignSender->start($campaign);
      }
      catch (\Throwable $e) {
        $this->logger
          ->error('Starting the campaign @id failed: @class in @file:@line.', [
            '@id' => $campaign->id(),
            '@class' => $e::class,
            '@file' => $e->getFile(),
            '@line' => $e->getLine(),
          ]);
      }
    }
  }

  /**
   * Implements hook_cron().
   *
   * Marks sending campaigns as sent once nothing of them is left to send, on
   * every run.
   */
  #[Hook('cron')]
  public function cronSettleSending(): void {

    $storage = $this->entityTypeManager->getStorage('lettermint_campaign');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('status', CampaignInterface::STATUS_SENDING)
      ->execute();

    foreach ($storage->loadMultiple($ids) as $campaign) {
      if ($campaign instanceof CampaignInterface) {
        $this->campaignSender->settle($campaign);
      }
    }
  }

  /**
   * Implements hook_cron().
   *
   * Closes the campaigns sent 30 days ago or earlier with the snapshot of
   * their stats, once a day. Tracking has ended by then and the messages'
   * personal data is removed. Nothing but this writes a sent campaign, so
   * each one is loaded again and closed while it is still sent. A campaign
   * that fails to close is logged and stays sent for the next run.
   */
  #[Hook('cron')]
  public function cronCloseSent(): void {

    $request_time = $this->time->getRequestTime();
    $last_run = $this->state->get(static::CLOSE_SENT_STATE);
    if ($last_run !== NULL && $request_time - $last_run <= static::CLOSE_SENT_INTERVAL - static::CRON_MARGIN) {
      return;
    }

    $storage = $this->entityTypeManager->getStorage('lettermint_campaign');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('status', CampaignInterface::STATUS_SENT)
      ->condition('sent_at', $request_time - static::CLOSE_AFTER, '<=')
      ->sort('sent_at')
      ->execute();

    foreach ($ids as $id) {
      try {
        $campaign = $storage->loadUnchanged($id);
        if (!$campaign instanceof CampaignInterface || !$campaign->canTransition('close')) {
          continue;
        }
        $stats = $this->campaignStats->forCampaign($campaign);
        $campaign->close($request_time, $stats)->save();
      }
      catch (\Throwable $e) {
        $this->logger
          ->error('Closing the campaign @id failed: @class in @file:@line.', [
            '@id' => $id,
            '@class' => $e::class,
            '@file' => $e->getFile(),
            '@line' => $e->getLine(),
          ]);
      }
    }

    $this->state->set(static::CLOSE_SENT_STATE, $request_time);
  }

}
