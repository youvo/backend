<?php

namespace Drupal\lettermint_campaign\Entity;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\user\EntityOwnerInterface;

/**
 * Provides an interface for campaigns.
 *
 * A campaign is one curated send to the subscribers of a topic. Its workflow
 * is draft → scheduled → sending → sent → closed, plus canceled. The
 * transition methods check TRANSITIONS, set the fields and don't save.
 *
 * The audience and each promotion are stored as a plugin ID with the
 * plugin's settings, an associative array that is passed to the plugin as
 * its configuration:
 * - getAudienceId() and getAudienceSettings() give the CampaignAudience
 *   plugin, by default "topic_subscribers";
 * - getPromotions() gives the CampaignPromotion plugins in the order of the
 *   campaign, each as ['plugin_id' => string, 'settings' => array].
 * The settings and the stats are serialized and hold only scalars, IDs and
 * plain strings, never objects.
 */
interface CampaignInterface extends ContentEntityInterface, EntityChangedInterface, EntityOwnerInterface {

  /**
   * Staff compose the campaign.
   */
  const string STATUS_DRAFT = 'draft';

  /**
   * Cron starts sending the campaign at its scheduled time.
   */
  const string STATUS_SCHEDULED = 'scheduled';

  /**
   * The messages of the campaign are being created and sent.
   */
  const string STATUS_SENDING = 'sending';

  /**
   * No message of the campaign is queued any more.
   */
  const string STATUS_SENT = 'sent';

  /**
   * Tracking has ended and the stats are frozen, 30 days after sending.
   */
  const string STATUS_CLOSED = 'closed';

  /**
   * The campaign was canceled; queued messages are not sent.
   */
  const string STATUS_CANCELED = 'canceled';

  /**
   * The statuses each transition is allowed from, keyed by transition.
   *
   * A transition's key is the name of its method.
   */
  const array TRANSITIONS = [
    'schedule' => [self::STATUS_DRAFT],
    'unschedule' => [self::STATUS_SCHEDULED],
    'startSending' => [self::STATUS_SCHEDULED],
    'markSent' => [self::STATUS_SENDING],
    'close' => [self::STATUS_SENT],
    'cancel' => [self::STATUS_DRAFT, self::STATUS_SCHEDULED, self::STATUS_SENDING],
  ];

  /**
   * The default audience plugin.
   */
  const string DEFAULT_AUDIENCE = 'topic_subscribers';

  /**
   * Checks whether a transition is allowed from a status.
   */
  public static function isTransitionAllowed(string $transition, string $status): bool;

  /**
   * Schedules the campaign for a time.
   *
   * @throws \LogicException
   *   When the campaign is not a draft.
   */
  public function schedule(int $scheduled_at): static;

  /**
   * Takes the campaign back to a draft and removes the scheduled time.
   *
   * @throws \LogicException
   *   When the campaign is not scheduled.
   */
  public function unschedule(): static;

  /**
   * Marks the campaign as sending.
   *
   * @throws \LogicException
   *   When the campaign is not scheduled.
   */
  public function startSending(int $time): static;

  /**
   * Marks the campaign as sent.
   *
   * @throws \LogicException
   *   When the campaign is not sending.
   */
  public function markSent(int $time): static;

  /**
   * Closes the campaign with the snapshot of its stats.
   *
   * @param int $time
   *   The time of closing.
   * @param array<string, mixed> $stats
   *   The stats snapshot: only scalars, IDs and plain strings, never objects.
   *
   * @throws \LogicException
   *   When the campaign is not sent.
   */
  public function close(int $time, array $stats): static;

  /**
   * Cancels the campaign.
   *
   * Only the status changes. Canceling the messages of a sending campaign is
   * up to the caller.
   *
   * @throws \LogicException
   *   When the campaign is sent, closed or canceled.
   */
  public function cancel(): static;

  /**
   * Sets the promotion plugins.
   *
   * @param array<int, array{plugin_id: string, settings: array<string, mixed>}> $promotions
   *   The plugin IDs with their settings, in order.
   */
  public function setPromotions(array $promotions): static;

  /**
   * Sets the audience plugin.
   *
   * @param string $plugin_id
   *   The ID of the CampaignAudience plugin.
   * @param array<string, mixed> $settings
   *   The settings of the plugin. They hold only scalars, IDs and plain
   *   strings, never objects.
   */
  public function setAudience(string $plugin_id, array $settings): static;

  /**
   * Sets the base URL of the mail's links, or NULL for the current request's.
   */
  public function setBaseUrl(?string $base_url): static;

  /**
   * Checks whether a transition is allowed from the current status.
   */
  public function canTransition(string $transition): bool;

  /**
   * Checks whether the campaign can still be edited.
   */
  public function isEditable(): bool;

  /**
   * Gets the subject.
   */
  public function getSubject(): string;

  /**
   * Gets the preheader.
   */
  public function getPreheader(): string;

  /**
   * Gets the body text.
   */
  public function getBody(): string;

  /**
   * Gets the text format of the body.
   */
  public function getBodyFormat(): ?string;

  /**
   * Gets the base URL of the mail's links.
   *
   * @return string|null
   *   The scheme, host, port and base path the campaign was saved with, or
   *   NULL to use the current request's.
   */
  public function getBaseUrl(): ?string;

  /**
   * Gets the ID of the topic.
   */
  public function getTopicId(): string;

  /**
   * Gets the topic.
   */
  public function getTopic(): ?TopicInterface;

  /**
   * Gets the ID of the audience plugin.
   */
  public function getAudienceId(): string;

  /**
   * Gets the settings of the audience plugin.
   *
   * @return array<string, mixed>
   *   The settings.
   */
  public function getAudienceSettings(): array;

  /**
   * Gets the promotion plugins in the order of the campaign.
   *
   * @return array<int, array{plugin_id: string, settings: array<string, mixed>}>
   *   The plugin IDs with their settings. The settings hold only scalars,
   *   IDs and plain strings, never objects.
   */
  public function getPromotions(): array;

  /**
   * Gets the status.
   */
  public function getStatus(): string;

  /**
   * Gets the scheduled time.
   */
  public function getScheduledAt(): ?int;

  /**
   * Gets the time sending started.
   */
  public function getSendingStartedAt(): ?int;

  /**
   * Gets the time the campaign was sent.
   */
  public function getSentAt(): ?int;

  /**
   * Gets the time the campaign was closed.
   */
  public function getClosedAt(): ?int;

  /**
   * Gets the stats snapshot of a closed campaign.
   *
   * @return array<string, mixed>
   *   The stats, empty before closing. They hold only scalars, IDs and plain
   *   strings, never objects.
   */
  public function getStats(): array;

}
