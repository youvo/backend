<?php

namespace Drupal\lettermint\Plugin\QueueWorker;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\Entity\LettermintEventInterface;
use Drupal\lettermint\Service\EventProcessor;
use Drupal\lettermint\Service\WebhookConfig;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Processes the stored Lettermint webhook events.
 */
#[QueueWorker(
  id: 'lettermint_event',
  title: new TranslatableMarkup('Lettermint events'),
  cron: ['time' => 60],
)]
class LettermintEventWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EventProcessor $eventProcessor,
    protected WebhookConfig $webhookConfig,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * Creates the worker.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('lettermint.event_processor'),
      $container->get('lettermint.webhook_config'),
    );
  }

  /**
   * Processes the stored event of a queue item.
   */
  public function processItem($data): void {

    // Keep the items in the queue while processing is switched off.
    if (!$this->webhookConfig->processes()) {
      throw new SuspendQueueException('Lettermint event processing is switched off.');
    }

    $event = $this->entityTypeManager->getStorage('lettermint_event')->load($data['event']);
    if ($event instanceof LettermintEventInterface) {
      $this->eventProcessor->process($event);
    }
  }

}
