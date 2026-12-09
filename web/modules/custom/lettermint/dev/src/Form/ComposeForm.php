<?php

namespace Drupal\lettermint_dev\Form;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_dev\Controller\WebhooksController;
use Drupal\lettermint_dev\Service\Fixtures;
use Drupal\lettermint_dev\Service\RequestLog;
use Drupal\lettermint_dev\Service\WebhookSender;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Composes a webhook event and sends it to this site as Lettermint would.
 *
 * The editor is prefilled from a fixture (?fixture=<type>) or from a logged
 * delivery (?request=<id>), or filled by pasting the output of export-event.
 */
class ComposeForm extends FormBase {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected Fixtures $fixtures,
    protected RequestLog $requestLog,
    protected WebhookSender $webhookSender,
  ) {}

  /**
   * Creates the form.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('lettermint_dev.fixtures'),
      $container->get('lettermint_dev.request_log'),
      $container->get('lettermint_dev.webhook_sender'),
    );
  }

  /**
   * Gets the form ID.
   */
  public function getFormId(): string {
    return 'lettermint_dev_compose';
  }

  /**
   * Builds the form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {

    $fixture_links = [];
    foreach (array_keys($this->fixtures->list()) as $type) {
      $fixture_links[] = Link::createFromRoute(
        $type,
        'lettermint_dev.webhooks.compose',
        [],
        ['query' => ['fixture' => $type]],
      )->toRenderable();
    }
    $form['fixtures'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('Load a fixture'),
      '#items' => $fixture_links,
    ];

    $form['paste'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Paste exported event'),
      '#description' => $this->t('The output of the export-event command. When filled, it replaces the editor.'),
      '#rows' => 4,
    ];
    $form['editor'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Envelope'),
      '#description' => $this->t('The JSON envelope of the webhook delivery.'),
      '#default_value' => $this->prefill(),
      '#rows' => 20,
    ];
    $form['message_id'] = [
      '#type' => 'number',
      '#title' => $this->t('Message ID'),
      '#description' => $this->t('Optional. The ID of the Lettermint message the event is about; its UUID is set in the metadata.'),
      '#min' => 1,
    ];
    $form['new_id'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('New envelope ID'),
      '#default_value' => TRUE,
    ];
    $form['process'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Process straight away'),
      '#default_value' => TRUE,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Send'),
    ];
    return $form;
  }

  /**
   * Checks the envelope and the message.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {

    $pasted = trim($form_state->getValue('paste'));
    $text = $pasted ?: trim($form_state->getValue('editor'));
    $envelope = Json::decode($text);
    if (!is_array($envelope) || !is_string($envelope['id'] ?? NULL) || !is_string($envelope['event'] ?? NULL)) {
      $form_state->setErrorByName(
        'editor',
        $this->t('The envelope must be a JSON object with an "id" and an "event" string.'),
      );
      return;
    }
    $form_state->set('envelope', $envelope);

    $message_id = $form_state->getValue('message_id');
    if ($message_id !== '' && $message_id !== NULL) {
      $message = $this->entityTypeManager
        ->getStorage('lettermint_message')
        ->load($message_id);
      if (!$message instanceof LettermintMessageInterface) {
        $form_state->setErrorByName(
          'message_id',
          $this->t('There is no message with this ID.'),
        );
        return;
      }
      $form_state->set('message', $message);
    }
  }

  /**
   * Sends the envelope and shows the new log row.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $envelope = $this->fixtures->prepare(
      $form_state->get('envelope'),
      $form_state->get('message'),
      (bool) $form_state->getValue('new_id'),
    );
    $source = $this->getRequest()->query->has('request') ? 'replay' : 'compose';
    $process = (bool) $form_state->getValue('process');
    $row_id = $this->webhookSender->send($envelope, $source, $process);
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

  /* Prefill. */

  /**
   * Gets the pretty JSON of the logged delivery or fixture in the query.
   */
  protected function prefill(): string {
    $query = $this->getRequest()->query;
    $envelope = NULL;
    if ($query->has('request')) {
      $row = $this->requestLog->load($query->getInt('request'));
      $envelope = $row === NULL ? NULL : Json::decode($row['body']);
    }
    elseif ($query->has('fixture')) {
      $envelope = $this->fixtures->load($query->getString('fixture'));
    }
    return is_array($envelope) ? WebhooksController::prettyJson($envelope) : '';
  }

}
