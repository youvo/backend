<?php

namespace Drupal\lettermint_campaign\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\ContentEntityConfirmFormBase;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Lock\LockAcquiringException;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Service\CampaignSender;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Cancels a campaign that is a draft, scheduled or sending.
 */
class CampaignCancelForm extends ContentEntityConfirmFormBase {

  public function __construct(
    protected CampaignSender $campaignSender,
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
      $container->get('entity.repository'),
      $container->get('entity_type.bundle.info'),
      $container->get('datetime.time'),
    );
  }

  /**
   * Gets the question.
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Cancel %label?', ['%label' => $this->entity->label()]);
  }

  /**
   * Gets the description.
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('A canceled campaign is never sent. When it is sending, the messages that are still queued are not sent; messages Lettermint already accepted can not be recalled. This can not be undone.');
  }

  /**
   * Gets the text of the confirm button.
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Cancel campaign');
  }

  /**
   * Gets the text of the link back.
   */
  public function getCancelText(): TranslatableMarkup {
    return $this->t('Keep campaign');
  }

  /**
   * Gets the campaign list as the cancel URL.
   */
  public function getCancelUrl(): Url {
    return $this->entity->toUrl('collection');
  }

  /**
   * Cancels the campaign and its unsent messages.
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
    $form_state->setRedirectUrl($this->getCancelUrl());

    try {
      $canceled = $this->campaignSender->cancel($campaign);
    }
    catch (\LogicException) {
      $this->messenger()
        ->addError($this->t('%label can no longer be canceled.', [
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

    if (!$canceled) {
      $this->messenger()->addError($this->t('%label no longer exists.', [
        '%label' => $campaign->label(),
      ]));
      return;
    }
    $this->messenger()->addStatus($this->t('Canceled %label.', [
      '%label' => $campaign->label(),
    ]));
  }

}
