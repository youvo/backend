<?php

namespace Drupal\lettermint\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;

/**
 * Counts Lettermint messages, their outcomes and their links.
 *
 * Each count is one aggregate query.
 */
class LettermintStats {

  /**
   * The counts and the conditions they sum up.
   */
  const array COUNTS = [
    'sent' => 'm.accepted_at IS NOT NULL',
    'delivered' => "m.delivery_status = 'delivered'",
    'hard_bounced' => "m.delivery_status = 'hard_bounced'",
    'soft_bounced_pending' => "m.delivery_status = 'soft_bounced'",
    'not_sent' => "m.delivery_status IN ('failed', 'suppressed', 'policy_rejected')",
    'complaints' => 'm.spam_complaint_at IS NOT NULL',
    'unsubscribes' => 'm.unsubscribed_at IS NOT NULL',
    'open_tracked_delivered' => "m.track_opens = 1 AND m.delivery_status = 'delivered'",
    'click_tracked_delivered' => "m.track_clicks = 1 AND m.delivery_status = 'delivered'",
    'opened' => 'm.track_opens = 1 AND m.opened_at IS NOT NULL',
    'privacy_only' => 'm.track_opens = 1 AND m.privacy_opened_at IS NOT NULL AND m.opened_at IS NULL',
    'clicked' => 'm.track_clicks = 1 AND m.clicked_at IS NOT NULL',
    'both_tracked_engaged' => 'm.track_opens = 1 AND m.track_clicks = 1 AND (m.opened_at IS NOT NULL OR m.clicked_at IS NOT NULL)',
    'both_tracked_clicked' => 'm.track_opens = 1 AND m.track_clicks = 1 AND m.clicked_at IS NOT NULL',
  ];

  /**
   * The link counts and the expressions they sum up.
   */
  const array LINK_COUNTS = [
    'impressions' => 'COUNT(*)',
    'open_tracked_impressions' => "SUM(CASE WHEN m.track_opens = 1 AND m.delivery_status = 'delivered' THEN 1 ELSE 0 END)",
    'click_tracked_impressions' => "SUM(CASE WHEN m.track_clicks = 1 AND m.delivery_status = 'delivered' THEN 1 ELSE 0 END)",
    'clicks' => 'SUM(CASE WHEN m.track_clicks = 1 AND l.clicked_at IS NOT NULL THEN 1 ELSE 0 END)',
    'total_clicks' => 'SUM(CASE WHEN m.track_clicks = 1 THEN COALESCE(l.click_count, 0) ELSE 0 END)',
  ];

  public function __construct(
    protected Connection $database,
  ) {}

  /**
   * Counts the messages and their outcomes, test messages excluded.
   *
   * @param array{route?: string|string[], message_type?: string|string[], tags?: array<string, string>, from?: int, to?: int} $filter
   *   The filter: routes, message types, tags (all must match), and the
   *   accepted_at range from (inclusive) to (exclusive). A range leaves out
   *   messages Lettermint never accepted, such as queued or failed sends.
   * @param string|null $group_by
   *   NULL, 'route' or 'message_type'.
   *
   * @return array<string, int>|array<string|int, array<string, int>>
   *   One row of counts, or with a group the rows keyed by the group value;
   *   messages without a route are grouped under ''.
   */
  public function counts(array $filter = [], ?string $group_by = NULL): array {

    if (!in_array($group_by, [NULL, 'route', 'message_type'], TRUE)) {
      throw new \InvalidArgumentException("Cannot group by '$group_by'.");
    }

    $query = $this->database->select('lettermint_message', 'm');
    $query->condition('m.test', 0);
    $query->addExpression('COUNT(*)', 'recipients');
    foreach (static::COUNTS as $name => $condition) {
      $query->addExpression("SUM(CASE WHEN $condition THEN 1 ELSE 0 END)", $name);
    }

    $this->addFilter($query, $filter);

    if ($group_by === NULL) {
      return static::castRow($query->execute()->fetchAssoc());
    }

    $query->addField('m', $group_by, 'group_value');
    $query->groupBy("m.$group_by");
    $rows = [];
    foreach ($query->execute() as $record) {
      $row = (array) $record;
      $group_value = $row['group_value'];
      unset($row['group_value']);
      $rows[$group_value] = static::castRow($row);
    }
    return $rows;
  }

  /**
   * Counts the impressions and clicks of message links, grouped.
   *
   * Only links of messages Lettermint accepted count; test messages and
   * messages that were queued, failed or canceled are left out, although
   * they can have link rows.
   * - impressions: the link rows of those messages;
   * - open_tracked_impressions and click_tracked_impressions: the rows of
   *   delivered messages that track opens or clicks, the denominators of the
   *   engagement rates as in counts();
   * - clicks: the rows of click-tracked messages with a human click, so each
   *   recipient counts once (unique clicks);
   * - total_clicks: the sum of their human clicks, repeated ones included.
   *
   * @param array{route?: string|string[], message_type?: string|string[], tags?: array<string, string>, from?: int, to?: int} $filter
   *   The filter of the messages, as in counts().
   * @param string $group_by
   *   'target' (entity type and ID), 'position' or 'reason'.
   *
   * @return array<string|int, array<string, int>>
   *   The counts keyed by the group value: "{type}:{id}" for a target, the
   *   position or the reason. Links without one are grouped under ''.
   */
  public function linkCounts(array $filter, string $group_by): array {

    $group_fields = match ($group_by) {
      'target' => ['target_type', 'target_id'],
      'position', 'reason' => [$group_by],
      default => throw new \InvalidArgumentException("Cannot group by '$group_by'."),
    };

    $query = $this->database->select('lettermint_message_link', 'l');
    $query->join('lettermint_message', 'm', 'm.id = l.message');
    $query->condition('m.test', 0);
    $query->condition('m.status', LettermintMessageInterface::STATUS_ACCEPTED);
    foreach (static::LINK_COUNTS as $name => $expression) {
      $query->addExpression($expression, $name);
    }
    $this->addFilter($query, $filter);
    foreach ($group_fields as $field) {
      $query->addField('l', $field, "group_$field");
      $query->groupBy("l.$field");
    }

    $rows = [];
    foreach ($query->execute() as $record) {
      $row = (array) $record;
      $group_values = [];
      foreach ($group_fields as $field) {
        $group_values[] = $row["group_$field"];
        unset($row["group_$field"]);
      }
      $group_value = $group_by === 'target' && $group_values[0] !== NULL
        ? implode(':', $group_values)
        : (string) $group_values[0];
      $rows[$group_value] = static::castRow($row);
    }
    return $rows;
  }

  /**
   * Adds the conditions of a filter on the messages "m" to a query.
   *
   * @param \Drupal\Core\Database\Query\SelectInterface $query
   *   The query.
   * @param array{route?: string|string[], message_type?: string|string[], tags?: array<string, string>, from?: int, to?: int} $filter
   *   The filter, as in counts().
   */
  protected function addFilter(SelectInterface $query, array $filter): void {

    foreach (['route', 'message_type'] as $field) {
      if (isset($filter[$field])) {
        $query->condition("m.$field", (array) $filter[$field], 'IN');
      }
    }
    if (isset($filter['from'])) {
      $query->condition('m.accepted_at', $filter['from'], '>=');
    }
    if (isset($filter['to'])) {
      $query->condition('m.accepted_at', $filter['to'], '<');
    }

    // One subquery per tag: unlike a join, a tag stored twice on a message
    // doesn't count the message twice.
    foreach ($filter['tags'] ?? [] as $name => $value) {
      $tag = $this->database->select('lettermint_message__tags', 't');
      $tag->addExpression('1');
      $tag->where('t.entity_id = m.id');
      $tag->condition('t.tags_name', $name);
      $tag->condition('t.tags_value', $value);
      $query->exists($tag);
    }
  }

  /**
   * Casts all counts of a row to integers; SUM() gives NULL on no rows.
   *
   * @param array<string, string|null> $row
   *   The row as fetched.
   *
   * @return array<string, int>
   *   The row with integers.
   */
  protected static function castRow(array $row): array {
    return array_map(static fn ($count) => (int) $count, $row);
  }

}
