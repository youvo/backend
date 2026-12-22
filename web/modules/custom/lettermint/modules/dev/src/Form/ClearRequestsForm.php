<?php

namespace Drupal\lettermint_dev\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\lettermint_dev\Service\RequestLog;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Deletes every row of the webhook request log.
 */
class ClearRequestsForm extends FormBase {

  public function __construct(
    protected RequestLog $requestLog,
  ) {}

  /**
   * Creates the form.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('lettermint_dev.request_log'),
    );
  }

  /**
   * Gets the form ID.
   */
  public function getFormId(): string {
    return 'lettermint_dev_clear_requests';
  }

  /**
   * Builds the form with its one button.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Clear the log'),
    ];
    return $form;
  }

  /**
   * Clears the log.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->requestLog->clear();
    $this->messenger()->addStatus($this->t('The webhook log is cleared.'));
    $form_state->setRedirect('lettermint_dev.webhooks');
  }

}
