<?php

namespace Drupal\lettermint\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\LettermintMessageAccessControlHandler;
use Drupal\views\EntityViewsData;

/**
 * Defines the Lettermint message link entity.
 *
 * One row per link in a message that clicks are attributed to, written
 * before the send.
 */
#[ContentEntityType(
  id: 'lettermint_message_link',
  label: new TranslatableMarkup('Lettermint message link'),
  label_collection: new TranslatableMarkup('Lettermint message links'),
  label_singular: new TranslatableMarkup('Lettermint message link'),
  label_plural: new TranslatableMarkup('Lettermint message links'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
  ],
  handlers: [
    'views_data' => EntityViewsData::class,
    'access' => LettermintMessageAccessControlHandler::class,
  ],
  base_table: 'lettermint_message_link',
  translatable: FALSE,
  admin_permission: 'administer lettermint',
)]
class LettermintMessageLink extends ContentEntityBase implements LettermintMessageLinkInterface {

  /**
   * Gets the ID of the message entity.
   */
  public function getMessageEntityId(): int {
    return (int) $this->get('message')->target_id;
  }

  /**
   * Gets the exact URL in the message.
   */
  public function getDestinationUrl(): string {
    return (string) $this->get('destination_url')->value;
  }

  /**
   * Gets the entity type of the link target.
   */
  public function getTargetType(): ?string {
    return $this->get('target_type')->value;
  }

  /**
   * Gets the entity ID of the link target.
   */
  public function getTargetId(): ?string {
    return $this->get('target_id')->value;
  }

  /**
   * Defines the base fields.
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {

    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['message'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Message'))
      ->setSetting('target_type', 'lettermint_message')
      ->setRequired(TRUE);

    $fields['destination_url'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Destination URL'))
      ->setDescription(new TranslatableMarkup('The exact link in the message.'));

    $fields['target_type'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Target entity type'))
      ->setSetting('max_length', 32);

    $fields['target_id'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Target entity ID'))
      ->setSetting('max_length', 64);

    $fields['position'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Position'));

    $fields['reason'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Reason'))
      ->setSetting('max_length', 64);

    $fields['plugin'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Plugin'))
      ->setSetting('max_length', 64);

    $fields['clicked_at'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(new TranslatableMarkup('Clicked'));

    $fields['click_count'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Click count'))
      ->setDefaultValue(0);

    return $fields;
  }

}
