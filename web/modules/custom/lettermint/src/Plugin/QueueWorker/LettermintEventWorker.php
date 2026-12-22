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
use Psr\Log\LoggerInterface;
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
    protected LoggerInterface $logger,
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
      $container->get('logger.channel.lettermint'),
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

    $stored_event = $this->entityTypeManager
      ->getStorage('lettermint_event')
      ->load($data['event']);
    if (!$stored_event instanceof LettermintEventInterface) {
      return;
    }

    // A failing event must not block the queue, so it is not retried: the
    // error stays on the stored event, which stays unprocessed and shows in
    // the health check. The exception message is left out, because a database
    // exception lists its arguments, such as the recipient.
    try {
      $this->eventProcessor->process($stored_event);
    }
    catch (\Throwable $e) {
      $error = $e::class . ' in ' . $e->getFile() . ':' . $e->getLine();
      $this->logger
        ->error('Processing the Lettermint event @id failed: @error.', [
          '@id' => $stored_event->getEventId(),
          '@error' => $error,
        ]);
      $stored_event->setError($error)->save();
    }
  }

}
