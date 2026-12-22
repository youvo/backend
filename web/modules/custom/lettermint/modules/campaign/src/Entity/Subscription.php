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
use Drupal\views\EntityViewsData;

/**
 * Defines the subscription entity.
 *
 * One row per user and topic. The row stays when the user unsubscribes, as
 * proof of consent, and goes with the user. Each consent change is a new
 * revision, so the revisions are the consent history: a subscribe again
 * keeps the earlier confirmation in its revision.
 */
#[ContentEntityType(
  id: 'lettermint_subscription',
  label: new TranslatableMarkup('Lettermint subscription'),
  label_collection: new TranslatableMarkup('Lettermint subscriptions'),
  label_singular: new TranslatableMarkup('Lettermint subscription'),
  label_plural: new TranslatableMarkup('Lettermint subscriptions'),
  entity_keys: [
    'id' => 'id',
    'revision' => 'revision_id',
    'uuid' => 'uuid',
    'owner' => 'user',
  ],
  revision_metadata_keys: [
    'revision_created' => 'revision_created',
  ],
  handlers: [
    'views_data' => EntityViewsData::class,
    'access' => SubscriptionAccessControlHandler::class,
    'storage_schema' => SubscriptionStorageSchema::class,
  ],
  base_table: 'lettermint_subscription',
  revision_table: 'lettermint_subscription_revision',
  translatable: FALSE,
  admin_permission: 'administer lettermint subscriptions',
  constraints: [
    'LettermintUniqueSubscription' => [],
    'LettermintSubscriptionStatus' => [],
  ],
)]
class Subscription extends ContentEntityBase implements SubscriptionInterface {

  /**
   * Whether the subscription manager saves the subscription.
   *
   * Not stored; removed after the save.
   */
  protected bool $savedByManager = FALSE;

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
   * Sets the status.
   *
   * @internal
   *   Only the subscription manager calls this.
   */
  public function setStatus(string $status): static {
    $this->set('status', $status);
    return $this;
  }

  /**
   * Sets the time of the subscription.
   *
   * @internal
   *   Only the subscription manager calls this.
   */
  public function setSubscribedAt(?int $timestamp): static {
    $this->set('subscribed_at', $timestamp);
    return $this;
  }

  /**
   * Sets the time of the confirmation.
   *
   * @internal
   *   Only the subscription manager calls this.
   */
  public function setConfirmedAt(?int $timestamp): static {
    $this->set('confirmed_at', $timestamp);
    return $this;
  }

  /**
   * Sets the time of the unsubscription.
   *
   * @internal
   *   Only the subscription manager calls this.
   */
  public function setUnsubscribedAt(?int $timestamp): static {
    $this->set('unsubscribed_at', $timestamp);
    return $this;
  }

  /**
   * Sets the time of the last reminder to confirm.
   *
   * @internal
   *   Only the subscription manager calls this.
   */
  public function setRemindedAt(?int $timestamp): static {
    $this->set('reminded_at', $timestamp);
    return $this;
  }

  /**
   * Sets the base URL of the confirmation links.
   *
   * @internal
   *   Only the subscription manager calls this.
   */
  public function setBaseUrl(?string $base_url): static {
    $this->set('base_url', $base_url);
    return $this;
  }

  /**
   * Sets the version of the consent text the user agreed to.
   *
   * @internal
   *   Only the subscription manager calls this.
   */
  public function setConsentVersion(int $version): static {
    $this->set('consent_version', $version);
    return $this;
  }

  /**
   * Sets the way of the last change.
   *
   * @internal
   *   Only the subscription manager calls this.
   */
  public function setSource(string $source): static {
    $this->set('source', $source);
    return $this;
  }

  /**
   * Sets the time the revision was created.
   *
   * @internal
   *   Only the subscription manager calls this.
   */
  public function setRevisionCreationTime(int $timestamp): static {
    $this->set('revision_created', $timestamp);
    return $this;
  }

  /**
   * Marks the next save as one of the subscription manager.
   *
   * @internal
   *   Only the subscription manager calls this.
   */
  public function markSavedByManager(): static {
    $this->savedByManager = TRUE;
    return $this;
  }

  /**
   * Removes the mark of the subscription manager after the save.
   */
  public function postSave(EntityStorageInterface $storage, $update = TRUE): void {
    parent::postSave($storage, $update);
    $this->savedByManager = FALSE;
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
   * Gets the time of the confirmation, by mail or by the registration.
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
   * Gets the base URL of the confirmation links.
   */
  public function getBaseUrl(): ?string {
    return $this->get('base_url')->value ?: NULL;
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
   * Gets the time the revision was created.
   */
  public function getRevisionCreationTime(): int {
    return (int) $this->get('revision_created')->value;
  }

  /**
   * Checks whether the subscription manager saves the subscription.
   */
  public function isSavedByManager(): bool {
    return $this->savedByManager;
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
      ->setRequired(TRUE)
      ->setRevisionable(TRUE);

    $timestamps = [
      'subscribed_at' => new TranslatableMarkup('Subscribed'),
      'confirmed_at' => new TranslatableMarkup('Confirmed'),
      'unsubscribed_at' => new TranslatableMarkup('Unsubscribed'),
    ];
    foreach ($timestamps as $name => $label) {
      $fields[$name] = BaseFieldDefinition::create('timestamp')
        ->setLabel($label)
        ->setRevisionable(TRUE);
    }

    // A reminder is no consent change, so it is kept only on the row.
    $fields['reminded_at'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(new TranslatableMarkup('Reminded'));

    // The cron reminder has no request of the site: its link uses the base
    // URL of the subscribe's request. Not consent, so not revisionable.
    $fields['base_url'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Site URL'))
      ->setDescription(new TranslatableMarkup('The site the confirmation links point to.'))
      ->setSetting('max_length', 2048);

    $fields['consent_version'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Consent version'))
      ->setDescription(new TranslatableMarkup('The version of the consent text the user agreed to.'))
      ->setRevisionable(TRUE);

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
        static::SOURCE_EXPIRED => 'Confirmation expired',
      ])
      ->setRevisionable(TRUE);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Created'));

    $fields['revision_created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Revision created'))
      ->setDescription(new TranslatableMarkup('The time of the consent change.'))
      ->setRevisionable(TRUE);

    return $fields;
  }

}
