<?php

namespace Drupal\lettermint\Service;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Reads which webhook events the site stores and processes.
 */
class WebhookConfig {

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Checks whether events of a type are stored.
   */
  public function accepts(string $type): bool {
    $config = $this->configFactory->get('lettermint.settings');
    $events = $config->get('webhook.events');
    return (bool) $config->get('webhook.enabled')
      && is_array($events)
      && in_array($type, $events, TRUE);
  }

  /**
   * Checks whether stored events are processed.
   */
  public function processes(): bool {
    return (bool) $this->configFactory->get('lettermint.settings')->get('webhook.processing');
  }

  /**
   * Gets the event types the webhook should send.
   *
   * @return string[]
   *   The configured event types.
   */
  public function getEvents(): array {
    $events = $this->configFactory
      ->get('lettermint.settings')
      ->get('webhook.events');
    return is_array($events) ? $events : [];
  }

}
