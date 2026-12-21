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

  /**
   * Implements hook_gin_ignore_sticky_form_actions().
   *
   * The confirm, preference and unsubscribe forms keep their buttons below
   * the text: Gin would move them into the sticky bar, which recipients
   * without the admin toolbar never see. Logged-in users would get an error
   * page after the confirm and unsubscribe forms, because their results drop
   * the buttons and Gin still renders those of the first build.
   *
   * @return string[]
   *   The ids of the forms.
   */
  #[Hook('gin_ignore_sticky_form_actions')]
  public function ginIgnoreStickyFormActions(): array {
    return [
      'lettermint_campaign_confirm_subscription',
      'lettermint_campaign_preferences',
      'lettermint_campaign_unsubscribe',
    ];
  }

}
