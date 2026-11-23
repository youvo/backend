<?php

namespace Drupal\lettermint_broadcast\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines the BroadcastBuilder plugin attribute.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class BroadcastBuilder extends Plugin {

  /**
   * Constructs a BroadcastBuilder attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The human-readable name of the builder.
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly TranslatableMarkup $label,
    public readonly ?string $deriver = NULL,
  ) {}

}
