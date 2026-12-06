<?php

namespace Drupal\lettermint_campaign\Form;

use Drupal\Core\Entity\EntityDeleteForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;

/**
 * Deletes a topic, or explains why a topic with subscriptions can't go.
 *
 * The subscription rows stay as proof of consent, so the form shows no
 * delete button while the topic has any, as core's content type delete form
 * does while content exists.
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
    if (!$topic instanceof TopicInterface || !$topic->hasSubscriptions()) {
      return parent::buildForm($form, $form_state);
    }

    $form['#title'] = $this->getQuestion();
    $form['description'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('%topic has subscriptions, which stay as proof of consent. A topic with subscriptions can not be deleted.', [
        '%topic' => $topic->label(),
      ]),
    ];
    return $form;
  }

}
