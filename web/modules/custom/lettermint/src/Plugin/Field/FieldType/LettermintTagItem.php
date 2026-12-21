<?php

namespace Drupal\lettermint\Plugin\Field\FieldType;

use Drupal\Core\Field\Attribute\FieldType;
use Drupal\Core\Field\FieldItemBase;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TypedData\DataDefinition;

/**
 * Defines the 'lettermint_tag' field type.
 *
 * A name/value pair as Lettermint takes it in the tags of a message. The
 * main property is the inherited 'value'.
 *
 * @property string|null $name
 * @property string|null $value
 */
#[FieldType(
  id: 'lettermint_tag',
  label: new TranslatableMarkup('Lettermint tag'),
  description: new TranslatableMarkup('A tag of a Lettermint message, a name and a value.'),
  no_ui: TRUE,
)]
class LettermintTagItem extends FieldItemBase {

  /**
   * Defines the field properties.
   */
  public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition): array {
    $properties['name'] = DataDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Name'))
      ->setRequired(TRUE);
    $properties['value'] = DataDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Value'));
    return $properties;
  }

  /**
   * Defines the field schema.
   */
  public static function schema(FieldStorageDefinitionInterface $field_definition): array {
    // Lettermint tag names and values are case-sensitive, so the columns are
    // binary: "Foo" and "foo" are two tags, also in the stats filter.
    return [
      'columns' => [
        'name' => [
          'type' => 'varchar',
          'length' => 32,
          'binary' => TRUE,
        ],
        'value' => [
          'type' => 'varchar',
          'length' => 64,
          'binary' => TRUE,
        ],
      ],
      // The stats filter messages by tag name and value.
      'indexes' => [
        'name_value' => ['name', 'value'],
      ],
    ];
  }

  /**
   * Checks whether the item is empty.
   */
  public function isEmpty(): bool {
    $name = $this->get('name')->getValue();
    return $name === NULL || $name === '';
  }

}
