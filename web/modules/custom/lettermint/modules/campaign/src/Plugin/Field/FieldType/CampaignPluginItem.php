<?php

namespace Drupal\lettermint_campaign\Plugin\Field\FieldType;

use Drupal\Core\Field\Attribute\FieldType;
use Drupal\Core\Field\FieldItemBase;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TypedData\DataDefinition;
use Drupal\Core\TypedData\MapDataDefinition;

/**
 * Defines the 'lettermint_campaign_plugin' field type.
 *
 * A plugin ID with the plugin's settings, such as the audience or a
 * promotion of a campaign. Core's map field stores only a 'value' key per
 * item when it has several items, so this item has two real columns.
 *
 * @property string|null $plugin_id
 * @property array<string, mixed>|null $settings
 */
#[FieldType(
  id: 'lettermint_campaign_plugin',
  label: new TranslatableMarkup('Campaign plugin'),
  description: new TranslatableMarkup('A plugin ID and its settings.'),
  no_ui: TRUE,
)]
class CampaignPluginItem extends FieldItemBase {

  /**
   * Defines the field properties.
   */
  public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition): array {
    $properties['plugin_id'] = DataDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Plugin ID'))
      ->setRequired(TRUE);
    $properties['settings'] = MapDataDefinition::create()
      ->setLabel(new TranslatableMarkup('Settings'));
    return $properties;
  }

  /**
   * Defines the field schema.
   */
  public static function schema(FieldStorageDefinitionInterface $field_definition): array {
    return [
      'columns' => [
        'plugin_id' => [
          'type' => 'varchar',
          'length' => 128,
        ],
        'settings' => [
          'type' => 'blob',
          'size' => 'big',
          'serialize' => TRUE,
        ],
      ],
    ];
  }

  /**
   * Gets the name of the main property.
   */
  public static function mainPropertyName(): string {
    return 'plugin_id';
  }

  /**
   * Checks whether the item is empty.
   */
  public function isEmpty(): bool {
    $plugin_id = $this->get('plugin_id')->getValue();
    return $plugin_id === NULL || $plugin_id === '';
  }

}
