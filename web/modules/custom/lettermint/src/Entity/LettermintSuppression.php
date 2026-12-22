<?php

namespace Drupal\lettermint\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\LettermintSuppressionAccessControlHandler;
use Drupal\lettermint\LettermintSuppressionStorageSchema;
use Drupal\views\EntityViewsData;

/**
 * Defines the Lettermint suppression entity.
 *
 * One row per suppression at Lettermint, kept up to date by webhook events.
 */
#[ContentEntityType(
  id: 'lettermint_suppression',
  label: new TranslatableMarkup('Lettermint suppression'),
  label_collection: new TranslatableMarkup('Lettermint suppressions'),
  label_singular: new TranslatableMarkup('Lettermint suppression'),
  label_plural: new TranslatableMarkup('Lettermint suppressions'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
  ],
  handlers: [
    'views_data' => EntityViewsData::class,
    'access' => LettermintSuppressionAccessControlHandler::class,
    'storage_schema' => LettermintSuppressionStorageSchema::class,
  ],
  base_table: 'lettermint_suppression',
  translatable: FALSE,
)]
class LettermintSuppression extends ContentEntityBase implements LettermintSuppressionInterface {

  /**
   * Gets the ID of the suppression at Lettermint.
   */
  public function getSuppressionId(): string {
    return (string) $this->get('suppression_id')->value;
  }

  /**
   * Gets the type: email, domain or extension.
   */
  public function getType(): string {
    return (string) $this->get('type')->value;
  }

  /**
   * Gets the suppressed value, lowercased.
   */
  public function getValue(): string {
    return (string) $this->get('value')->value;
  }

  /**
   * Gets the scope of the suppression.
   */
  public function getScope(): string {
    return (string) $this->get('scope')->value;
  }

  /**
   * Gets the Lettermint route ID, or NULL when the suppression has none.
   */
  public function getRouteId(): ?string {
    return $this->get('route_id')->value;
  }

  /**
   * Gets what the suppression applies to.
   */
  public function getAppliesTo(): string {
    return (string) $this->get('applies_to')->value;
  }

  /**
   * Gets the reason of the suppression.
   */
  public function getReason(): string {
    return (string) $this->get('reason')->value;
  }

  /**
   * Gets the time Lettermint created the suppression.
   */
  public function getCreatedAt(): int {
    return (int) $this->get('created_at')->value;
  }

  /**
   * Defines the base fields.
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {

    $fields = parent::baseFieldDefinitions($entity_type);

    // Case-sensitive, so the unique key compares suppression IDs exactly.
    $fields['suppression_id'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Suppression ID'))
      ->setDescription(new TranslatableMarkup('The ID of the suppression at Lettermint.'))
      ->setSetting('max_length', 64)
      ->setSetting('case_sensitive', TRUE)
      ->setRequired(TRUE);

    $fields['type'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Type'))
      ->setDescription(new TranslatableMarkup('Email, domain or extension.'))
      ->setSetting('max_length', 32);

    $fields['value'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Value'))
      ->setDescription(new TranslatableMarkup('The suppressed address, domain or extension, lowercased.'))
      ->setSetting('max_length', 254);

    $fields['scope'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Scope'))
      ->setSetting('max_length', 32);

    $fields['route_id'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Route ID'))
      ->setSetting('max_length', 64);

    $fields['applies_to'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Applies to'))
      ->setSetting('max_length', 32);

    $fields['reason'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Reason'))
      ->setSetting('max_length', 64);

    $fields['created_at'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(new TranslatableMarkup('Created at Lettermint'));

    return $fields;
  }

}
