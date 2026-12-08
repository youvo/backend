<?php

namespace Drupal\lettermint_checks\Plugin\LettermintCheckScenario;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRouteInterface;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint\Service\TrackingPolicy;
use Drupal\lettermint_broadcast\Service\BroadcastQueue;
use Drupal\lettermint_checks\Plugin\BroadcastBuilder\CheckBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sends check messages through the broadcast queue, like a campaign test.
 *
 * The messages go through the broadcast route chosen on the checks page, in
 * one queue item that the check builder renders at cron.
 */
abstract class BroadcastScenarioBase extends LettermintCheckScenarioBase {

  /**
   * Constructs the scenario.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\lettermint_broadcast\Service\BroadcastQueue $broadcastQueue
   *   The broadcast queue.
   * @param \Drupal\lettermint\Service\LettermintClientFactory $clientFactory
   *   The client factory, for the settings.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\lettermint\Service\TrackingPolicy $trackingPolicy
   *   The tracking policy.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected BroadcastQueue $broadcastQueue,
    LettermintClientFactory $clientFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TrackingPolicy $trackingPolicy,
  ) {
    parent::__construct(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $clientFactory,
    );
  }

  /**
   * Creates the scenario.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('lettermint_broadcast.queue'),
      $container->get('lettermint.client_factory'),
      $container->get('entity_type.manager'),
      $container->get('lettermint.tracking_policy'),
    );
  }

  /**
   * Lists what's missing for the webhooks and for sending broadcasts.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   The missing requirements; empty when the scenario can run.
   */
  public function requirements(): array {
    $missing = $this->webhookRequirements();
    if (!$this->clientFactory->hasSendingToken()) {
      $missing[] = new TranslatableMarkup('No sending token is configured.');
    }
    $routes = $this->entityTypeManager
      ->getStorage('lettermint_route')
      ->loadByProperties([
        'route_type' => LettermintRouteInterface::ROUTE_TYPE_BROADCAST,
      ]);
    if (!$routes) {
      $missing[] = new TranslatableMarkup('No broadcast route exists.');
    }
    return $missing;
  }

  /**
   * Creates a test message per recipient and enqueues them as one item.
   *
   * Without a broadcast route in the options nothing is created, so the run
   * fails at once.
   *
   * @param string $run_id
   *   The run ID.
   * @param array<string, mixed> $options
   *   The options of the run: the ID of the broadcast route in "route".
   *
   * @return int[]
   *   The IDs of the created messages.
   */
  public function send(string $run_id, array $options): array {

    $route = $this->entityTypeManager
      ->getStorage('lettermint_route')
      ->load($options['route'] ?? '');
    if (!$route instanceof LettermintRouteInterface || $route->isTransactional()) {
      return [];
    }

    $message_ids = [];
    foreach ($this->recipients($options) as $email) {
      $message = LettermintMessage::create([
        'message_type' => LettermintRouteInterface::ROUTE_TYPE_BROADCAST,
        'route' => $route->id(),
        'email' => $email,
        'status' => LettermintMessageInterface::STATUS_QUEUED,
        'test' => TRUE,
      ]);
      $key = 'check-' . $run_id . '-' . $message->uuid();
      $message->set('idempotency_key', $key)
        ->addTag('check', $run_id)
        ->addTag('check_scenario', $this->getPluginId());
      $message->setTracking($this->trackingPolicy->decide($message))
        ->save();
      $message_ids[] = (int) $message->id();
    }

    $this->broadcastQueue->enqueue($message_ids, CheckBuilder::ID);
    return $message_ids;
  }

}
