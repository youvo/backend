<?php

namespace Drupal\youvo_lettermint\Plugin\Field;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Field\FieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;

/**
 * Computes whether a user chose the newsletter, from their subscriptions.
 *
 * TRUE with a subscribed or pending subscription to any topic: a pending
 * one was chosen and awaits the confirmation. A write only marks the list;
 * the user update hook passes it to the subscription manager after the save.
 *
 * @see \Drupal\youvo_lettermint\Hook\UserFieldHooks::userUpdate()
 */
class LettermintNewsletterItemList extends FieldItemList implements CacheableDependencyInterface {

  use ComputedItemListTrait;

  /**
   * Whether a written value differs from the computed one.
   */
  protected bool $changed = FALSE;

  /**
   * Sets the value and marks a change by a write.
   *
   * The entity sets its initial values without notifying, which is no write.
   * Writing the current value again changes nothing, so a client that sends
   * all attributes back doesn't subscribe to topics the user left.
   */
  public function setValue($values, $notify = TRUE): void {
    $before = $notify ? (bool) $this->value : NULL;
    parent::setValue($values, $notify);
    $this->valueComputed = TRUE;
    if ($notify) {
      $this->changed = (bool) $this->value !== $before;
    }
  }

  /**
   * Forgets the change once the manager applied it.
   */
  public function resetChanged(): void {
    $this->changed = FALSE;
  }

  /**
   * Whether a write changed the value, which the manager still has to apply.
   */
  public function isChanged(): bool {
    return $this->changed;
  }

  /**
   * Gets the cache contexts.
   */
  public function getCacheContexts(): array {
    return [];
  }

  /**
   * Gets the cache tags: any change of a subscription may change the value.
   */
  public function getCacheTags(): array {
    return ['lettermint_subscription_list'];
  }

  /**
   * Gets the cache max age.
   */
  public function getCacheMaxAge(): int {
    return Cache::PERMANENT;
  }

  /**
   * Computes the value from the user's subscriptions.
   */
  protected function computeValue(): void {

    $uid = $this->getEntity()->id();
    $count = 0;
    if ($uid !== NULL) {
      $count = (int) \Drupal::entityTypeManager()
        ->getStorage('lettermint_subscription')
        ->getQuery()
        ->accessCheck(FALSE)
        ->condition('user', $uid)
        ->condition('status', [
          SubscriptionInterface::STATUS_SUBSCRIBED,
          SubscriptionInterface::STATUS_PENDING,
        ], 'IN')
        ->count()
        ->execute();
    }

    $this->list[0] = $this->createItem(0, $count > 0);
  }

}
