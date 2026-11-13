<?php

namespace Drupal\lettermint\Service;

use Drupal\Core\Database\Connection;

/**
 * Counts Lettermint messages and their outcomes in one aggregate query.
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
