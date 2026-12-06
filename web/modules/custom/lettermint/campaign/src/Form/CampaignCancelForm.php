<?php

namespace Drupal\lettermint_campaign\Form;

use Drupal\Core\Entity\ContentEntityConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\lettermint_campaign\Entity\CampaignInterface;

/**
 * Cancels a campaign that is a draft, scheduled or sending.
 */
class CampaignCancelForm extends ContentEntityConfirmFormBase {

  /**
   * Gets the question.
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Cancel %label?', ['%label' => $this->entity->label()]);
  }

  /**
   * Gets the description.
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('A canceled campaign is never sent. When it is sending, the messages that are still queued are not sent; messages Lettermint already accepted can not be recalled. This can not be undone.');
  }

  /**
   * Gets the text of the confirm button.
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Cancel campaign');
  }

  /**
   * Gets the text of the link back.
   */
  public function getCancelText(): TranslatableMarkup {
    return $this->t('Keep campaign');
  }

  /**
   * Gets the campaign list as the cancel URL.
   */
  public function getCancelUrl(): Url {
    return $this->entity->toUrl('collection');
  }

  /**
   * Cancels the campaign.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $campaign = $this->entity;
    if (!$campaign instanceof CampaignInterface) {
      return;
    }
    $campaign->cancel()->save();
    $this->messenger()->addStatus($this->t('Canceled %label.', [
      '%label' => $campaign->label(),
    ]));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
