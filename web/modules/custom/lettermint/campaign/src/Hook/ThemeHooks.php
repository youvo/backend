<?php

namespace Drupal\lettermint_campaign\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Theme hook implementations of the campaign module.
 */
class ThemeHooks {

  /**
   * Implements hook_theme().
   *
   * The campaign message is rendered by the campaign builder; a site's theme
   * can override its template.
   *
   * @see \Drupal\lettermint_campaign\Plugin\BroadcastBuilder\CampaignBuilder
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'lettermint_campaign_message' => [
        'variables' => [
          'subject' => '',
          'preheader' => '',
          'body' => NULL,
          'items' => [],
          'preferences_url' => NULL,
        ],
      ],
    ];
  }

}
