<?php

namespace Drupal\lettermint_checks\Plugin\LettermintCheckScenario;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\Service\LettermintClientFactory;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides the settings and shared requirements of check scenarios.
 */
abstract class LettermintCheckScenarioBase extends PluginBase implements LettermintCheckScenarioInterface, ContainerFactoryPluginInterface {

  /**
   * Constructs the scenario.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\lettermint\Service\LettermintClientFactory $clientFactory
   *   The client factory, for the settings.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected LettermintClientFactory $clientFactory,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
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
      $container->get('lettermint.client_factory'),
    );
  }

  /**
   * Gets the human-readable name of the scenario.
   */
  public function label(): string {
    return (string) $this->pluginDefinition['label'];
  }

  /**
   * Checks whether staff take steps by hand, so the run never passes or fails.
   */
  public function isManual(): bool {
    return (bool) ($this->pluginDefinition['manual'] ?? FALSE);
  }

  /**
   * Lists what's missing for Lettermint's webhooks to report back.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   The missing settings; empty when both are configured.
   */
  protected function webhookRequirements(): array {
    $missing = [];
    if (!$this->clientFactory->hasTeamToken()) {
      $missing[] = new TranslatableMarkup('No runtime team token is configured.');
    }
    if ($this->clientFactory->getWebhookId() === NULL) {
      $missing[] = new TranslatableMarkup('No webhook ID is configured.');
    }
    return $missing;
  }

}
