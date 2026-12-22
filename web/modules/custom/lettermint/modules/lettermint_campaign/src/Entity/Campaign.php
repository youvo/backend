<?php

namespace Drupal\lettermint_campaign\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\ContentEntityDeleteForm;
use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint_campaign\CampaignAccessControlHandler;
use Drupal\lettermint_campaign\CampaignListBuilder;
use Drupal\lettermint_campaign\Form\CampaignCancelForm;
use Drupal\lettermint_campaign\Form\CampaignForm;
use Drupal\lettermint_campaign\Form\CampaignScheduleForm;
use Drupal\lettermint_campaign\Form\CampaignTestSendForm;
use Drupal\lettermint_campaign\Form\CampaignUnscheduleForm;
use Drupal\user\EntityOwnerTrait;
use Drupal\views\EntityViewsData;

/**
 * Defines the campaign entity.
 *
 * One curated send to the subscribers of a topic, through the topic's
 * broadcast route. A campaign is written in one language, its langcode; every
 * message of it renders in that language.
 */
#[ContentEntityType(
  id: 'lettermint_campaign',
  label: new TranslatableMarkup('Lettermint campaign'),
  label_collection: new TranslatableMarkup('Campaigns'),
  label_singular: new TranslatableMarkup('campaign'),
  label_plural: new TranslatableMarkup('campaigns'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'label' => 'label',
    'langcode' => 'langcode',
    'owner' => 'uid',
  ],
  handlers: [
    'views_data' => EntityViewsData::class,
    'list_builder' => CampaignListBuilder::class,
    'form' => [
      'add' => CampaignForm::class,
      'edit' => CampaignForm::class,
      'delete' => ContentEntityDeleteForm::class,
      'schedule' => CampaignScheduleForm::class,
      'unschedule' => CampaignUnscheduleForm::class,
      'cancel' => CampaignCancelForm::class,
      'test_send' => CampaignTestSendForm::class,
    ],
    'access' => CampaignAccessControlHandler::class,
    'route_provider' => [
      'html' => AdminHtmlRouteProvider::class,
    ],
  ],
  links: [
    'collection' => '/admin/content/lettermint/campaigns',
    'add-form' => '/admin/content/lettermint/campaigns/add',
    'edit-form' => '/admin/content/lettermint/campaigns/{lettermint_campaign}/edit',
    'delete-form' => '/admin/content/lettermint/campaigns/{lettermint_campaign}/delete',
    'schedule-form' => '/admin/content/lettermint/campaigns/{lettermint_campaign}/schedule',
    'unschedule-form' => '/admin/content/lettermint/campaigns/{lettermint_campaign}/unschedule',
    'cancel-form' => '/admin/content/lettermint/campaigns/{lettermint_campaign}/cancel',
    'test-send-form' => '/admin/content/lettermint/campaigns/{lettermint_campaign}/test',
  ],
  base_table: 'lettermint_campaign',
  translatable: FALSE,
)]
class Campaign extends ContentEntityBase implements CampaignInterface {

  use EntityChangedTrait;
  use EntityOwnerTrait;

  /**
   * Checks whether a transition is allowed from a status.
   */
  public static function isTransitionAllowed(string $transition, string $status): bool {
    return in_array($status, static::TRANSITIONS[$transition] ?? [], TRUE);
  }

  /**
   * Schedules the campaign for a time.
   */
  public function schedule(int $scheduled_at): static {
    $this->checkTransition('schedule');
    $this->set('status', static::STATUS_SCHEDULED);
    $this->set('scheduled_at', $scheduled_at);
    return $this;
  }

  /**
   * Takes the campaign back to a draft and removes the scheduled time.
   */
  public function unschedule(): static {
    $this->checkTransition('unschedule');
    $this->set('status', static::STATUS_DRAFT);
    $this->set('scheduled_at', NULL);
    return $this;
  }

  /**
   * Marks the campaign as sending.
   */
  public function startSending(int $time): static {
    $this->checkTransition('startSending');
    $this->set('status', static::STATUS_SENDING);
    $this->set('sending_started_at', $time);
    return $this;
  }

  /**
   * Marks the campaign as sent.
   */
  public function markSent(int $time): static {
    $this->checkTransition('markSent');
    $this->set('status', static::STATUS_SENT);
    $this->set('sent_at', $time);
    return $this;
  }

  /**
   * Closes the campaign with the snapshot of its stats.
   */
  public function close(int $time, array $stats): static {
    $this->checkTransition('close');
    $this->set('status', static::STATUS_CLOSED);
    $this->set('closed_at', $time);
    // One item: a list as the value would otherwise become several items.
    $this->set('stats', [$stats]);
    return $this;
  }

  /**
   * Cancels the campaign.
   */
  public function cancel(): static {
    $this->checkTransition('cancel');
    $this->set('status', static::STATUS_CANCELED);
    return $this;
  }

  /**
   * Sets the promotion plugins.
   */
  public function setPromotions(array $promotions): static {
    $this->set('promotions', $promotions);
    return $this;
  }

  /**
   * Sets the audience plugin.
   */
  public function setAudience(string $plugin_id, array $settings): static {
    $this->set('audience', [
      'plugin_id' => $plugin_id,
      'settings' => $settings,
    ]);
    return $this;
  }

  /**
   * Sets the base URL of the mail's links, or NULL for the current request's.
   */
  public function setBaseUrl(?string $base_url): static {
    $this->set('base_url', $base_url);
    return $this;
  }

  /**
   * Checks whether a transition is allowed from the current status.
   */
  public function canTransition(string $transition): bool {
    return static::isTransitionAllowed($transition, $this->getStatus());
  }

  /**
   * Checks whether the campaign can still be edited.
   */
  public function isEditable(): bool {
    $status = $this->getStatus();
    return $status === static::STATUS_DRAFT || $status === static::STATUS_SCHEDULED;
  }

  /**
   * Gets the subject.
   */
  public function getSubject(): string {
    return (string) $this->get('subject')->value;
  }

  /**
   * Gets the preheader.
   */
  public function getPreheader(): string {
    return (string) $this->get('preheader')->value;
  }

  /**
   * Gets the body text.
   */
  public function getBody(): string {
    return (string) $this->get('body')->value;
  }

  /**
   * Gets the text format of the body.
   */
  public function getBodyFormat(): ?string {
    return $this->get('body')->format;
  }

  /**
   * Gets the base URL of the mail's links.
   */
  public function getBaseUrl(): ?string {
    return $this->get('base_url')->value ?: NULL;
  }

  /**
   * Gets the ID of the topic.
   */
  public function getTopicId(): string {
    return (string) $this->get('topic')->target_id;
  }

  /**
   * Gets the topic.
   */
  public function getTopic(): ?TopicInterface {
    $topic_id = $this->getTopicId();
    return $topic_id === '' ? NULL : Topic::load($topic_id);
  }

  /**
   * Gets the ID of the audience plugin.
   */
  public function getAudienceId(): string {
    $item = $this->get('audience')->first();
    return (string) $item?->get('plugin_id')->getValue();
  }

  /**
   * Gets the settings of the audience plugin.
   */
  public function getAudienceSettings(): array {
    $item = $this->get('audience')->first();
    return $item?->get('settings')->getValue() ?? [];
  }

  /**
   * Gets the promotion plugins in the order of the campaign.
   */
  public function getPromotions(): array {
    $promotions = [];
    foreach ($this->get('promotions') as $item) {
      $promotions[] = [
        'plugin_id' => (string) $item->get('plugin_id')->getValue(),
        'settings' => $item->get('settings')->getValue() ?? [],
      ];
    }
    return $promotions;
  }

  /**
   * Gets the status.
   */
  public function getStatus(): string {
    return (string) $this->get('status')->value;
  }

  /**
   * Gets the scheduled time.
   */
  public function getScheduledAt(): ?int {
    $value = $this->get('scheduled_at')->value;
    return $value === NULL ? NULL : (int) $value;
  }

  /**
   * Gets the time sending started.
   */
  public function getSendingStartedAt(): ?int {
    $value = $this->get('sending_started_at')->value;
    return $value === NULL ? NULL : (int) $value;
  }

  /**
   * Gets the time the campaign was sent.
   */
  public function getSentAt(): ?int {
    $value = $this->get('sent_at')->value;
    return $value === NULL ? NULL : (int) $value;
  }

  /**
   * Gets the time the campaign was closed.
   */
  public function getClosedAt(): ?int {
    $value = $this->get('closed_at')->value;
    return $value === NULL ? NULL : (int) $value;
  }

  /**
   * Gets the stats snapshot of a closed campaign.
   */
  public function getStats(): array {
    $item = $this->get('stats')->first();
    return $item === NULL ? [] : $item->getValue();
  }

  /**
   * Defines the base fields.
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {

    $fields = parent::baseFieldDefinitions($entity_type);
    $fields += static::ownerBaseFieldDefinitions($entity_type);

    $fields['label'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Label'))
      ->setDescription(new TranslatableMarkup('The internal title, which recipients never see.'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 255)
      ->setDisplayOptions('form', ['type' => 'string_textfield', 'weight' => 0]);

    $fields['topic'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Topic'))
      ->setDescription(new TranslatableMarkup('The subscribers of the topic receive the campaign through its route and from its sender.'))
      ->setSetting('target_type', 'lettermint_topic')
      ->setRequired(TRUE)
      ->setDisplayOptions('form', ['type' => 'options_select', 'weight' => 1]);

    $fields['subject'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Subject'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 255)
      ->setDisplayOptions('form', ['type' => 'string_textfield', 'weight' => 2]);

    $fields['preheader'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Preheader'))
      ->setDescription(new TranslatableMarkup('The preview text that mail clients show after the subject.'))
      ->setSetting('max_length', 255)
      ->setDisplayOptions('form', ['type' => 'string_textfield', 'weight' => 3]);

    $fields['body'] = BaseFieldDefinition::create('text_long')
      ->setLabel(new TranslatableMarkup('Body'))
      ->setDescription(new TranslatableMarkup('The text above the promoted content. Use absolute URLs for links.'))
      ->setDisplayOptions('form', ['type' => 'text_textarea', 'weight' => 4]);

    // The whole mail renders in this language. Only configured languages: a
    // locked one such as "Not specified" has no templates or URLs of its own.
    $fields['langcode'] = BaseFieldDefinition::create('language')
      ->setLabel(new TranslatableMarkup('Language'))
      ->setDescription(new TranslatableMarkup('The language of the mail: its texts, links and footer.'))
      ->setDisplayOptions('form', [
        'type' => 'language_select',
        'weight' => 5,
        'settings' => ['include_locked' => FALSE],
      ]);

    // Cron has no request of the site: the links of the mail use the base URL
    // the editor chose, by default the one of the editor's request. The form
    // builds the element.
    $fields['base_url'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Site URL'))
      ->setDescription(new TranslatableMarkup('The site the links of the mail point to.'))
      ->setSetting('max_length', 2048);

    $fields['audience'] = BaseFieldDefinition::create('lettermint_campaign_plugin')
      ->setLabel(new TranslatableMarkup('Audience'))
      ->setRequired(TRUE)
      ->setDefaultValue([
        'plugin_id' => static::DEFAULT_AUDIENCE,
        'settings' => [],
      ]);

    $fields['promotions'] = BaseFieldDefinition::create('lettermint_campaign_plugin')
      ->setLabel(new TranslatableMarkup('Promotions'))
      ->setCardinality(BaseFieldDefinition::CARDINALITY_UNLIMITED);

    $fields['status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Status'))
      ->setSetting('allowed_values', [
        static::STATUS_DRAFT => 'Draft',
        static::STATUS_SCHEDULED => 'Scheduled',
        static::STATUS_SENDING => 'Sending',
        static::STATUS_SENT => 'Sent',
        static::STATUS_CLOSED => 'Closed',
        static::STATUS_CANCELED => 'Canceled',
      ])
      ->setRequired(TRUE)
      ->setDefaultValue(static::STATUS_DRAFT);

    $timestamps = [
      'scheduled_at' => new TranslatableMarkup('Scheduled'),
      'sending_started_at' => new TranslatableMarkup('Sending started'),
      'sent_at' => new TranslatableMarkup('Sent'),
      'closed_at' => new TranslatableMarkup('Closed'),
    ];
    foreach ($timestamps as $name => $label) {
      $fields[$name] = BaseFieldDefinition::create('timestamp')
        ->setLabel($label);
    }

    $fields['stats'] = BaseFieldDefinition::create('map')
      ->setLabel(new TranslatableMarkup('Stats'))
      ->setDescription(new TranslatableMarkup('The snapshot of the stats, written when the campaign is closed.'));

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Created'));

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(new TranslatableMarkup('Changed'));

    return $fields;
  }

  /**
   * Throws when a transition is not allowed from the current status.
   *
   * @throws \LogicException
   */
  protected function checkTransition(string $transition): void {
    if (!$this->canTransition($transition)) {
      throw new \LogicException(sprintf('The campaign %s cannot %s from the status "%s".', $this->id() ?? '(new)', $transition, $this->getStatus()));
    }
  }

}
