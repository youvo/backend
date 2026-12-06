<?php

namespace Drupal\lettermint_campaign\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint_campaign\SubscriptionAccessControlHandler;
use Drupal\lettermint_campaign\SubscriptionStorageSchema;

/**
 * Defines the subscription entity.
 *
 * One row per user and topic. The row stays when the user unsubscribes, as
 * proof of consent, and goes with the user.
 */
#[ContentEntityType(
  id: 'lettermint_subscription',
  label: new TranslatableMarkup('Lettermint subscription'),
  label_collection: new TranslatableMarkup('Lettermint subscriptions'),
  label_singular: new TranslatableMarkup('Lettermint subscription'),
  label_plural: new TranslatableMarkup('Lettermint subscriptions'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'owner' => 'user',
  ],
  handlers: [
    'access' => SubscriptionAccessControlHandler::class,
    'storage_schema' => SubscriptionStorageSchema::class,
  ],
  base_table: 'lettermint_subscription',
  translatable: FALSE,
  admin_permission: 'administer lettermint subscriptions',
  constraints: [
    'LettermintUniqueSubscription' => [],
  ],
)]
class Subscription extends ContentEntityBase implements SubscriptionInterface {

  /**
   * Loads the subscription of a user to a topic.
   */
  public static function loadByUserAndTopic(int $uid, string $topic_id): ?SubscriptionInterface {
    $ids = \Drupal::entityTypeManager()
      ->getStorage('lettermint_subscription')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('user', $uid)
      ->condition('topic', $topic_id)
      ->execute();
    return $ids === [] ? NULL : static::load(reset($ids));
  }

  /**
   * Makes the current user the owner of a new subscription without one.
   *
   * Code without a user, such as cron or a webhook, has to name the user.
   */
  public static function preCreate(EntityStorageInterface $storage, array &$values): void {
    parent::preCreate($storage, $values);
    $current_user = \Drupal::currentUser();
    if ($current_user->isAuthenticated()) {
      $values += ['user' => $current_user->id()];
    }
  }

  /**
   * Gets the ID of the user.
   */
  public function getUserId(): int {
    return (int) $this->get('user')->target_id;
  }

  /**
   * Gets the ID of the topic.
   */
  public function getTopicId(): string {
    return (string) $this->get('topic')->target_id;
  }

  /**
   * Gets the topic.
   */
  public function getTopic(): ?TopicInterface {
    $topic_id = $this->getTopicId();
    return $topic_id === '' ? NULL : Topic::load($topic_id);
  }

  /**
   * Gets the status.
   */
  public function getStatus(): string {
    return (string) $this->get('status')->value;
  }

  /**
   * Checks whether the user receives the topic.
   */
  public function isSubscribed(): bool {
    return $this->getStatus() === static::STATUS_SUBSCRIBED;
  }

  /**
   * Gets the time of the subscription.
   */
  public function getSubscribedAt(): ?int {
    $value = $this->get('subscribed_at')->value;
    return $value === NULL ? NULL : (int) $value;
  }

  /**
   * Gets the time of the confirmation by mail.
   */
  public function getConfirmedAt(): ?int {
    $value = $this->get('confirmed_at')->value;
    return $value === NULL ? NULL : (int) $value;
  }

  /**
   * Gets the time of the unsubscription.
   */
  public function getUnsubscribedAt(): ?int {
    $value = $this->get('unsubscribed_at')->value;
    return $value === NULL ? NULL : (int) $value;
  }

  /**
   * Gets the time of the last reminder to confirm.
   */
  public function getRemindedAt(): ?int {
    $value = $this->get('reminded_at')->value;
    return $value === NULL ? NULL : (int) $value;
  }

  /**
   * Gets the version of the consent text the user agreed to.
   */
  public function getConsentVersion(): ?int {
    $value = $this->get('consent_version')->value;
    return $value === NULL ? NULL : (int) $value;
  }

  /**
   * Gets the way of the last change.
   */
  public function getSource(): ?string {
    return $this->get('source')->value;
  }

  /**
   * Defines the base fields.
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {

    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['user'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('User'))
      ->setSetting('target_type', 'user')
      ->setRequired(TRUE);

    $fields['topic'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Topic'))
      ->setSetting('target_type', 'lettermint_topic')
      ->setRequired(TRUE);

    $fields['status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Status'))
      ->setSetting('allowed_values', [
        static::STATUS_SUBSCRIBED => 'Subscribed',
        static::STATUS_PENDING => 'Pending',
        static::STATUS_UNSUBSCRIBED => 'Unsubscribed',
      ])
      ->setRequired(TRUE);

    $timestamps = [
      'subscribed_at' => new TranslatableMarkup('Subscribed'),
      'confirmed_at' => new TranslatableMarkup('Confirmed'),
      'unsubscribed_at' => new TranslatableMarkup('Unsubscribed'),
      'reminded_at' => new TranslatableMarkup('Reminded'),
    ];
    foreach ($timestamps as $name => $label) {
      $fields[$name] = BaseFieldDefinition::create('timestamp')
        ->setLabel($label);
    }

    $fields['consent_version'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Consent version'))
      ->setDescription(new TranslatableMarkup('The version of the consent text the user agreed to.'));

    $fields['source'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Source'))
      ->setDescription(new TranslatableMarkup('The way of the last change.'))
      ->setSetting('allowed_values', [
        static::SOURCE_REGISTRATION => 'Registration',
        static::SOURCE_PROFILE => 'Profile',
        static::SOURCE_PREFERENCES => 'Preferences',
        static::SOURCE_API => 'API',
        static::SOURCE_UNSUBSCRIBE => 'Unsubscribe link',
        static::SOURCE_SPAM_COMPLAINT => 'Spam complaint',
        static::SOURCE_STAFF => 'Staff',
        static::SOURCE_MIGRATION => 'Migration',
      ]);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Created'));

    return $fields;
  }

}
