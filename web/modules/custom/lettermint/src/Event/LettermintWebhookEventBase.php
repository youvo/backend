<?php

namespace Drupal\lettermint\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\lettermint\Entity\LettermintEventInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintMessageLinkInterface;

/**
 * Base class of the events that carry one Lettermint webhook.
 *
 * It only offers getters that don't identify a person, because the opens and
 * clicks must stay anonymous. Person-level events add PersonEventTrait.
 */
abstract class LettermintWebhookEventBase extends Event {

  public function __construct(
    protected LettermintEventInterface $event,
    protected ?LettermintMessageInterface $message,
    protected ?LettermintMessageLinkInterface $link,
  ) {}

  /**
   * Gets the ID of the webhook envelope.
   */
  public function getEventId(): string {
    return $this->event->getEventId();
  }

  /**
   * Gets the Lettermint event type, such as message.delivered.
   */
  public function getType(): string {
    return $this->event->getType();
  }

  /**
   * Gets the Lettermint ID of the message.
   */
  public function getMessageId(): ?string {
    return $this->event->get('message_id')->value;
  }

  /**
   * Gets the time the event occurred at Lettermint.
   */
  public function getOccurredAt(): int {
    return $this->event->getOccurredAt();
  }

  /**
   * Gets the ID of the route the message went through.
   */
  public function getRouteId(): ?string {
    $route_id = $this->event->getPayload()['context']['route_id'] ?? NULL;
    return is_string($route_id) ? $route_id : NULL;
  }

  /**
   * Gets the tags of the message.
   *
   * @return array<mixed>
   *   The tags as Lettermint sent them.
   */
  public function getTags(): array {
    $tags = $this->event->getData()['tags'] ?? [];
    return is_array($tags) ? $tags : [];
  }

  /**
   * Gets the metadata of the message.
   *
   * @return array<mixed>
   *   The metadata as Lettermint sent it.
   */
  public function getMetadata(): array {
    $metadata = $this->event->getData()['metadata'] ?? [];
    return is_array($metadata) ? $metadata : [];
  }

  /**
   * Gets the ID of the Lettermint message entity.
   */
  public function getMessageEntityId(): ?int {
    return $this->event->getMessageEntityId();
  }

  /**
   * Gets the tracking event ID that ties repeated opens or clicks together.
   */
  public function getTrackingEventId(): ?string {
    return $this->event->getTrackingEventId();
  }

  /**
   * Gets the revision of the bot classification.
   */
  public function getClassificationRevision(): int {
    return $this->event->getClassificationRevision();
  }

  /**
   * Gets the bot classification.
   */
  public function getClassification(): ?string {
    return $this->event->get('classification')->value;
  }

  /**
   * Checks whether the event counts for engagement metrics.
   */
  public function countsForMetrics(): bool {
    return $this->event->countsForMetrics();
  }

  /**
   * Checks whether a privacy proxy, such as Apple's, caused the event.
   */
  public function isPrivacyProxy(): bool {
    return $this->getClassification() === 'privacy_proxy';
  }

  /**
   * Checks whether an earlier revision of the same event was stored.
   */
  public function isRevision(): bool {
    return $this->event->hasEarlierRevision();
  }

}
