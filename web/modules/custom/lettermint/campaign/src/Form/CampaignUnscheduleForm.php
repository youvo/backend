<?php

namespace Drupal\lettermint_campaign\Form;

use Drupal\Core\Entity\ContentEntityConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\lettermint_campaign\Entity\CampaignInterface;

/**
 * Takes a scheduled campaign back to a draft.
 */
class CampaignUnscheduleForm extends ContentEntityConfirmFormBase {

  /**
   * Gets the question.
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Unschedule %label?', ['%label' => $this->entity->label()]);
  }

  /**
   * Gets the description.
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('The campaign becomes a draft again and is not sent until it is scheduled.');
  }

  /**
   * Gets the text of the confirm button.
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Unschedule');
  }

  /**
   * Gets the campaign list as the cancel URL.
   */
  public function getCancelUrl(): Url {
    return $this->entity->toUrl('collection');
  }

  /**
   * Unschedules the campaign.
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
    $campaign->unschedule()->save();
    $this->messenger()->addStatus($this->t('%label is a draft again.', [
      '%label' => $campaign->label(),
    ]));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
