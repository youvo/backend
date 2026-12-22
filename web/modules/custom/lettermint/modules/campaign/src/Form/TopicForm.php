<?php

namespace Drupal\lettermint_campaign\Form;

use Drupal\Core\Entity\EntityForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\lettermint\Entity\LettermintRouteInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;

/**
 * Provides the form to add and edit a topic.
 */
class TopicForm extends EntityForm {

  /**
   * Builds the fields of the topic.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function form(array $form, FormStateInterface $form_state): array {

    $form = parent::form($form, $form_state);
    $topic = $this->entity;
    if (!$topic instanceof TopicInterface) {
      return $form;
    }

    $route_options = [];
    $routes = $this->entityTypeManager
      ->getStorage('lettermint_route')
      ->loadByProperties(['route_type' => LettermintRouteInterface::ROUTE_TYPE_BROADCAST]);
    foreach ($routes as $route) {
      $route_options[$route->id()] = $route->label();
    }

    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Label'),
      '#default_value' => $topic->label(),
      '#maxlength' => 255,
      '#required' => TRUE,
    ];
    $form['id'] = [
      '#type' => 'machine_name',
      '#default_value' => $topic->id(),
      '#maxlength' => 64,
      '#machine_name' => [
        'exists' => '\Drupal\lettermint_campaign\Entity\Topic::load',
        'source' => ['label'],
        'replace_pattern' => '[^a-z0-9_]+',
        'replace' => '_',
      ],
      '#disabled' => !$topic->isNew(),
      '#description' => $this->t('Messages of the topic carry this ID as their "topic" tag.'),
    ];
    $form['description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Description'),
      '#default_value' => $topic->getDescription(),
      '#description' => $this->t('Tells people what they get when they subscribe.'),
      '#rows' => 3,
    ];

    // Fieldsets only group the form; the values stay at the top level.
    $form['sending'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Route and sender'),
    ];
    $form['sending']['route'] = [
      '#type' => 'select',
      '#title' => $this->t('Route'),
      '#options' => $route_options,
      '#default_value' => $topic->getRouteSlug(),
      '#empty_option' => $this->t('- Select -'),
      '#required' => TRUE,
      '#description' => $this->t('The broadcast route that sends the campaigns of this topic.'),
    ];
    $form['sending']['from_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('From name'),
      '#default_value' => $topic->getFromName(),
      '#maxlength' => 255,
    ];
    $form['sending']['from_address'] = [
      '#type' => 'email',
      '#title' => $this->t('From address'),
      '#default_value' => $topic->getFromAddress(),
      '#required' => TRUE,
    ];
    $form['consent'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Consent'),
    ];
    $form['consent']['double_opt_in'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Double opt-in'),
      '#default_value' => $topic->needsDoubleOptIn(),
      '#description' => $this->t('Subscribers have to confirm their subscription by mail.'),
    ];
    $form['consent']['consent_text'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Consent text'),
      '#default_value' => $topic->getConsentText(),
      '#rows' => 3,
      '#description' => $this->t('Changing the text raises the consent version. Current version: @version.', [
        '@version' => $topic->getConsentVersion(),
      ]),
    ];
    $form['weight'] = [
      '#type' => 'number',
      '#title' => $this->t('Weight'),
      '#default_value' => $topic->getWeight(),
      '#description' => $this->t('Topics with a lower weight are listed first.'),
    ];

    return $form;
  }

  /**
   * Saves the topic and returns to the topic list.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $status = parent::save($form, $form_state);
    $this->messenger()->addStatus($this->t('Saved the topic %label.', [
      '%label' => $this->entity->label(),
    ]));
    $form_state->setRedirectUrl($this->entity->toUrl('collection'));
    return $status;
  }

}
