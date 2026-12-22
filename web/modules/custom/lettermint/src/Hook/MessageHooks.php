<?php

namespace Drupal\lettermint\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\lettermint\Entity\LettermintMessageInterface;

/**
 * Hook implementations for Lettermint messages.
 */
class MessageHooks {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_ENTITY_TYPE_delete() for lettermint_message.
   *
   * Deletes the links of the message.
   */
  #[Hook('lettermint_message_delete')]
  public function lettermintMessageDelete(LettermintMessageInterface $message): void {
    $storage = $this->entityTypeManager->getStorage('lettermint_message_link');
    $link_ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('message', $message->id())
      ->execute();
    $storage->delete($storage->loadMultiple($link_ids));
  }

}
