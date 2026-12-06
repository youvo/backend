<?php

namespace Drupal\lettermint\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\LettermintMessageAccessControlHandler;
use Drupal\lettermint\LettermintMessageStorageSchema;

/**
 * Defines the Lettermint message entity.
 *
 * One row per message we send, created before the send.
 */
#[ContentEntityType(
  id: 'lettermint_message',
  label: new TranslatableMarkup('Lettermint message'),
  label_collection: new TranslatableMarkup('Lettermint messages'),
  label_singular: new TranslatableMarkup('Lettermint message'),
  label_plural: new TranslatableMarkup('Lettermint messages'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
  ],
  handlers: [
    'access' => LettermintMessageAccessControlHandler::class,
    'storage_schema' => LettermintMessageStorageSchema::class,
  ],
  base_table: 'lettermint_message',
  translatable: FALSE,
  admin_permission: 'administer lettermint',
)]
class LettermintMessage extends ContentEntityBase implements LettermintMessageInterface {

  /**
   * Gets the message type, transactional or broadcast.
   */
  public function getMessageType(): string {
    return (string) $this->get('message_type')->value;
  }

  /**
   * Gets the ID of the route.
   */
  public function getRouteId(): string {
    return (string) $this->get('route')->value;
  }

  /**
   * Gets the route.
   */
  public function getRoute(): ?LettermintRouteInterface {
    $route_id = $this->getRouteId();
    return $route_id === '' ? NULL : LettermintRoute::load($route_id);
  }

  /**
   * Gets the ID of the recipient user.
   */
  public function getUserId(): ?int {
    $user_id = $this->get('user')->target_id;
    return $user_id === NULL ? NULL : (int) $user_id;
  }

  /**
   * Gets the recipient address.
   */
  public function getEmail(): ?string {
    return $this->get('email')->value;
  }

  /**
   * Gets the Lettermint message ID.
   */
  public function getMessageId(): ?string {
    return $this->get('message_id')->value;
  }

  /**
   * Sets the Lettermint message ID.
   */
  public function setMessageId(string $message_id): static {
    $this->set('message_id', $message_id);
    return $this;
  }

  /**
   * Gets the idempotency key.
   */
  public function getIdempotencyKey(): ?string {
    return $this->get('idempotency_key')->value;
  }

  /**
   * Gets the send state.
   */
  public function getStatus(): string {
    return (string) $this->get('status')->value;
  }

  /**
   * Gets the last known delivery outcome.
   */
  public function getDeliveryStatus(): ?string {
    return $this->get('delivery_status')->value;
  }

  /**
   * Checks whether opens are tracked.
   */
  public function tracksOpens(): bool {
    return (bool) $this->get('track_opens')->value;
  }

  /**
   * Checks whether clicks are tracked.
   */
  public function tracksClicks(): bool {
    return (bool) $this->get('track_clicks')->value;
  }

  /**
   * Sets whether opens and clicks are tracked.
   */
  public function setTracking(array $tracking): static {
    $this->set('track_opens', $tracking['opens']);
    $this->set('track_clicks', $tracking['clicks']);
    return $this;
  }

  /**
   * Checks whether this is a test send.
   */
  public function isTest(): bool {
    return (bool) $this->get('test')->value;
  }

  /**
   * Gets the tags in the format of the Lettermint API.
   *
   * @return list<array{name: string, value: string}>
   *   The tags in delta order.
   */
  public function getTags(): array {
    $tags = [];
    foreach ($this->get('tags') as $item) {
      $tags[] = [
        'name' => (string) $item->get('name')->getValue(),
        'value' => (string) $item->get('value')->getValue(),
      ];
    }
    return $tags;
  }

  /**
   * Gets the value of a tag.
   */
  public function getTag(string $name): ?string {
    foreach ($this->getTags() as $tag) {
      if ($tag['name'] === $name) {
        return $tag['value'];
      }
    }
    return NULL;
  }

  /**
   * Adds a tag, replacing the value of an existing tag with that name.
   */
  public function addTag(string $name, string $value): static {

    $valid_name = preg_match('/\A[A-Za-z0-9_-]{1,32}\z/', $name) === 1
      && !str_starts_with(strtolower($name), '__lettermint');
    if (!$valid_name || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $value) !== 1) {
      throw new \InvalidArgumentException('A Lettermint tag needs a name of 1 to 32 and a value of 1 to 64 letters, digits, "_" or "-"; the name must not start with "__lettermint".');
    }

    foreach ($this->get('tags') as $item) {
      if ($item->get('name')->getValue() === $name) {
        $item->set('value', $value);
        return $this;
      }
    }
    if ($this->get('tags')->count() >= static::TAGS_MAX_COUNT) {
      throw new \InvalidArgumentException('A Lettermint message has at most ' . static::TAGS_MAX_COUNT . ' tags.');
    }
    $this->get('tags')->appendItem(['name' => $name, 'value' => $value]);
    return $this;
  }

  /**
   * Gets the time of the first send attempt, or NULL before it.
   */
  public function getAttemptedAt(): ?int {
    $value = $this->get('attempted_at')->value;
    return $value === NULL ? NULL : (int) $value;
  }

  /**
   * Records the time of a send attempt.
   *
   * Keeps the first attempt time. The caller saves the message.
   */
  public function markAttempted(int $time): static {
    if ($this->get('attempted_at')->isEmpty()) {
      $this->set('attempted_at', $time);
    }
    return $this;
  }

  /**
   * Marks the message as accepted by Lettermint.
   *
   * Keeps the first acceptance time. A NULL message ID, as with SMTP, leaves
   * the stored ID untouched. The caller saves the message.
   */
  public function markAccepted(?string $message_id, int $time): static {
    $this->set('status', static::STATUS_ACCEPTED);
    if ($this->get('accepted_at')->isEmpty()) {
      $this->set('accepted_at', $time);
    }
    if ($message_id !== NULL) {
      $this->setMessageId($message_id);
    }
    return $this;
  }

  /**
   * Marks the message as rejected by the transport.
   *
   * The caller saves the message.
   */
  public function markFailedToSend(): static {
    $this->set('status', static::STATUS_FAILED_TO_SEND);
    return $this;
  }

  /**
   * Marks the message as possibly, but not provably accepted by Lettermint.
   *
   * Records the time it became unknown. The caller saves the message.
   */
  public function markOutcomeUnknown(int $time): static {
    $this->set('status', static::STATUS_OUTCOME_UNKNOWN);
    $this->set('outcome_unknown_at', $time);
    return $this;
  }

  /**
   * Defines the base fields.
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {

    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['message_type'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Message type'))
      ->setSetting('allowed_values', [
        LettermintRouteInterface::ROUTE_TYPE_TRANSACTIONAL => 'Transactional',
        LettermintRouteInterface::ROUTE_TYPE_BROADCAST => 'Broadcast',
      ]);

    $fields['route'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Route'))
      ->setDescription(new TranslatableMarkup('The ID of the Lettermint route.'))
      ->setSetting('max_length', 64);

    $fields['user'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Recipient'))
      ->setSetting('target_type', 'user');

    $fields['email'] = BaseFieldDefinition::create('email')
      ->setLabel(new TranslatableMarkup('Email'))
      ->setDescription(new TranslatableMarkup('The recipient address at send time.'));

    $fields['message_id'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Lettermint message ID'))
      ->setSetting('max_length', 64);

    $fields['idempotency_key'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Idempotency key'))
      ->setSetting('max_length', 255);

    $fields['status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Status'))
      ->setSetting('allowed_values', [
        static::STATUS_QUEUED => 'Queued',
        static::STATUS_ACCEPTED => 'Accepted',
        static::STATUS_FAILED_TO_SEND => 'Failed to send',
        static::STATUS_OUTCOME_UNKNOWN => 'Outcome unknown',
        static::STATUS_CANCELED => 'Canceled',
      ])
      ->setDefaultValue(static::STATUS_QUEUED);

    $fields['delivery_status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Delivery status'))
      ->setSetting('allowed_values', [
        'delivered' => 'Delivered',
        'soft_bounced' => 'Soft bounced',
        'hard_bounced' => 'Hard bounced',
        'failed' => 'Failed',
        'suppressed' => 'Suppressed',
        'policy_rejected' => 'Policy rejected',
      ]);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Created'));

    $timestamps = [
      'attempted_at' => new TranslatableMarkup('Attempted'),
      'accepted_at' => new TranslatableMarkup('Accepted'),
      'outcome_unknown_at' => new TranslatableMarkup('Outcome unknown'),
      'delivered_at' => new TranslatableMarkup('Delivered'),
      'hard_bounced_at' => new TranslatableMarkup('Hard bounced'),
      'spam_complaint_at' => new TranslatableMarkup('Spam complaint'),
      'unsubscribed_at' => new TranslatableMarkup('Unsubscribed'),
      'opened_at' => new TranslatableMarkup('Opened'),
      'clicked_at' => new TranslatableMarkup('Clicked'),
      'privacy_opened_at' => new TranslatableMarkup('Privacy proxy opened'),
    ];
    foreach ($timestamps as $name => $label) {
      $fields[$name] = BaseFieldDefinition::create('timestamp')
        ->setLabel($label);
    }

    $fields['open_count'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Open count'))
      ->setDefaultValue(0);

    $fields['click_count'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Click count'))
      ->setDefaultValue(0);

    $fields['bounce_reason'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Bounce reason'));

    $fields['track_opens'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Track opens'))
      ->setDefaultValue(FALSE);

    $fields['track_clicks'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Track clicks'))
      ->setDefaultValue(FALSE);

    $fields['tags'] = BaseFieldDefinition::create('lettermint_tag')
      ->setLabel(new TranslatableMarkup('Tags'))
      ->setCardinality(BaseFieldDefinition::CARDINALITY_UNLIMITED);

    $fields['test'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Test'))
      ->setDefaultValue(FALSE);

    return $fields;
  }

}
