<?php

namespace Drupal\lettermint\Entity;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\LettermintEventAccessControlHandler;
use Drupal\lettermint\LettermintEventStorageSchema;
use Drupal\views\EntityViewsData;

/**
 * Defines the Lettermint event entity.
 *
 * One row per verified webhook envelope, stored once per envelope ID.
 */
#[ContentEntityType(
  id: 'lettermint_event',
  label: new TranslatableMarkup('Lettermint event'),
  label_collection: new TranslatableMarkup('Lettermint events'),
  label_singular: new TranslatableMarkup('Lettermint event'),
  label_plural: new TranslatableMarkup('Lettermint events'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
  ],
  handlers: [
    'views_data' => EntityViewsData::class,
    'access' => LettermintEventAccessControlHandler::class,
    'storage_schema' => LettermintEventStorageSchema::class,
  ],
  base_table: 'lettermint_event',
  translatable: FALSE,
)]
class LettermintEvent extends ContentEntityBase implements LettermintEventInterface {

  /**
   * Gets the ID of the webhook envelope.
   */
  public function getEventId(): string {
    return (string) $this->get('event_id')->value;
  }

  /**
   * Gets the event type, such as message.delivered.
   */
  public function getType(): string {
    return (string) $this->get('type')->value;
  }

  /**
   * Gets the decoded webhook envelope.
   */
  public function getPayload(): array {
    $value = $this->get('payload')->value;
    if ($value === NULL) {
      return [];
    }
    $payload = Json::decode($value);
    return is_array($payload) ? $payload : [];
  }

  /**
   * Gets the data of the webhook envelope.
   */
  public function getData(): array {
    $data = $this->getPayload()['data'] ?? [];
    return is_array($data) ? $data : [];
  }

  /**
   * Gets the ID of the Lettermint message entity.
   */
  public function getMessageEntityId(): ?int {
    $message_id = $this->get('message')->target_id;
    return $message_id === NULL ? NULL : (int) $message_id;
  }

  /**
   * Gets the ID of the Lettermint message link entity.
   */
  public function getLinkId(): ?int {
    $link_id = $this->get('link')->target_id;
    return $link_id === NULL ? NULL : (int) $link_id;
  }

  /**
   * Sets the ID of the Lettermint message entity.
   */
  public function setMessageEntityId(?int $id): static {
    $this->set('message', $id);
    return $this;
  }

  /**
   * Sets the ID of the Lettermint message link entity.
   */
  public function setLinkId(?int $id): static {
    $this->set('link', $id);
    return $this;
  }

  /**
   * Gets the tracking event ID that ties repeated opens or clicks together.
   */
  public function getTrackingEventId(): ?string {
    return $this->get('tracking_event_id')->value;
  }

  /**
   * Gets the revision of the bot classification.
   */
  public function getClassificationRevision(): int {
    return (int) $this->get('classification_revision')->value;
  }

  /**
   * Checks whether an earlier revision of this event was stored.
   */
  public function hasEarlierRevision(): bool {

    $tracking_event_id = $this->getTrackingEventId();
    $message_id = $this->get('message_id')->value;
    if (empty($tracking_event_id) || empty($message_id)) {
      return FALSE;
    }

    $count = $this->entityTypeManager()
      ->getStorage('lettermint_event')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('tracking_event_id', $tracking_event_id)
      ->condition('message_id', $message_id)
      ->condition('classification_revision', $this->getClassificationRevision(), '<')
      ->count()
      ->execute();
    return $count > 0;
  }

  /**
   * Checks whether the event counts for engagement metrics.
   */
  public function countsForMetrics(): bool {
    return (bool) $this->get('counts_for_metrics')->value;
  }

  /**
   * Gets the time the event occurred at Lettermint.
   */
  public function getOccurredAt(): int {
    return (int) $this->get('occurred_at')->value;
  }

  /**
   * Checks whether the event was processed.
   */
  public function isProcessed(): bool {
    return (bool) $this->get('processed')->value;
  }

  /**
   * Sets whether the event was processed.
   */
  public function setProcessed(bool $processed): static {
    $this->set('processed', $processed);
    return $this;
  }

  /**
   * Gets the error that stopped the processing, or NULL.
   */
  public function getError(): ?string {
    return $this->get('error')->value;
  }

  /**
   * Sets the error that stopped the processing.
   */
  public function setError(?string $error): static {
    $this->set('error', $error);
    return $this;
  }

  /**
   * Defines the base fields.
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {

    $fields = parent::baseFieldDefinitions($entity_type);

    // Case-sensitive, so the unique key compares envelope IDs exactly.
    $fields['event_id'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Event ID'))
      ->setDescription(new TranslatableMarkup('The ID of the webhook envelope.'))
      ->setSetting('max_length', 64)
      ->setSetting('case_sensitive', TRUE)
      ->setRequired(TRUE);

    $fields['type'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Type'))
      ->setSetting('max_length', 64);

    $fields['message_id'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Lettermint message ID'))
      ->setSetting('max_length', 64);

    $fields['message'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Message'))
      ->setSetting('target_type', 'lettermint_message');

    $fields['recipient'] = BaseFieldDefinition::create('email')
      ->setLabel(new TranslatableMarkup('Recipient'));

    $fields['occurred_at'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(new TranslatableMarkup('Occurred'));

    $fields['tracking_event_id'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Tracking event ID'))
      ->setSetting('max_length', 64);

    $fields['classification_revision'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Classification revision'));

    $fields['classification'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Classification'))
      ->setSetting('max_length', 32);

    $fields['counts_for_metrics'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Counts for metrics'));

    $fields['destination_url'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Destination URL'));

    $fields['link_index'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Link index'));

    $fields['anchor_text'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Anchor text'))
      ->setSetting('max_length', 255);

    $fields['first_click'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('First click'));

    $fields['link'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Link'))
      ->setSetting('target_type', 'lettermint_message_link');

    $fields['device_type'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Device type'))
      ->setSetting('max_length', 64);

    $fields['client_name'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Client name'))
      ->setSetting('max_length', 64);

    $fields['user_agent'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('User agent'));

    $fields['payload'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Payload'))
      ->setDescription(new TranslatableMarkup('The webhook envelope as JSON.'));

    $fields['processed'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Processed'))
      ->setDefaultValue(FALSE);

    $fields['error'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Error'))
      ->setDescription(new TranslatableMarkup('Why processing failed. The queue does not retry a failed event.'));

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Created'));

    return $fields;
  }

}
