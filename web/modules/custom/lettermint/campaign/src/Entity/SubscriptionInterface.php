<?php

namespace Drupal\lettermint_campaign\Entity;

use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Provides an interface for subscriptions.
 *
 * One row per user and topic, with the proof of consent. Only the
 * subscription manager changes the status and the consent fields.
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
   * The user unsubscribed through Lettermint's hosted link.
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
   * Loads the subscription of a user to a topic.
   */
  public static function loadByUserAndTopic(int $uid, string $topic_id): ?SubscriptionInterface;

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
   * Gets the time of the confirmation by mail.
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
   * Gets the version of the consent text the user agreed to.
   */
  public function getConsentVersion(): ?int;

  /**
   * Gets the way of the last change.
   */
  public function getSource(): ?string;

}
