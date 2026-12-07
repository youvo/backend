<?php

namespace Drupal\youvo_lettermint\Plugin\CampaignAudience;

use Drupal\Component\Plugin\ConfigurableInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\PluginFormInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint_campaign\Attribute\CampaignAudience;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Plugin\CampaignAudience\TopicSubscribers;

/**
 * Sends a campaign to the subscribers of its topic of one user type.
 *
 * The setting "user_type" is "all", "creative" (the role creative, managers
 * included), "organization" or "prospect" (the role of the same name). Only
 * "all" includes staff without one of these roles.
 */
#[CampaignAudience(
  id: 'topic_subscribers_by_type',
  label: new TranslatableMarkup('Topic subscribers by user type'),
)]
class TopicSubscribersByType extends TopicSubscribers implements ConfigurableInterface, PluginFormInterface {

  use StringTranslationTrait;

  /**
   * The roles of each user type but "all".
   */
  const array USER_TYPE_ROLES = [
    'creative' => ['creative'],
    'organization' => ['organization'],
    'prospect' => ['prospect'],
  ];

  /**
   * Yields the IDs of the topic's subscribers of the type, ordered by ID.
   *
   * The same query as the parent's with a role condition. A subquery on the
   * roles keeps one row per user.
   */
  public function recipients(CampaignInterface $campaign): iterable {

    $query = $this->database->select('lettermint_subscription', 's');
    $query->innerJoin('users_field_data', 'u', '[u].[uid] = [s].[user]');
    $query->addField('s', 'user', 'uid');
    $query->condition('s.topic', $campaign->getTopicId())
      ->condition('s.status', SubscriptionInterface::STATUS_SUBSCRIBED)
      ->condition('u.default_langcode', 1)
      ->condition('u.status', 1)
      ->isNotNull('u.mail')
      ->condition('u.mail', '', '<>')
      ->orderBy('s.user');

    $user_type = $this->getConfiguration()['user_type'];
    if (isset(static::USER_TYPE_ROLES[$user_type])) {
      $roles = static::USER_TYPE_ROLES[$user_type];
      $role_query = $this->database->select('user__roles', 'r');
      $role_query->addField('r', 'entity_id');
      $role_query->condition('r.roles_target_id', $roles, 'IN');
      $query->condition('u.uid', $role_query, 'IN');
    }

    foreach ($query->execute() as $row) {
      yield (int) $row->uid;
    }
  }

  /**
   * Sets the configuration over the defaults.
   *
   * @param array<string, mixed> $configuration
   *   The configuration.
   */
  public function setConfiguration(array $configuration): void {
    $this->configuration = $configuration + $this->defaultConfiguration();
  }

  /**
   * Stores the submitted user type.
   *
   * @param array<string, mixed> $form
   *   The subform.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the subform.
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $this->configuration['user_type'] = $form_state->getValue('user_type');
  }

  /**
   * Gets the configuration over the defaults.
   *
   * @return array<string, mixed>
   *   The configuration.
   */
  public function getConfiguration(): array {
    return $this->configuration + $this->defaultConfiguration();
  }

  /**
   * Declares the user type, all by default.
   *
   * @return array<string, mixed>
   *   The default configuration.
   */
  public function defaultConfiguration(): array {
    return ['user_type' => 'all'];
  }

  /**
   * Builds the radios of the user type.
   *
   * @param array<string, mixed> $form
   *   The subform.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the subform.
   *
   * @return array<string, mixed>
   *   The subform.
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $form['user_type'] = [
      '#type' => 'radios',
      '#title' => $this->t('User type'),
      '#options' => [
        'all' => $this->t('All subscribers'),
        'creative' => $this->t('Creatives'),
        'organization' => $this->t('Organizations'),
        'prospect' => $this->t('Prospects'),
      ],
      '#required' => TRUE,
      '#default_value' => $this->getConfiguration()['user_type'],
    ];
    return $form;
  }

  /**
   * Validates the settings; the radios allow only valid values.
   *
   * @param array<string, mixed> $form
   *   The subform.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the subform.
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state): void {}

}
