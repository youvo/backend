<?php

namespace Drupal\lettermint\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\lettermint\Entity\LettermintEventInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Event\WebhookEventType;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Turns a stored webhook event into one Drupal event.
 */
class EventProcessor {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EventDispatcherInterface $eventDispatcher,
    protected LinkMatcher $linkMatcher,
  ) {}

  /**
   * Resolves the message and link of a stored event and dispatches it.
   *
   * A subscriber exception propagates before the row is saved, so the row
   * stays unprocessed; the queue worker records the error.
   */
  public function process(LettermintEventInterface $stored_event): void {

    // The privacy cleanup empties an event that waited too long.
    if ($stored_event->isProcessed() || $stored_event->getPayload() === []) {
      return;
    }

    $event_type = WebhookEventType::tryFrom($stored_event->getType());
    $message = $this->resolveMessage($stored_event);
    $link = NULL;
    $destination_url = $stored_event->getData()['destination_url'] ?? NULL;
    if ($event_type === WebhookEventType::MessageClicked && $message && is_string($destination_url) && $destination_url !== '') {
      $link = $this->linkMatcher->match($message, $destination_url);
    }

    $stored_event->setMessageEntityId($message ? (int) $message->id() : NULL);
    $stored_event->setLinkId($link ? (int) $link->id() : NULL);

    // The changes are not saved yet, so a failed dispatch leaves the row
    // untouched.
    if ($event_type !== NULL) {
      $event_class = $event_type->eventClass();
      $event = new $event_class($stored_event, $message, $link);
      $this->eventDispatcher->dispatch($event);
    }

    $stored_event->setProcessed(TRUE)->save();
  }

  /**
   * Finds the message by the UUID in the metadata, then by the message ID.
   */
  protected function resolveMessage(LettermintEventInterface $stored_event): ?LettermintMessageInterface {

    $storage = $this->entityTypeManager->getStorage('lettermint_message');
    $uuid = $stored_event->getData()['metadata']['message'] ?? NULL;
    $message_id = $stored_event->get('message_id')->value;

    $messages = [];
    if (is_string($uuid) && $uuid !== '') {
      $messages = $storage->loadByProperties(['uuid' => $uuid]);
    }
    if (!$messages && is_string($message_id) && $message_id !== '') {
      $messages = $storage->loadByProperties(['message_id' => $message_id]);
    }

    $message = reset($messages);
    return $message instanceof LettermintMessageInterface ? $message : NULL;
  }

}
