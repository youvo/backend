<?php

namespace Drupal\lettermint_campaign\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines the CampaignAudience plugin attribute.
 *
 * A CampaignAudience plugin decides who receives a campaign.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class CampaignAudience extends Plugin {

  /**
   * Constructs a CampaignAudience attribute.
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
