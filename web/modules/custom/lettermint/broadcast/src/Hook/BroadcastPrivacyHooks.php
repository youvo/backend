<?php

namespace Drupal\lettermint_broadcast\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\lettermint\Entity\LettermintRouteInterface;
use Drupal\lettermint_broadcast\Service\BroadcastPayloads;
use Drupal\user\UserInterface;

/**
 * Hook implementations that remove personal data from broadcasts.
 */
class BroadcastPrivacyHooks {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected BroadcastPayloads $payloads,
  ) {}

  /**
   * Implements hook_user_predelete().
   *
   * Deletes the stored payloads of the account's broadcast messages, which
   * hold the recipient. Runs before the base module's hook_user_delete()
   * detaches the messages from the account.
   */
  #[Hook('user_predelete')]
  public function userPredeleteDeletePayloads(UserInterface $account): void {

    $storage = $this->entityTypeManager->getStorage('lettermint_message');
    $message_ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('user', $account->id())
      ->condition('message_type', LettermintRouteInterface::ROUTE_TYPE_BROADCAST)
      ->execute();
    if ($message_ids === []) {
      return;
    }

    $uuids = [];
    foreach ($storage->loadMultiple($message_ids) as $message) {
      $uuids[] = $message->uuid();
    }
    $this->payloads->delete($uuids);
  }

}
