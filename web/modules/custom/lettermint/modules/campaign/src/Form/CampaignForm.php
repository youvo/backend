<?php

namespace Drupal\lettermint_campaign\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Plugin\ConfigurableInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\SubformState;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Plugin\PluginFormInterface;
use Drupal\lettermint\Service\MailRenderContext;
use Drupal\lettermint_campaign\CampaignAudienceManager;
use Drupal\lettermint_campaign\CampaignPromotionManager;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Plugin\CampaignAudience\CampaignAudienceInterface;
use Drupal\lettermint_campaign\Plugin\CampaignPromotion\CampaignPromotionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides the form to add and edit a campaign.
 *
 * The label, topic, subject, preheader, body and language are base field
 * widgets. The language select shows only on a site with more than one
 * language, and there only while the content language settings of campaigns
 * show it, as this module's optional config does; otherwise a campaign gets
 * the default language of those settings, the site's default. The audience
 * and the promotions are built by hand: a select of the audience plugins and
 * a checkbox per promotion plugin, each with the plugin's settings form below
 * it, shown by #states.
 *
 * The site URL of the mail's links is the one of the editor's request, or a
 * choice when hook_lettermint_campaign_base_urls_alter() offers several. A
 * stored one stays a choice, also when the hook no longer offers it.
 */
class CampaignForm extends ContentEntityForm {

  /**
   * The audience plugins of the form, keyed by plugin ID.
   *
   * @var \Drupal\lettermint_campaign\Plugin\CampaignAudience\CampaignAudienceInterface[]
   */
  protected array $audiencePlugins = [];

  /**
   * The promotion plugins of the form, keyed by plugin ID.
   *
   * @var \Drupal\lettermint_campaign\Plugin\CampaignPromotion\CampaignPromotionInterface[]
   */
  protected array $promotionPlugins = [];

  public function __construct(
    protected CampaignAudienceManager $audienceManager,
    EntityRepositoryInterface $entity_repository,
    EntityTypeBundleInfoInterface $entity_type_bundle_info,
    protected LanguageManagerInterface $languageManager,
    protected CampaignPromotionManager $promotionManager,
    protected MailRenderContext $renderContext,
    TimeInterface $time,
  ) {
    parent::__construct($entity_repository, $entity_type_bundle_info, $time);
  }

  /**
   * Creates the form.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('plugin.manager.lettermint_campaign_audience'),
      $container->get('entity.repository'),
      $container->get('entity_type.bundle.info'),
      $container->get('language_manager'),
      $container->get('plugin.manager.lettermint_campaign_promotion'),
      $container->get('lettermint.mail_render_context'),
      $container->get('datetime.time'),
    );
  }

  /**
   * Builds the fields of the campaign, the audience and the promotions.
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

    // The language module's form alter keeps a FALSE.
    $form['langcode']['#access'] = $this->languageManager->isMultilingual();
    $this->buildBaseUrl($form, $campaign);
    $this->buildAudience($form, $form_state, $campaign);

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
   * Validates the campaign and the settings of its audience and promotions.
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

    $audience_id = $form_state->getValue(['audience', 'plugin_id']);
    $audience = $this->audiencePlugins[$audience_id] ?? NULL;
    if ($audience instanceof PluginFormInterface) {
      $subform = &$form['audience']['settings'][$audience_id];
      $subform_state = SubformState::createForSubform($subform, $form, $form_state);
      $audience->validateConfigurationForm($subform, $subform_state);
      unset($subform);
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
   * Builds the campaign and stores its audience and promotions with settings.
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

    $audience_id = $form_state->getValue(['audience', 'plugin_id']);
    $audience = $this->audiencePlugins[$audience_id];
    if ($audience instanceof PluginFormInterface) {
      $subform = &$form['audience']['settings'][$audience_id];
      $subform_state = SubformState::createForSubform($subform, $form, $form_state);
      $audience->submitConfigurationForm($subform, $subform_state);
      unset($subform);
    }
    $audience_settings = [];
    if ($audience instanceof ConfigurableInterface) {
      $audience_settings = $audience->getConfiguration();
    }
    $campaign->setAudience($audience_id, $audience_settings);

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
    $campaign->setBaseUrl($form_state->getValue('base_url') ?: NULL);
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

  /* Site URL. */

  /**
   * Builds the choice of the site URL, or its value when there is one only.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\lettermint_campaign\Entity\CampaignInterface $campaign
   *   The campaign.
   */
  protected function buildBaseUrl(array &$form, CampaignInterface $campaign): void {

    $base_urls = [];
    $current = $this->renderContext->currentBaseUrl();
    if ($current !== NULL) {
      $base_urls[$current] = $current;
    }
    $this->moduleHandler->alter('lettermint_campaign_base_urls', $base_urls);
    $stored = $campaign->getBaseUrl();
    if ($stored !== NULL) {
      $base_urls += [$stored => $stored];
    }
    $options = [];
    foreach ($base_urls as $base_url => $label) {
      if (MailRenderContext::isValidBaseUrl((string) $base_url)) {
        $options[$base_url] = $label;
      }
    }

    $default = $stored ?? $current ?? array_key_first($options);
    if (count($options) > 1) {
      $form['base_url'] = [
        '#type' => 'select',
        '#title' => $this->t('Site URL'),
        '#description' => $this->t('The site the links of the mail point to.'),
        '#options' => $options,
        '#default_value' => $default,
        '#required' => TRUE,
        '#weight' => 6,
      ];
      return;
    }
    $form['base_url'] = [
      '#type' => 'value',
      '#value' => $default,
    ];
    if ($default !== NULL) {
      $form['base_url_shown'] = [
        '#type' => 'item',
        '#title' => $this->t('Site URL'),
        '#markup' => Html::escape((string) $default),
        '#description' => $this->t('The site the links of the mail point to.'),
        '#weight' => 6,
      ];
    }
  }

  /* Audience. */

  /**
   * Builds the select of the audience plugins and their settings subforms.
   *
   * Each configurable plugin's subform is shown while it is selected.
   *
   * @param array<mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param \Drupal\lettermint_campaign\Entity\CampaignInterface $campaign
   *   The campaign.
   */
  protected function buildAudience(array &$form, FormStateInterface $form_state, CampaignInterface $campaign): void {

    $current_id = $campaign->getAudienceId() ?: CampaignInterface::DEFAULT_AUDIENCE;
    $form['audience'] = [
      '#type' => 'details',
      '#title' => $this->t('Audience'),
      '#description' => $this->t('Who among the subscribers of the topic receives the campaign.'),
      '#open' => TRUE,
      '#tree' => TRUE,
      '#weight' => 9,
      'plugin_id' => [
        '#type' => 'select',
        '#title' => $this->t('Audience'),
        '#title_display' => 'invisible',
        '#options' => [],
        '#default_value' => $current_id,
        '#required' => TRUE,
      ],
    ];

    $definitions = $this->audienceManager->getDefinitions();
    foreach ($definitions as $plugin_id => $definition) {
      $settings = $plugin_id === $current_id ? $campaign->getAudienceSettings() : [];
      $plugin = $this->audienceManager->createInstance($plugin_id, $settings);
      if (!$plugin instanceof CampaignAudienceInterface) {
        continue;
      }
      $this->audiencePlugins[$plugin_id] = $plugin;
      $form['audience']['plugin_id']['#options'][$plugin_id] = $definition['label'] ?? $plugin_id;
      if (!$plugin instanceof PluginFormInterface) {
        continue;
      }
      $form['audience']['settings'][$plugin_id] = [
        '#type' => 'container',
        '#states' => [
          'visible' => [
            ':input[name="audience[plugin_id]"]' => ['value' => $plugin_id],
          ],
        ],
      ];
      $subform = &$form['audience']['settings'][$plugin_id];
      $subform_state = SubformState::createForSubform($subform, $form, $form_state);
      $subform = $plugin->buildConfigurationForm($subform, $subform_state);
      unset($subform);
    }
  }

}
