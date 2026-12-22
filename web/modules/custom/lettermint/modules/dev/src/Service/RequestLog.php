<?php

namespace Drupal\lettermint_dev\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;

/**
 * Keeps the newest logged webhook deliveries.
 */
class RequestLog {

  /**
   * The most rows the log keeps.
   */
  const int LIMIT = 500;

  /**
   * The table of the log.
   */
  const string TABLE = 'lettermint_dev_request';

  public function __construct(
    protected Connection $database,
    protected TimeInterface $time,
  ) {}

  /**
   * Logs a delivery and drops the rows beyond the limit.
   *
   * @param array<string, mixed> $row
   *   The columns, with headers and verdict as arrays.
   *
   * @return int
   *   The ID of the new row.
   */
  public function add(array $row): int {

    $row['headers'] = Json::encode($row['headers']);
    $row['verdict'] = Json::encode($row['verdict']);
    $row['created'] = $this->time->getRequestTime();
    $id = (int) $this->database->insert(static::TABLE)->fields($row)->execute();

    $oldest_kept = $this->database
      ->select(static::TABLE, 'r')
      ->fields('r', ['id'])
      ->orderBy('id', 'DESC')
      ->range(static::LIMIT - 1, 1)
      ->execute()
      ->fetchField();
    if ($oldest_kept !== FALSE) {
      $this->database
        ->delete(static::TABLE)
        ->condition('id', $oldest_kept, '<')
        ->execute();
    }
    return $id;
  }

  /**
   * Records how the site processed the event of an envelope.
   *
   * The trace goes to the newest row of the delivery that stored the event.
   *
   * @param string $envelope_id
   *   The envelope ID.
   * @param array<string, mixed> $trace
   *   The listener trace.
   * @param array<string, mixed> $snapshots
   *   The row snapshots before and after.
   */
  public function setProcessing(string $envelope_id, array $trace, array $snapshots): void {
    $id = $this->newestId($envelope_id, TRUE);
    if ($id === NULL) {
      return;
    }
    $this->database
      ->update(static::TABLE)
      ->fields([
        'trace' => Json::encode($trace),
        'snapshots' => Json::encode($snapshots),
      ])
      ->condition('id', $id)
      ->execute();
  }

  /**
   * Deletes the rows created before a time.
   *
   * @param int $created_before
   *   The Unix time; older rows go.
   */
  public function purge(int $created_before): void {
    $this->database
      ->delete(static::TABLE)
      ->condition('created', $created_before, '<')
      ->execute();
  }

  /**
   * Deletes every row.
   */
  public function clear(): void {
    $this->database->truncate(static::TABLE)->execute();
  }

  /**
   * Loads a row.
   *
   * @return array<string, mixed>|null
   *   The row with decoded JSON columns, or NULL.
   */
  public function load(int $id): ?array {
    $row = $this->database
      ->select(static::TABLE, 'r')
      ->fields('r')
      ->condition('id', $id)
      ->execute()
      ->fetchAssoc();
    return $row ? $this->decode($row) : NULL;
  }

  /**
   * Finds the ID of the newest row of an envelope.
   *
   * @param string $envelope_id
   *   The envelope ID.
   * @param bool $stored_only
   *   Whether to consider only the rows of deliveries that stored the event.
   */
  public function newestId(string $envelope_id, bool $stored_only = FALSE): ?int {
    $query = $this->database
      ->select(static::TABLE, 'r')
      ->fields('r', ['id'])
      ->condition('envelope_id', $envelope_id);
    if ($stored_only) {
      $query->condition('stored', 1);
    }
    $id = $query->orderBy('id', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchField();
    return $id === FALSE ? NULL : (int) $id;
  }

  /**
   * Lists the rows, newest first.
   *
   * @return array<int, array<string, mixed>>
   *   The rows with decoded JSON columns, keyed by ID.
   */
  public function list(int $limit, int $offset): array {
    $result = $this->database
      ->select(static::TABLE, 'r')
      ->fields('r')
      ->orderBy('id', 'DESC')
      ->range($offset, $limit)
      ->execute();
    $rows = [];
    foreach ($result->fetchAll(FetchAs::Associative) as $row) {
      $rows[(int) $row['id']] = $this->decode($row);
    }
    return $rows;
  }

  /**
   * Counts the rows.
   */
  public function count(): int {
    return (int) $this->database
      ->select(static::TABLE, 'r')
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Decodes the JSON columns of a row.
   *
   * @param array<string, mixed> $row
   *   The stored row.
   *
   * @return array<string, mixed>
   *   The row with decoded JSON columns.
   */
  protected function decode(array $row): array {
    foreach (['headers', 'verdict', 'trace', 'snapshots'] as $column) {
      $row[$column] = $row[$column] === NULL ? NULL : Json::decode($row[$column]);
    }
    return $row;
  }

}
