<?php

namespace Drupal\lettermint_campaign\Entity;

use Drupal\Core\Config\Entity\ConfigEntityInterface;

/**
 * Provides an interface for topics.
 *
 * The ID of a topic is the value of the "topic" tag of its messages.
 */
interface TopicInterface extends ConfigEntityInterface {

  /**
   * The pattern an ID has to match.
   */
  const string ID_PATTERN = '/^[a-z0-9_]{1,64}$/';

  /**
   * Gets the description.
   */
  public function getDescription(): string;

  /**
   * Gets the slug of the broadcast route.
   */
  public function getRouteSlug(): string;

  /**
   * Gets the name of the sender.
   */
  public function getFromName(): string;

  /**
   * Gets the address of the sender.
   */
  public function getFromAddress(): string;

  /**
   * Gets the sender as "Name <address>", quoted for a mail header.
   */
  public function getFrom(): string;

  /**
   * Checks whether a subscription has to be confirmed by mail.
   */
  public function needsDoubleOptIn(): bool;

  /**
   * Gets the consent text.
   */
  public function getConsentText(): string;

  /**
   * Gets the version of the consent text.
   */
  public function getConsentVersion(): int;

  /**
   * Gets the weight.
   */
  public function getWeight(): int;

  /**
   * Checks whether any user has a subscription row for the topic.
   *
   * Rows of every status count: they are the proof of consent.
   */
  public function hasSubscriptions(): bool;

  /**
   * Checks whether any campaign references the topic.
   *
   * Campaigns of every status count: they are records.
   */
  public function hasCampaigns(): bool;

}
