<?php

namespace Drupal\lettermint_campaign\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\ContentEntityConfirmFormBase;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Service\CampaignSender;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sends a test of a draft or scheduled campaign to chosen addresses.
 *
 * The addresses are the staff member's own and the check recipients from
 * the settings. The sender refuses any other address, also a hand-posted one.
 */
class CampaignTestSendForm extends ContentEntityConfirmFormBase {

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
   * Builds the form with a checkbox per allowed address.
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
    // The current user's own address is one of the options.
    $form['#cache']['contexts'][] = 'user';
    $addresses = $this->campaignSender->testAddresses($this->currentUser());
    if ($addresses === []) {
      $form['description']['#markup'] = $this->t('There is no address to send a test to: your account has no email address and no check recipients are configured.');
      unset($form['actions']['submit']);
      return $form;
    }

    $options = [];
    foreach ($addresses as $address) {
      $options[$address] = $address;
    }
    $form['addresses'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Send to'),
      '#options' => $options,
      '#required' => TRUE,
      '#weight' => -10,
    ];
    return $form;
  }

  /**
   * Gets the question.
   */
  public function getQuestion(): TranslatableMarkup {
    $label = $this->entity->label();
    return $this->t('Send a test of %label?', ['%label' => $label]);
  }

  /**
   * Gets the description.
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('A test has the subject prefix "[Test]" and no link to the email preferences. It does not count for the campaign, which stays unchanged.');
  }

  /**
   * Gets the text of the confirm button.
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Send test');
  }

  /**
   * Gets the campaign list as the cancel URL.
   */
  public function getCancelUrl(): Url {
    return $this->entity->toUrl('collection');
  }

  /**
   * Creates the test messages of the chosen addresses.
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
    $addresses = array_keys(array_filter((array) $form_state->getValue('addresses')));

    try {
      $message_ids = $this->campaignSender
        ->sendTest($campaign, $this->currentUser(), $addresses);
    }
    catch (\InvalidArgumentException) {
      $this->messenger()
        ->addError($this->t('A chosen address is not allowed for tests.'));
      return;
    }
    catch (\LogicException) {
      $this->messenger()
        ->addError($this->t('%label can no longer be tested.', [
          '%label' => $campaign->label(),
        ]));
      return;
    }

    $message = $this->formatPlural(count($message_ids), 'The test message goes out with the next cron run.', 'The @count test messages go out with the next cron run.');
    $this->messenger()->addStatus($message);
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
