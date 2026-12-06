<?php

namespace Drupal\lettermint_campaign\Form;

use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Entity\ContentEntityConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\lettermint_campaign\Entity\CampaignInterface;

/**
 * Schedules a draft campaign for a time in the future.
 */
class CampaignScheduleForm extends ContentEntityConfirmFormBase {

  /**
   * Builds the confirmation with the time to send.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = parent::buildForm($form, $form_state);
    $form['scheduled_at'] = [
      '#type' => 'datetime',
      '#title' => $this->t('Send at'),
      '#description' => $this->t('Cron starts sending the campaign at its first run after this time. The recipients are the subscribers at that moment.'),
      '#required' => TRUE,
      '#weight' => -10,
    ];
    return $form;
  }

  /**
   * Checks that the time is in the future.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): CampaignInterface {
    $campaign = parent::validateForm($form, $form_state);
    $scheduled_at = $form_state->getValue('scheduled_at');
    $is_future = $scheduled_at instanceof DrupalDateTime
      && $scheduled_at->getTimestamp() > $this->time->getCurrentTime();
    if (!$is_future) {
      $form_state->setErrorByName('scheduled_at', $this->t('The time to send has to be in the future.'));
    }
    return $campaign;
  }

  /**
   * Gets the question.
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Schedule %label?', ['%label' => $this->entity->label()]);
  }

  /**
   * Gets the description.
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('Until it is sending, the campaign stays editable and can be unscheduled.');
  }

  /**
   * Gets the text of the confirm button.
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Schedule');
  }

  /**
   * Gets the campaign list as the cancel URL.
   */
  public function getCancelUrl(): Url {
    return $this->entity->toUrl('collection');
  }

  /**
   * Schedules the campaign.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {

    $campaign = $this->entity;
    $scheduled_at = $form_state->getValue('scheduled_at');
    if (!$campaign instanceof CampaignInterface || !$scheduled_at instanceof DrupalDateTime) {
      return;
    }

    $campaign->schedule($scheduled_at->getTimestamp())->save();
    $this->messenger()->addStatus($this->t('Scheduled %label.', [
      '%label' => $campaign->label(),
    ]));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
