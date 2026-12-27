<?php

namespace Drupal\faq\Form;

use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Form\FormStateInterface;

/**
 * Adds and edits FAQs.
 */
class FaqForm extends ContentEntityForm {

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $result = $this->getEntity()->save();
    $this->messenger()->addStatus($this->t('The FAQ %question has been saved.', [
      '%question' => $this->getEntity()->label(),
    ]));
    $form_state->setRedirect('entity.faq.collection');
    return $result;
  }

}
