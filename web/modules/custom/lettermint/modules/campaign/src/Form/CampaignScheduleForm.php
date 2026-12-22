<?php

namespace Drupal\lettermint_campaign\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Entity\ContentEntityConfirmFormBase;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Lock\LockAcquiringException;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Service\CampaignSender;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Schedules a draft campaign for a time in the future.
 *
 * The sender schedules a fresh copy under the campaign's lock: a confirm
 * form skips entity validation, and the form's copy may be stale.
 */
class CampaignScheduleForm extends ContentEntityConfirmFormBase {

  public function __construct(
    protected CampaignSender $campaignSender,
    protected LettermintClientFactory $clientFactory,
    EntityRepositoryInterface $entity_repository,
    EntityTypeBundleInfoInterface $entity_type_bundle_info,
    TimeInterface $time,
  ) {
    parent::__construct($entity_repository, $entity_type_bundle_info, $time);
  }

  /**
   * Creates the form.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('lettermint_campaign.sender'),
      $container->get('lettermint.client_factory'),
      $container->get('entity.repository'),
      $container->get('entity_type.bundle.info'),
      $container->get('datetime.time'),
    );
  }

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
    if (!$this->clientFactory->hasSendingToken()) {
      $form['sending_token_warning'] = [
        '#theme' => 'status_messages',
        '#message_list' => [
          'warning' => [
            $this->t('No Lettermint sending token is set. Scheduled campaigns start at their time, but their messages wait until a sending token is set in settings.php.'),
          ],
        ],
        '#status_headings' => ['warning' => $this->t('Warning message')],
        '#weight' => -20,
        // The token comes from settings.php, which no cache tag follows.
        '#cache' => ['max-age' => 0],
      ];
    }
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

    $form_state->setRedirectUrl($this->getCancelUrl());

    try {
      $scheduled = $this->campaignSender
        ->schedule($campaign, $scheduled_at->getTimestamp());
    }
    catch (\LogicException) {
      $this->messenger()
        ->addError($this->t('%label can no longer be scheduled.', [
          '%label' => $campaign->label(),
        ]));
      return;
    }
    catch (LockAcquiringException) {
      $this->messenger()
        ->addError($this->t('%label is busy. Try again in a minute.', [
          '%label' => $campaign->label(),
        ]));
      return;
    }

    if (!$scheduled) {
      $this->messenger()->addError($this->t('%label no longer exists.', [
        '%label' => $campaign->label(),
      ]));
      return;
    }
    $this->messenger()->addStatus($this->t('Scheduled %label.', [
      '%label' => $campaign->label(),
    ]));
  }

}
