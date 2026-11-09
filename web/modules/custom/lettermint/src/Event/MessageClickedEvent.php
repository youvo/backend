<?php

namespace Drupal\lettermint\Event;

/**
 * Dispatched for a message.clicked webhook.
 */
class MessageClickedEvent extends LettermintWebhookEventBase {

  /**
   * Gets the ID of the clicked link, if it was matched.
   */
  public function getLinkId(): ?int {
    return $this->storedEvent->getLinkId();
  }

  /**
   * Gets the URL that was clicked.
   */
  public function getDestinationUrl(): ?string {
    return $this->storedEvent->get('destination_url')->value;
  }

  /**
   * Gets the position of the clicked link in the message.
   */
  public function getLinkIndex(): ?int {
    $index = $this->storedEvent->get('link_index')->value;
    return $index === NULL ? NULL : (int) $index;
  }

}
