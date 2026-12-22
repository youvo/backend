<?php

namespace Drupal\lettermint\Event;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The groups of Lettermint webhook event types, as in the Lettermint dashboard.
 */
enum WebhookEventGroup {

  case Delivery;
  case Engagement;
  case Suppressions;

  /**
   * Gets the label of the group.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      static::Delivery => new TranslatableMarkup('Delivery'),
      static::Engagement => new TranslatableMarkup('Engagement'),
      static::Suppressions => new TranslatableMarkup('Suppressions'),
    };
  }

}
