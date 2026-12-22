<?php

namespace Drupal\lettermint\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\DeliveryStatus;
use Drupal\lettermint\Entity\LettermintRouteInterface;
use Drupal\lettermint\Entity\LettermintSuppressionInterface;

/**
 * Tells whether mails to an address are known not to arrive.
 *
 * This is about transactional mails: a suppression that blocks only broadcast
 * mails, such as an unsubscribe from a newsletter, is no problem.
 */
class MailHealth {

  use StringTranslationTrait;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LettermintSync $lettermintSync,
    protected SuppressionMirror $suppressionMirror,
  ) {}

  /**
   * Describes why mails to an address do not arrive.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   The problem, or NULL when no problem is known.
   */
  public function problem(string $email): ?TranslatableMarkup {

    foreach ($this->suppressionMirror->forEmail($email) as $suppression) {
      if ($this->blocksTransactional($suppression)) {
        return $this->t('Lettermint does not deliver mails to this address (@reason).', [
          '@reason' => $suppression->getReason(),
        ]);
      }
    }

    $storage = $this->entityTypeManager->getStorage('lettermint_message');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('email', $email)
      ->exists('delivery_status')
      ->sort('created', 'DESC')
      ->sort('id', 'DESC')
      ->range(0, 1)
      ->execute();
    if ($ids === []) {
      return NULL;
    }

    /** @var \Drupal\lettermint\Entity\LettermintMessageInterface $last_message */
    $last_message = $storage->load(reset($ids));
    $status = $last_message->getDeliveryStatus();
    if ($status === DeliveryStatus::HardBounced->value) {
      return $this->t('The last mail to this address did not arrive.');
    }

    return NULL;
  }

  /**
   * Checks whether a suppression blocks transactional mails.
   *
   * One of a single route counts unless it is a known broadcast route: the
   * IDs of the routes are known only after a sync.
   */
  protected function blocksTransactional(LettermintSuppressionInterface $suppression): bool {

    if ($suppression->getAppliesTo() === 'broadcast') {
      return FALSE;
    }
    if ($suppression->getScope() !== 'route') {
      return TRUE;
    }

    $routes = $this->entityTypeManager
      ->getStorage('lettermint_route')
      ->loadByProperties([
        'route_type' => LettermintRouteInterface::ROUTE_TYPE_BROADCAST,
      ]);
    foreach ($routes as $route) {
      $route_id = $this->lettermintSync->getRouteId((string) $route->id());
      if ($route_id !== NULL && $route_id === $suppression->getRouteId()) {
        return FALSE;
      }
    }
    return TRUE;
  }

}
