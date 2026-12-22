<?php

namespace Drupal\lettermint\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\lettermint\Entity\LettermintSuppressionInterface;
use Psr\Log\LoggerInterface;

/**
 * Mirrors the Lettermint suppressions in Drupal.
 */
class SuppressionMirror {

  public function __construct(
    protected LettermintClientFactory $clientFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Stores a suppression, or updates the row of its ID.
   *
   * A missing type means an email suppression.
   *
   * @param array<string, mixed> $data
   *   The suppression as the Team API lists it: id, type, value, scope,
   *   route_id, applies_to, reason and created_at (ISO 8601 or a Unix
   *   timestamp).
   *
   * @return \Drupal\lettermint\Entity\LettermintSuppressionInterface
   *   The stored suppression.
   */
  public function upsert(array $data): LettermintSuppressionInterface {

    $suppression_id = (string) $data['id'];
    $suppression = $this->load($suppression_id);
    if ($suppression === NULL) {
      /** @var \Drupal\lettermint\Entity\LettermintSuppressionInterface $suppression */
      $suppression = $this->entityTypeManager
        ->getStorage('lettermint_suppression')
        ->create(['suppression_id' => $suppression_id]);
    }

    $created_at = $data['created_at'] ?? NULL;
    if (is_string($created_at)) {
      $created_at = strtotime($created_at) ?: NULL;
    }

    // The daily sync lists every row again; only changed rows are saved.
    $values = [
      'type' => $data['type'] ?? 'email',
      'value' => mb_strtolower((string) ($data['value'] ?? '')),
      'scope' => $data['scope'] ?? NULL,
      'route_id' => $data['route_id'] ?? NULL,
      'applies_to' => $data['applies_to'] ?? NULL,
      'reason' => $data['reason'] ?? NULL,
      'created_at' => $created_at,
    ];
    $changed = $suppression->isNew();
    foreach ($values as $field_name => $value) {
      if ((string) $suppression->get($field_name)->value !== (string) $value) {
        $suppression->set($field_name, $value);
        $changed = TRUE;
      }
    }
    if ($changed) {
      $suppression->save();
    }

    return $suppression;
  }

  /**
   * Deletes the row of a suppression ID, if there is one.
   */
  public function remove(string $suppression_id): void {
    $this->load($suppression_id)?->delete();
  }

  /**
   * Replaces the mirror with the suppressions Lettermint lists.
   *
   * Only the suppressions that apply to the site's project are mirrored:
   * those of no project (global and team ones) and those of the project or
   * one of its routes. Without a project ID in settings.php every
   * suppression is mirrored.
   * The local rows missing from the list are deleted only after the whole
   * list was read. An API error propagates and deletes nothing.
   *
   * @return array{mirrored: int, removed: int}|null
   *   The numbers of mirrored and removed rows, or NULL without a team token.
   */
  public function sync(): ?array {

    $client = $this->clientFactory->get();
    if ($client === NULL || !$this->clientFactory->hasTeamToken()) {
      return NULL;
    }

    // Read before the list, so that a row a webhook adds during the sync is
    // not taken for a stale one.
    $storage = $this->entityTypeManager->getStorage('lettermint_suppression');
    $local = $storage->getQuery()->accessCheck(FALSE)->execute();

    // Lettermint lists 30 suppressions per page by default, 100 at most.
    // The list has filters for scope and project, but its docs don't say
    // whether a project filter includes route rows, so the rows are
    // filtered here.
    $seen = [];
    $page_query = ['page' => ['size' => 100]];
    foreach ($client->suppressions->iterate($page_query) as $remote) {
      /** @var array<string, mixed> $data */
      $data = $remote->toArray();
      if ($this->appliesToSite($data)) {
        $seen[] = $this->upsert($data)->id();
      }
    }

    $stale = array_diff($local, $seen);

    // An empty list for a filled mirror more likely means a token of
    // another team than that every suppression was removed. The mirror
    // stays; a real removal reaches it by webhook or by the next sync that
    // lists any suppression.
    if ($seen === [] && $stale !== []) {
      $this->logger->warning(
        'Lettermint lists no suppressions for this site, but the mirror holds @count. The mirror was kept; check that the team token belongs to the team of the project.',
        ['@count' => count($stale)],
      );
      return ['mirrored' => 0, 'removed' => 0];
    }

    $storage->delete($storage->loadMultiple($stale));
    return ['mirrored' => count($seen), 'removed' => count($stale)];
  }

  /**
   * Finds the suppressions that apply to an email address.
   *
   * @return \Drupal\lettermint\Entity\LettermintSuppressionInterface[]
   *   The suppressions of the address and of its domain.
   */
  public function forEmail(string $email): array {

    $email = mb_strtolower($email);
    $domain = substr($email, strrpos($email, '@') + 1);

    $storage = $this->entityTypeManager->getStorage('lettermint_suppression');
    $query = $storage->getQuery()->accessCheck(FALSE);

    // A suppression applies to the address itself or to its whole domain.
    $address = $query->andConditionGroup()
      ->condition('type', 'email')
      ->condition('value', $email);
    $whole_domain = $query->andConditionGroup()
      ->condition('type', 'domain')
      ->condition('value', $domain);
    $address_or_domain = $query->orConditionGroup()
      ->condition($address)
      ->condition($whole_domain);
    $ids = $query->condition($address_or_domain)->execute();

    /** @var \Drupal\lettermint\Entity\LettermintSuppressionInterface[] $suppressions */
    $suppressions = $storage->loadMultiple($ids);
    return $suppressions;
  }

  /**
   * Checks whether a listed suppression applies to the site's project.
   *
   * A row without a project applies: a global or team one, or a route row
   * whose project Lettermint doesn't name (not yet checked against the live
   * API). Dropping one of the site's own route rows would be worse than
   * keeping another's.
   *
   * @param array<string, mixed> $data
   *   The suppression as the Team API lists it.
   */
  protected function appliesToSite(array $data): bool {
    $project_id = $this->clientFactory->getProjectId();
    $row_project_id = $data['project_id'] ?? NULL;
    return $project_id === NULL || $row_project_id === NULL || $row_project_id === $project_id;
  }

  /**
   * Loads the row of a suppression ID.
   */
  protected function load(string $suppression_id): ?LettermintSuppressionInterface {
    $suppressions = $this->entityTypeManager
      ->getStorage('lettermint_suppression')
      ->loadByProperties(['suppression_id' => $suppression_id]);
    $suppression = reset($suppressions);
    return $suppression instanceof LettermintSuppressionInterface ? $suppression : NULL;
  }

}
