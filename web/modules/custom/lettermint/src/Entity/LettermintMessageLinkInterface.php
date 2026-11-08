<?php

namespace Drupal\lettermint\Entity;

use Drupal\Core\Entity\ContentEntityInterface;

/**
 * Provides an interface for links in Lettermint messages.
 */
interface LettermintMessageLinkInterface extends ContentEntityInterface {

  /**
   * Gets the ID of the message entity.
   */
  public function getMessageEntityId(): int;

  /**
   * Gets the exact URL in the message.
   */
  public function getDestinationUrl(): string;

  /**
   * Gets the entity type of the link target.
   */
  public function getTargetType(): ?string;

  /**
   * Gets the entity ID of the link target.
   */
  public function getTargetId(): ?string;

}
