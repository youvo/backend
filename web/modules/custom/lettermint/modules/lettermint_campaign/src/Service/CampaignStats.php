<?php

namespace Drupal\lettermint_campaign\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Plugin\Exception\PluginNotFoundException;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Service\LettermintStats;
use Drupal\lettermint\StatsRates;
use Drupal\lettermint_campaign\CampaignPromotionManager;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Plugin\CampaignPromotion\CampaignPromotionInterface;

/**
 * Gives the numbers of a campaign, which its day-30 snapshot stores.
 *
 * The numbers never say what one recipient did. They hold only scalars,
 * IDs and plain strings, so a closed campaign can store them as they are.
 * Promoted entities are named by type and ID only: a snapshot is kept
 * forever, and an entity's label can be a person's name.
 */
class CampaignStats {

  /**
   * The seconds of the outcome window before and after sending.
   */
  const int OUTCOME_WINDOW = 14 * 86400;

  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LettermintStats $lettermintStats,
    protected CampaignPromotionManager $promotionManager,
    protected TimeInterface $time,
  ) {}

  /**
   * Gets the numbers of a campaign, the stored snapshot once it is closed.
   *
   * Test messages never count. The outcomes compare the 14 days before
   * sending with the 14 days after, and are available once those have
   * passed; before, and for a campaign that wasn't sent, they are NULL.
   *
   * @return array{counts: array<string, int>, rates: array<string, float|null>, targets: array<string, array<string, mixed>>, outcomes_from: int|null, outcomes_to: int|null, outcomes_available: bool}
   *   The numbers:
   *   - counts: LettermintStats::counts() of the campaign's messages;
   *   - rates: StatsRates::fromCounts() of those;
   *   - targets: per promoted entity, keyed by "{type}:{id}" and ordered by
   *     impressions, its type and ID (no label), the counts of
   *     LettermintStats::linkCounts(), the click rate per click-tracked
   *     impression, and the outcomes as before and after, or NULL when not
   *     available or when the entity or the plugin that picked it is gone;
   *   - outcomes_from, outcomes_to: the outcome window, NULL before sending
   *     finished;
   *   - outcomes_available: whether the window has passed.
   */
  public function forCampaign(CampaignInterface $campaign): array {

    if ($campaign->getStatus() === CampaignInterface::STATUS_CLOSED) {
      return $campaign->getStats();
    }

    $filter = ['tags' => ['campaign' => (string) $campaign->id()]];
    $counts = $this->lettermintStats->counts($filter);
    $sent_at = $campaign->getSentAt();
    $outcomes_from = $sent_at === NULL ? NULL : $sent_at - static::OUTCOME_WINDOW;
    $outcomes_to = $sent_at === NULL ? NULL : $sent_at + static::OUTCOME_WINDOW;
    $outcomes_available = $outcomes_to !== NULL
      && $this->time->getCurrentTime() >= $outcomes_to;

    $link_counts = $this->lettermintStats->linkCounts($filter, 'target');
    // Links without a target are not promoted entities.
    unset($link_counts['']);
    uasort($link_counts, static fn (array $a, array $b) => $b['impressions'] <=> $a['impressions']);
    $entities = $this->loadTargets(array_keys($link_counts));
    $plugin_ids = $outcomes_available ? $this->targetPlugins($campaign) : [];

    $targets = [];
    foreach ($link_counts as $key => $link_row) {
      [$target_type, $target_id] = explode(':', (string) $key, 2);
      $entity = $entities[$key] ?? NULL;
      $outcomes = NULL;
      if ($outcomes_available && $entity !== NULL && isset($plugin_ids[$key])) {
        $outcomes = $this->outcomes($campaign, $plugin_ids[$key], $entity);
      }
      $targets[$key] = [
        'target_type' => $target_type,
        'target_id' => $target_id,
        ...$link_row,
        'click_rate' => $link_row['click_tracked_impressions'] > 0
          ? (float) $link_row['clicks'] / $link_row['click_tracked_impressions']
          : NULL,
        'outcomes' => $outcomes,
      ];
    }

    return [
      'counts' => $counts,
      'rates' => StatsRates::fromCounts($counts),
      'targets' => $targets,
      'outcomes_from' => $outcomes_from,
      'outcomes_to' => $outcomes_to,
      'outcomes_available' => $outcomes_available,
    ];
  }

  /* Targets and outcomes. */

  /**
   * Loads the promoted entities that still exist.
   *
   * @param array<int|string> $keys
   *   The targets as "{type}:{id}".
   *
   * @return \Drupal\Core\Entity\EntityInterface[]
   *   The entities, keyed by "{type}:{id}".
   */
  protected function loadTargets(array $keys): array {

    $ids_by_type = [];
    foreach ($keys as $key) {
      [$target_type, $target_id] = explode(':', (string) $key, 2);
      $ids_by_type[$target_type][] = $target_id;
    }

    $entities = [];
    foreach ($ids_by_type as $target_type => $ids) {
      if (!$this->entityTypeManager->hasDefinition($target_type)) {
        continue;
      }
      $storage = $this->entityTypeManager->getStorage($target_type);
      foreach ($storage->loadMultiple($ids) as $entity) {
        $entities[$target_type . ':' . $entity->id()] = $entity;
      }
    }
    return $entities;
  }

  /**
   * Gets the promotion plugin that picked each target of a campaign.
   *
   * When several plugins picked the same entity, the first plugin ID in
   * alphabetical order counts its outcomes.
   *
   * @return array<string, string>
   *   The plugin IDs, keyed by "{type}:{id}".
   */
  protected function targetPlugins(CampaignInterface $campaign): array {

    $query = $this->database->select('lettermint_message_link', 'l');
    $query->join('lettermint_message', 'm', 'm.id = l.message');
    $query->join('lettermint_message__tags', 't', 't.entity_id = m.id');
    $query->fields('l', ['target_type', 'target_id', 'plugin']);
    $query->distinct();
    $query->condition('t.tags_name', 'campaign');
    $query->condition('t.tags_value', (string) $campaign->id());
    $query->condition('m.test', 0);
    $query->condition('m.status', LettermintMessageInterface::STATUS_ACCEPTED);
    $query->isNotNull('l.plugin');
    $query->orderBy('l.plugin', 'DESC');

    $plugin_ids = [];
    foreach ($query->execute() as $record) {
      $plugin_ids[$record->target_type . ':' . $record->target_id] = $record->plugin;
    }
    return $plugin_ids;
  }

  /**
   * Counts the outcomes of a target before and after sending.
   *
   * @return array{before: int, after: int}|null
   *   The outcomes, or NULL when the plugin is gone.
   */
  protected function outcomes(CampaignInterface $campaign, string $plugin_id, EntityInterface $entity): ?array {

    $settings = [];
    foreach ($campaign->getPromotions() as $promotion) {
      if ($promotion['plugin_id'] === $plugin_id) {
        $settings = $promotion['settings'];
        break;
      }
    }

    try {
      $plugin = $this->promotionManager->createInstance($plugin_id, $settings);
    }
    catch (PluginNotFoundException) {
      return NULL;
    }
    if (!$plugin instanceof CampaignPromotionInterface) {
      return NULL;
    }

    $sent_at = (int) $campaign->getSentAt();
    $from = $sent_at - static::OUTCOME_WINDOW;
    $to = $sent_at + static::OUTCOME_WINDOW;
    return [
      'before' => $plugin->outcomes($entity, $from, $sent_at),
      'after' => $plugin->outcomes($entity, $sent_at, $to),
    ];
  }

}
