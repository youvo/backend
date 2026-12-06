<?php

namespace Drupal\lettermint_campaign\Form;

use Drupal\Core\Entity\EntityDeleteForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;

/**
 * Deletes a topic, or explains why a topic in use can't go.
 *
 * Subscription rows stay as proof of consent, and campaigns are records whose
 * route and sender come from the topic. So the form shows no delete button
 * while the topic has any, as core's content type delete form does while
 * content exists.
 */
class TopicDeleteForm extends EntityDeleteForm {

  /**
   * Builds the confirmation, or the explanation without a button.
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

    $topic = $this->entity;
    if (!$topic instanceof TopicInterface) {
      return parent::buildForm($form, $form_state);
    }
    $arguments = ['%topic' => $topic->label()];
    if ($topic->hasSubscriptions()) {
      $explanation = $this->t('%topic has subscriptions, which stay as proof of consent. A topic with subscriptions can not be deleted.', $arguments);
    }
    elseif ($topic->hasCampaigns()) {
      $explanation = $this->t('%topic has campaigns, which stay as records. A topic with campaigns can not be deleted.', $arguments);
    }
    else {
      return parent::buildForm($form, $form_state);
    }

    $form['#title'] = $this->getQuestion();
    $form['description'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $explanation,
    ];
    return $form;
  }

}
