<?php

namespace Drupal\lettermint\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\lettermint\Entity\LettermintEventInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintMessageLinkInterface;

/**
 * Base class of the events that carry one Lettermint webhook.
 *
 * It keeps the message and link protected, so that subclasses decide whether
 * they expose them.
 */
abstract class LettermintWebhookEventBase extends Event {

  public function __construct(
    protected LettermintEventInterface $storedEvent,
    protected ?LettermintMessageInterface $message,
    protected ?LettermintMessageLinkInterface $link,
  ) {}

  /**
   * Gets the ID of the webhook envelope.
   */
  public function getEventId(): string {
    return $this->storedEvent->getEventId();
  }

  /**
   * Gets the Lettermint event type, such as message.delivered.
   */
  public function getType(): string {
    return $this->storedEvent->getType();
  }

  /**
   * Gets the Lettermint ID of the message.
   */
  public function getLettermintMessageId(): ?string {
    return $this->storedEvent->get('message_id')->value;
  }

  /**
   * Gets the time the event occurred at Lettermint.
   */
  public function getOccurredAt(): int {
    return $this->storedEvent->getOccurredAt();
  }

  /**
   * Gets the ID of the route the message went through.
   */
  public function getRouteId(): ?string {
    $route_id = $this->storedEvent->getPayload()['context']['route_id'] ?? NULL;
    return is_string($route_id) ? $route_id : NULL;
  }

  /**
   * Gets the tags of the message.
   *
   * @return array<mixed>
   *   The tags as Lettermint sent them.
   */
  public function getTags(): array {
    $tags = $this->getData()['tags'] ?? [];
    return is_array($tags) ? $tags : [];
  }

  /**
   * Gets the metadata of the message.
   *
   * @return array<mixed>
   *   The metadata as Lettermint sent it.
   */
  public function getMetadata(): array {
    $metadata = $this->getData()['metadata'] ?? [];
    return is_array($metadata) ? $metadata : [];
  }

  /**
   * Gets the data of the webhook envelope.
   *
   * Protected, so that the anonymous engagement events don't leak the
   * recipient through it.
   *
   * @return array<string, mixed>
   *   The data part of the envelope.
   */
  protected function getData(): array {
    return $this->storedEvent->getData();
  }

  /**
   * Gets the stored webhook event.
   *
   * Protected for the same reason as getData().
   */
  protected function getStoredEvent(): LettermintEventInterface {
    return $this->storedEvent;
  }

}
