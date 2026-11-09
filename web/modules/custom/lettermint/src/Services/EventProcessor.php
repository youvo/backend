<?php

namespace Drupal\lettermint\Services;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\lettermint\Entity\LettermintEventInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Event\LettermintWebhook;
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
   * stays unprocessed and the queue retries it.
   */
  public function process(LettermintEventInterface $event): void {

    if ($event->isProcessed()) {
      return;
    }

    $webhook = LettermintWebhook::tryFrom($event->getType());
    $message = $this->resolveMessage($event);
    $link = NULL;
    $destination_url = $event->getData()['destination_url'] ?? NULL;
    if ($webhook === LettermintWebhook::MessageClicked && $message && is_string($destination_url) && $destination_url !== '') {
      $link = $this->linkMatcher->match($message, $destination_url);
    }

    $event->setMessageEntityId($message ? (int) $message->id() : NULL);
    $event->setLinkId($link ? (int) $link->id() : NULL);

    // The changes are not saved yet, so a failed dispatch leaves the row
    // untouched.
    if ($webhook !== NULL) {
      $class = $webhook->eventClass();
      $this->eventDispatcher->dispatch(new $class($event, $message, $link));
    }

    $event->setProcessed(TRUE)->save();
  }

  /**
   * Finds the message by the UUID in the metadata, then by the message ID.
   */
  protected function resolveMessage(LettermintEventInterface $event): ?LettermintMessageInterface {

    $storage = $this->entityTypeManager->getStorage('lettermint_message');
    $uuid = $event->getData()['metadata']['message'] ?? NULL;
    $message_id = $event->get('message_id')->value;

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
