<?php

namespace Drupal\lettermint_campaign\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\SubformState;
use Drupal\lettermint_campaign\CampaignPromotionManager;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Plugin\CampaignPromotion\CampaignPromotionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides the form to add and edit a campaign.
 *
 * The topic, subject and preheader are base field widgets. The promotions
 * are built by hand: a checkbox per promotion plugin with the plugin's
 * settings form below it.
 */
class CampaignForm extends ContentEntityForm {

  /**
   * The promotion plugins of the form, keyed by plugin ID.
   *
   * @var \Drupal\lettermint_campaign\Plugin\CampaignPromotion\CampaignPromotionInterface[]
   */
  protected array $promotionPlugins = [];

  public function __construct(
    EntityRepositoryInterface $entity_repository,
    EntityTypeBundleInfoInterface $entity_type_bundle_info,
    protected CampaignPromotionManager $promotionManager,
    TimeInterface $time,
  ) {
    parent::__construct($entity_repository, $entity_type_bundle_info, $time);
  }

  /**
   * Creates the form.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity.repository'),
      $container->get('entity_type.bundle.info'),
      $container->get('plugin.manager.lettermint_campaign_promotion'),
      $container->get('datetime.time'),
    );
  }

  /**
   * Builds the fields of the campaign and the promotion subforms.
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
    $campaign = $this->entity;
    if (!$campaign instanceof CampaignInterface) {
      return $form;
    }

    $form['promotions'] = [
      '#type' => 'details',
      '#title' => $this->t('Promotions'),
      '#description' => $this->t('The content each recipient gets. The promotions appear in the order the modules define them.'),
      '#open' => TRUE,
      '#tree' => TRUE,
      '#weight' => 10,
    ];
    $definitions = $this->promotionManager->getDefinitions();
    if ($definitions === []) {
      $form['promotions']['#description'] = $this->t('No promotions are available. Modules add them, for example for projects or courses. Until then, the campaign is sent without promoted content.');
      return $form;
    }

    $stored_settings = [];
    foreach ($campaign->getPromotions() as $promotion) {
      $stored_settings[$promotion['plugin_id']] = $promotion['settings'];
    }
    foreach ($definitions as $plugin_id => $definition) {
      $plugin = $this->promotionManager
        ->createInstance($plugin_id, $stored_settings[$plugin_id] ?? []);
      if (!$plugin instanceof CampaignPromotionInterface) {
        continue;
      }
      $this->promotionPlugins[$plugin_id] = $plugin;
      $form['promotions'][$plugin_id]['enabled'] = [
        '#type' => 'checkbox',
        '#title' => $definition['label'] ?? $plugin_id,
        '#default_value' => isset($stored_settings[$plugin_id]),
      ];
      $enabled_selector = ':input[name="promotions[' . $plugin_id . '][enabled]"]';
      $form['promotions'][$plugin_id]['settings'] = [
        '#type' => 'container',
        '#states' => [
          'visible' => [$enabled_selector => ['checked' => TRUE]],
        ],
      ];
      $subform = &$form['promotions'][$plugin_id]['settings'];
      $subform_state = SubformState::createForSubform($subform, $form, $form_state);
      $subform = $plugin->buildConfigurationForm($subform, $subform_state);
      unset($subform);
    }

    return $form;
  }

  /**
   * Validates the campaign and the settings of the chosen promotions.
   *
   * Refuses a campaign that is no longer a draft or scheduled in storage:
   * cron may have started it since the form loaded it, and saving the form's
   * copy would write the old status back. Core's changed check misses a
   * start within the same second.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): CampaignInterface {

    $campaign = parent::validateForm($form, $form_state);
    if (!$campaign->isNew()) {
      $stored_campaign = $this->entityTypeManager
        ->getStorage('lettermint_campaign')
        ->loadUnchanged($campaign->id());
      if (!$stored_campaign instanceof CampaignInterface || !$stored_campaign->isEditable()) {
        $form_state->setErrorByName('', $this->t('%label can no longer be edited.', [
          '%label' => $campaign->label(),
        ]));
      }
    }

    foreach ($this->promotionPlugins as $plugin_id => $plugin) {
      if ($form_state->getValue(['promotions', $plugin_id, 'enabled'])) {
        $subform = &$form['promotions'][$plugin_id]['settings'];
        $subform_state = SubformState::createForSubform($subform, $form, $form_state);
        $plugin->validateConfigurationForm($subform, $subform_state);
        unset($subform);
      }
    }
    return $campaign;
  }

  /**
   * Builds the campaign and stores the chosen promotions with settings.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {

    parent::submitForm($form, $form_state);
    $campaign = $this->entity;
    if (!$campaign instanceof CampaignInterface) {
      return;
    }

    $promotions = [];
    foreach ($this->promotionPlugins as $plugin_id => $plugin) {
      if (!$form_state->getValue(['promotions', $plugin_id, 'enabled'])) {
        continue;
      }
      $subform = &$form['promotions'][$plugin_id]['settings'];
      $subform_state = SubformState::createForSubform($subform, $form, $form_state);
      $plugin->submitConfigurationForm($subform, $subform_state);
      unset($subform);
      $promotions[] = [
        'plugin_id' => $plugin_id,
        'settings' => $plugin->getConfiguration(),
      ];
    }
    $campaign->setPromotions($promotions);
  }

  /**
   * Saves the campaign and returns to the campaign list.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $status = parent::save($form, $form_state);
    $this->messenger()->addStatus($this->t('Saved the campaign %label.', [
      '%label' => $this->entity->label(),
    ]));
    $form_state->setRedirectUrl($this->entity->toUrl('collection'));
    return $status;
  }

}
