<?php

namespace Drupal\lettermint_campaign\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Service\CampaignSender;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hook implementations that start and settle campaigns on cron.
 */
class CampaignCronHooks {

  public function __construct(
    protected CampaignSender $campaignSender,
    protected EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'logger.channel.lettermint')]
    protected LoggerInterface $logger,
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

}
