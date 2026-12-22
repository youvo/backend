<?php

namespace Drupal\lettermint_campaign\Hook;

use Drupal\Component\Utility\Html;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\Markup;

/**
 * Theme hook implementations of the campaign module.
 */
class CampaignThemeHooks {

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
          'langcode' => '',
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
   * Implements hook_preprocess_HOOK() for lettermint_campaign_message.
   *
   * Sets the inbox preview text from the preheader. Trailing invisible
   * characters keep the start of the mail from repeating after it in the
   * preview.
   */
  #[Hook('preprocess_lettermint_campaign_message')]
  public function preprocessLettermintCampaignMessage(array &$variables): void {
    $preheader = (string) $variables['preheader'];
    $padding = str_repeat('&nbsp;&zwnj;', 80);
    $variables['preview'] = $preheader === '' ? '' : Markup::create(Html::escape($preheader) . $padding);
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
