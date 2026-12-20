<?php

namespace Drupal\lettermint\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\lettermint\Entity\LettermintSuppressionInterface;

/**
 * Mirrors the Lettermint suppressions in Drupal.
 */
class SuppressionMirror {

  public function __construct(
    protected LettermintClientFactory $clientFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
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

    $suppression->set('type', $data['type'] ?? 'email');
    $suppression->set('value', mb_strtolower((string) ($data['value'] ?? '')));
    $suppression->set('scope', $data['scope'] ?? NULL);
    $suppression->set('route_id', $data['route_id'] ?? NULL);
    $suppression->set('applies_to', $data['applies_to'] ?? NULL);
    $suppression->set('reason', $data['reason'] ?? NULL);
    $suppression->set('created_at', $created_at);
    $suppression->save();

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
   * The local rows missing from the list are deleted only after the whole
   * list was read. An API error propagates and deletes nothing.
   *
   * @return array{saved: int, removed: int}|null
   *   The numbers of saved and removed rows, or NULL without a team token.
   */
  public function sync(): ?array {

    $client = $this->clientFactory->get();
    if ($client === NULL || !$this->clientFactory->hasTeamToken()) {
      return NULL;
    }

    // Lettermint lists 30 suppressions per page by default, 100 at most.
    $seen = [];
    $page_query = ['page' => ['size' => 100]];
    foreach ($client->suppressions->iterate($page_query) as $remote) {
      /** @var array<string, mixed> $data */
      $data = $remote->toArray();
      $this->upsert($data);
      $seen[] = (string) $data['id'];
    }

    $storage = $this->entityTypeManager->getStorage('lettermint_suppression');
    $query = $storage->getQuery()->accessCheck(FALSE);
    if (!empty($seen)) {
      $query->condition('suppression_id', $seen, 'NOT IN');
    }
    $stale = $storage->loadMultiple($query->execute());
    $storage->delete($stale);

    return ['saved' => count($seen), 'removed' => count($stale)];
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
