<?php

namespace Drupal\lettermint_dev\Form;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\lettermint_dev\Service\Fixtures;
use Drupal\lettermint_dev\Service\RequestLog;
use Drupal\lettermint_dev\Service\WebhookSender;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Posts the body of a logged delivery again.
 */
class ReplayForm extends FormBase {

  public function __construct(
    protected Fixtures $fixtures,
    protected RequestLog $requestLog,
    protected WebhookSender $webhookSender,
  ) {}

  /**
   * Creates the form.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('lettermint_dev.fixtures'),
      $container->get('lettermint_dev.request_log'),
      $container->get('lettermint_dev.webhook_sender'),
    );
  }

  /**
   * Gets the form ID.
   */
  public function getFormId(): string {
    return 'lettermint_dev_replay';
  }

  /**
   * Builds the form with its two buttons.
   */
  public function buildForm(array $form, FormStateInterface $form_state, int $request_id = 0): array {
    $form['request_id'] = ['#type' => 'value', '#value' => $request_id];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['replay'] = [
      '#type' => 'submit',
      '#value' => $this->t('Replay'),
      '#submit' => ['::replay'],
    ];
    $form['actions']['replay_new_id'] = [
      '#type' => 'submit',
      '#value' => $this->t('Replay with new id'),
      '#submit' => ['::replayWithNewId'],
    ];
    return $form;
  }

  /**
   * Replays the delivery with its envelope ID.
   */
  public function replay(array &$form, FormStateInterface $form_state): void {
    $this->send($form_state, FALSE);
  }

  /**
   * Replays the delivery with a new envelope ID.
   */
  public function replayWithNewId(array &$form, FormStateInterface $form_state): void {
    $this->send($form_state, TRUE);
  }

  /**
   * Required by the form interface; the buttons have their own handlers.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {}

  /* Sending. */

  /**
   * Sends the body of the logged delivery and shows the new row.
   */
  protected function send(FormStateInterface $form_state, bool $new_id): void {
    $row = $this->requestLog->load((int) $form_state->getValue('request_id'));
    $envelope = $row === NULL ? NULL : Json::decode($row['body']);
    if (!is_array($envelope)) {
      $this->messenger()
        ->addError($this->t('The logged body is not a JSON envelope.'));
      return;
    }
    $envelope = $this->fixtures->prepare($envelope, NULL, $new_id);
    if (!is_string($envelope['id'] ?? NULL)) {
      $this->messenger()
        ->addError($this->t('The logged body has no envelope id.'));
      return;
    }
    $row_id = $this->webhookSender->send($envelope, 'replay', TRUE);
    if ($row_id === NULL) {
      $this->messenger()
        ->addError($this->t('The webhook secret is not configured.'));
      return;
    }
    $row = $this->requestLog->load($row_id);
    $trace = $row['trace'] ?? NULL;
    if ($row['verdict']['duplicate'] ?? FALSE) {
      $duplicate = $this->t('The event was sent as a duplicate, so it was not processed again.');
      $this->messenger()->addStatus($duplicate);
    }
    elseif (!empty($trace['failed'])) {
      $warning = $this->t('The event was sent, but processing failed. See the Processing tab.');
      $this->messenger()->addWarning($warning);
    }
    else {
      $this->messenger()->addStatus($this->t('The event was sent.'));
    }
    $form_state->setRedirect('lettermint_dev.webhooks.request', ['request_id' => $row_id]);
  }

}
