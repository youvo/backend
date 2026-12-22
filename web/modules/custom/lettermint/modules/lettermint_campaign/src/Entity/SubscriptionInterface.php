<?php

namespace Drupal\lettermint_campaign\Entity;

use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Provides an interface for subscriptions.
 *
 * One row per user and topic, with the proof of consent. Only the
 * subscription manager changes the status and the consent fields, and it
 * saves each consent change as a new revision.
 */
interface SubscriptionInterface extends ContentEntityInterface {

  /**
   * The user receives the topic.
   */
  const string STATUS_SUBSCRIBED = 'subscribed';

  /**
   * The user subscribed and has not confirmed by mail yet.
   */
  const string STATUS_PENDING = 'pending';

  /**
   * The user does not receive the topic.
   */
  const string STATUS_UNSUBSCRIBED = 'unsubscribed';

  /**
   * The user subscribed when registering.
   */
  const string SOURCE_REGISTRATION = 'registration';

  /**
   * The user changed the subscription on the profile.
   */
  const string SOURCE_PROFILE = 'profile';

  /**
   * The user changed the subscription on the preference page.
   */
  const string SOURCE_PREFERENCES = 'preferences';

  /**
   * The subscription was changed through the API.
   */
  const string SOURCE_API = 'api';

  /**
   * The user unsubscribed through an unsubscribe link.
   *
   * Lettermint's hosted page or the site's one-click link.
   */
  const string SOURCE_UNSUBSCRIBE = 'unsubscribe';

  /**
   * The user marked a message as spam.
   */
  const string SOURCE_SPAM_COMPLAINT = 'spam_complaint';

  /**
   * Staff changed the subscription.
   */
  const string SOURCE_STAFF = 'staff';

  /**
   * The subscription was migrated from an earlier consent.
   */
  const string SOURCE_MIGRATION = 'migration';

  /**
   * A subscribe again was not confirmed in time and went back.
   *
   * Only the housekeeping sets it.
   */
  const string SOURCE_EXPIRED = 'expired';

  /**
   * Loads the subscription of a user to a topic.
   */
  public static function loadByUserAndTopic(int $uid, string $topic_id): ?SubscriptionInterface;

  /**
   * Sets the status.
   *
   * @internal
   *   Only the subscription manager calls this.
   */
  public function setStatus(string $status): static;

  /**
   * Sets the time of the subscription.
   *
   * @internal
   *   Only the subscription manager calls this.
   */
  public function setSubscribedAt(?int $timestamp): static;

  /**
   * Sets the time of the confirmation.
   *
   * @internal
   *   Only the subscription manager calls this.
   */
  public function setConfirmedAt(?int $timestamp): static;

  /**
   * Sets the time of the unsubscription.
   *
   * @internal
   *   Only the subscription manager calls this.
   */
  public function setUnsubscribedAt(?int $timestamp): static;

  /**
   * Sets the time of the last reminder to confirm.
   *
   * @internal
   *   Only the subscription manager calls this.
   */
  public function setRemindedAt(?int $timestamp): static;

  /**
   * Sets the base URL of the confirmation links.
   *
   * @internal
   *   Only the subscription manager calls this.
   */
  public function setBaseUrl(?string $base_url): static;

  /**
   * Sets the version of the consent text the user agreed to.
   *
   * @internal
   *   Only the subscription manager calls this.
   */
  public function setConsentVersion(int $version): static;

  /**
   * Sets the way of the last change.
   *
   * @internal
   *   Only the subscription manager calls this.
   */
  public function setSource(string $source): static;

  /**
   * Sets the time the revision was created.
   *
   * @internal
   *   Only the subscription manager calls this.
   */
  public function setRevisionCreationTime(int $timestamp): static;

  /**
   * Marks the next save as one of the subscription manager.
   *
   * A save without the mark, such as a JSON:API write, is routed through the
   * manager's logic. The mark is removed after the save.
   *
   * @internal
   *   Only the subscription manager calls this.
   */
  public function markSavedByManager(): static;

  /**
   * Gets the ID of the user.
   */
  public function getUserId(): int;

  /**
   * Gets the ID of the topic.
   */
  public function getTopicId(): string;

  /**
   * Gets the topic.
   */
  public function getTopic(): ?TopicInterface;

  /**
   * Gets the status.
   */
  public function getStatus(): string;

  /**
   * Checks whether the user receives the topic.
   */
  public function isSubscribed(): bool;

  /**
   * Gets the time of the subscription.
   */
  public function getSubscribedAt(): ?int;

  /**
   * Gets the time of the confirmation, by mail or by the registration.
   */
  public function getConfirmedAt(): ?int;

  /**
   * Gets the time of the unsubscription.
   */
  public function getUnsubscribedAt(): ?int;

  /**
   * Gets the time of the last reminder to confirm.
   */
  public function getRemindedAt(): ?int;

  /**
   * Gets the base URL of the confirmation links.
   *
   * @return string|null
   *   The scheme, host, port and base path of the request of the latest
   *   subscribe, or NULL when it had none, such as a Drush import.
   */
  public function getBaseUrl(): ?string;

  /**
   * Gets the version of the consent text the user agreed to.
   */
  public function getConsentVersion(): ?int;

  /**
   * Gets the way of the last change.
   */
  public function getSource(): ?string;

  /**
   * Gets the time the revision was created, the time of its consent change.
   */
  public function getRevisionCreationTime(): int;

  /**
   * Checks whether the subscription manager saves the subscription.
   */
  public function isSavedByManager(): bool;

}
