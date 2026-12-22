<?php

namespace Drupal\lettermint_campaign\Plugin\CampaignPromotion;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\PluginBase;

/**
 * Provides the configuration handling of a promotion plugin.
 *
 * A plugin declares its settings in defaultConfiguration() and builds their
 * form elements with the same keys; the submitted values become the
 * configuration.
 */
abstract class CampaignPromotionBase extends PluginBase implements CampaignPromotionInterface {

  /**
   * Constructs the plugin.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration, the promotion's settings on a campaign.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->setConfiguration($configuration);
  }

  /**
   * Sets the configuration over the defaults.
   *
   * @param array<string, mixed> $configuration
   *   The configuration.
   */
  public function setConfiguration(array $configuration): void {
    $this->configuration = $configuration + $this->defaultConfiguration();
  }

  /**
   * Stores the submitted values of the settings as the configuration.
   *
   * @param array<string, mixed> $form
   *   The subform.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the subform.
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $values = $form_state->getValues();
    foreach (array_keys($this->defaultConfiguration()) as $key) {
      if (array_key_exists($key, $values)) {
        $this->configuration[$key] = $values[$key];
      }
    }
  }

  /**
   * Gets the configuration.
   *
   * @return array<string, mixed>
   *   The configuration.
   */
  public function getConfiguration(): array {
    return $this->configuration;
  }

  /**
   * Gets the default configuration; none unless the plugin declares some.
   *
   * @return array<string, mixed>
   *   The default configuration.
   */
  public function defaultConfiguration(): array {
    return [];
  }

  /**
   * Gets no teaser unless the plugin gives one.
   *
   * @return array{subtitle: string|null, description: string|null, image_url: string|null}
   *   No texts and no image.
   */
  public function teaser(EntityInterface $entity): array {
    return [
      'subtitle' => NULL,
      'description' => NULL,
      'image_url' => NULL,
    ];
  }

  /**
   * Validates the settings; nothing unless the plugin checks them.
   *
   * @param array<string, mixed> $form
   *   The subform.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the subform.
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state): void {}

}
