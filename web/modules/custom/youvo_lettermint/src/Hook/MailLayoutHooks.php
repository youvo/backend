<?php

namespace Drupal\youvo_lettermint\Hook;

use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\Markup;

/**
 * Hook implementations that put Lettermint mails into youvo's mail layout.
 *
 * The yv theme compiles both layouts from MJML: the wrap of the transactional
 * mails and the campaign mail.
 */
class MailLayoutHooks {

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Implements hook_theme_suggestions_HOOK_alter() for email_wrap.
   *
   * The subscription mails get the wrap of the transactional mails.
   */
  #[Hook('theme_suggestions_email_wrap_alter')]
  public function themeSuggestionsEmailWrapAlter(array &$suggestions, array $variables): void {
    if (in_array('email_wrap__lettermint_campaign__subscription', $suggestions, TRUE)) {
      $suggestions[] = 'email_wrap__mailer';
    }
  }

  /**
   * Implements hook_preprocess_HOOK() for lettermint_campaign_message.
   *
   * Sets the inbox preview text from the preheader. Trailing invisible
   * characters keep the start of the mail from repeating after it in the
   * preview. The logo and the footer link to the website: the backend's front
   * page is for staff only.
   */
  #[Hook('preprocess_lettermint_campaign_message')]
  public function preprocessLettermintCampaignMessage(array &$variables): void {
    $preheader = (string) $variables['preheader'];
    $variables['preview'] = $preheader === '' ? '' : Markup::create(Html::escape($preheader) . str_repeat('&nbsp;&zwnj;', 80));
    $settings = $this->configFactory->get('youvo.settings');
    $variables['website_url'] = rtrim((string) $settings->get('website_url'), '/');
  }

}
