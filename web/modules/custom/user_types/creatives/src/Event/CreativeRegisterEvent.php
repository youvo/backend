<?php

namespace Drupal\creatives\Event;

use Drupal\Component\EventDispatcher\Event;
use Drupal\creatives\Entity\Creative;
use Drupal\youvo\Event\TimestampedEventInterface;

/**
 * Defines a creative create event.
 *
 * The registration mail is sent by a subscriber with the priority -100. A
 * subscriber that subscribes the creative to newsletters runs before it and
 * sets the labels of their topics, so that the mail names them.
 */
class CreativeRegisterEvent extends Event implements TimestampedEventInterface {

  /**
   * The labels of the topics the creative subscribed to with the registration.
   *
   * @var string[]
   */
  protected array $topicLabels = [];

  /**
   * Constructs a CreativeRegisterEvent object.
   *
   * @param \Drupal\creatives\Entity\Creative $creative
   *   The creative.
   * @param string $link
   *   The registration link.
   * @param int|null $timestamp
   *   The time the creative registered, NULL for now.
   * @param bool $newsletter
   *   Whether the creative asked for the newsletters with the registration.
   */
  public function __construct(
    protected Creative $creative,
    protected string $link,
    protected ?int $timestamp = NULL,
    protected bool $newsletter = FALSE,
  ) {}

  /**
   * Sets the labels of the topics the creative subscribed to.
   *
   * @param string[] $labels
   *   The topic labels, in the order the mail lists them.
   */
  public function setTopicLabels(array $labels): static {
    $this->topicLabels = $labels;
    return $this;
  }

  /**
   * Gets the created creative.
   */
  public function getCreative(): Creative {
    return $this->creative;
  }

  /**
   * Gets the registration link.
   */
  public function getLink(): string {
    return $this->link;
  }

  /**
   * Gets the time the creative registered, NULL for now.
   */
  public function getTimestamp(): ?int {
    return $this->timestamp;
  }

  /**
   * Gets the labels of the topics the creative subscribed to.
   *
   * @return string[]
   *   The topic labels, empty when the creative subscribed to none.
   */
  public function getTopicLabels(): array {
    return $this->topicLabels;
  }

  /**
   * Checks whether the creative asked for the newsletters.
   */
  public function wantsNewsletter(): bool {
    return $this->newsletter;
  }

}
