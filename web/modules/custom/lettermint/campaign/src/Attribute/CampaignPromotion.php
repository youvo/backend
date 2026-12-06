<?php

namespace Drupal\lettermint_campaign\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines the CampaignPromotion plugin attribute.
 *
 * A CampaignPromotion plugin decides what each recipient of a campaign sees.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class CampaignPromotion extends Plugin {

  /**
   * Constructs a CampaignPromotion attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The human-readable name of the plugin.
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly TranslatableMarkup $label,
    public readonly ?string $deriver = NULL,
  ) {}

}
