<?php

namespace Drupal\lettermint_campaign\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\lettermint_campaign\UnsubscribeMode;

/**
 * Configures how campaign mails handle the unsubscribe.
 */
class CampaignSettingsForm extends ConfigFormBase {

  /**
   * Gets the form ID.
   */
  public function getFormId(): string {
    return 'lettermint_campaign_settings';
  }

  /**
   * Builds the form: the unsubscribe mode.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {

    $options = [];
    foreach (UnsubscribeMode::cases() as $mode) {
      $options[$mode->value] = $mode->label();
    }
    $form['unsubscribe'] = [
      '#type' => 'radios',
      '#title' => $this->t('Unsubscribe'),
      '#options' => $options,
      '#config_target' => 'lettermint_campaign.settings:unsubscribe',
    ];
    $form['unsubscribe'][UnsubscribeMode::Own->value]['#description'] = $this->t("Campaign mails carry the one-click List-Unsubscribe headers with a link to this site that unsubscribes from the campaign's topic. Lettermint adds that link to a mail without an unsubscribe link. It doesn't learn about these unsubscribes, so the campaign stats count none.");
    $form['unsubscribe'][UnsubscribeMode::Hosted->value]['#description'] = $this->t("Lettermint adds its hosted unsubscribe link and the one-click headers, and reports each unsubscribe by webhook. A link in the mail template that looks like an unsubscribe link counts as the mail's own: Lettermint then puts it in the List-Unsubscribe header without one-click. Word the preference link in the footer as preferences.");

    return parent::buildForm($form, $form_state);
  }

  /**
   * Gets the names of the editable config objects.
   */
  protected function getEditableConfigNames(): array {
    return ['lettermint_campaign.settings'];
  }

}
