<?php

namespace Drupal\lettermint_campaign\Hook;

use Drupal\Component\Utility\Html;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\Display\EntityFormDisplayInterface;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Service\SubscriptionManager;
use Drupal\user\UserInterface;

/**
 * Hook implementations for the subscriptions on the user edit form.
 *
 * The subscriptions are a form component that the site places under Manage
 * form display of the user, not a field: a computed field would also show up
 * in the user's JSON:API resource and be a write path around the
 * subscription access. Changes go through the subscription manager after the
 * user is saved, as "profile" on the own account and as "staff" for holders
 * of the admin permission. Everyone else doesn't see the component.
 *
 * Next to each box is the topic's consent text. Holders of the admin
 * permission also see the consent history: every revision of the user's
 * subscriptions.
 */
class SubscriptionUserFormHooks {

  use StringTranslationTrait;

  /**
   * The name of the form component.
   */
  const string COMPONENT = 'lettermint_subscriptions';

  public function __construct(
    protected AccountInterface $currentUser,
    protected DateFormatterInterface $dateFormatter,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected SubscriptionManager $subscriptionManager,
  ) {}

  /**
   * Implements hook_entity_extra_field_info().
   *
   * Hidden by default, so a site places it where it fits.
   */
  #[Hook('entity_extra_field_info')]
  public function entityExtraFieldInfo(): array {
    $extra['user']['user']['form'][static::COMPONENT] = [
      'label' => $this->t('Subscriptions'),
      'description' => $this->t('The Lettermint topics the user receives.'),
      'weight' => 10,
      'visible' => FALSE,
    ];
    return $extra;
  }

  /**
   * Implements hook_form_BASE_FORM_ID_alter() for user_form.
   *
   * Adds one box per offered topic to the edit form of an existing user, when
   * the form display has the component; the display sets its weight and hides
   * it otherwise. The register form is left alone: a new user has no
   * subscriptions, and a subscribe there needs its own consent source.
   */
  #[Hook('form_user_form_alter')]
  public function formUserFormAlter(array &$form, FormStateInterface $form_state): void {

    $form_object = $form_state->getFormObject();
    if (!$form_object instanceof EntityFormInterface) {
      return;
    }
    $account = $form_object->getEntity();
    if (!$account instanceof UserInterface || $account->isNew()) {
      return;
    }
    $form_display = $form_state->get('form_display');
    if (!$form_display instanceof EntityFormDisplayInterface) {
      return;
    }
    $placed = $form_display->getComponent(static::COMPONENT) !== NULL;
    $source = $this->source($account);
    if (!$placed || $source === NULL) {
      return;
    }

    $offered_topics = $this->subscriptionManager
      ->offeredTopics($account, $source);
    if ($offered_topics === []) {
      return;
    }

    $form[static::COMPONENT] = [
      '#type' => 'details',
      '#title' => $this->t('Subscriptions'),
      '#open' => TRUE,
      '#tree' => TRUE,
      '#lettermint_source' => $source,
    ];
    foreach ($offered_topics as $topic_id => $offered) {
      $topic = $offered['topic'];
      // The description is admin-filtered; the consent text is plain text.
      $consent_text = Html::escape($topic->getConsentText());
      $description = [$topic->getDescription(), $consent_text];
      if ($offered['status'] === SubscriptionInterface::STATUS_PENDING) {
        $description[] = (string) $this->t('Awaiting confirmation by mail.');
      }
      $form[static::COMPONENT][$topic_id] = [
        '#type' => 'checkbox',
        '#title' => $topic->label(),
        '#description' => implode(' ', array_filter($description)),
        '#default_value' => $offered['status'] !== '',
      ];
    }
    // The boxes as shown, so that saving an old form changes only the boxes
    // the editor touched. A topic ID is a machine name, so it never has a
    // hyphen.
    $active_topics = array_filter($offered_topics, static fn (array $offered) => $offered['status'] !== '');
    $form[static::COMPONENT]['shown-topics'] = [
      '#type' => 'hidden',
      '#default_value' => implode(',', array_keys($active_topics)),
    ];
    $is_staff = $this->currentUser
      ->hasPermission('administer lettermint subscriptions');
    if ($is_staff) {
      $form[static::COMPONENT]['consent-history'] = $this->buildHistory($account);
    }
    $form['actions']['submit']['#submit'][] = [static::class, 'submitSubscriptions'];
  }

  /**
   * Saves the checked topics after the user is saved.
   *
   * The source comes from the built form, never from the request.
   */
  public static function submitSubscriptions(array &$form, FormStateInterface $form_state): void {

    $form_object = $form_state->getFormObject();
    $source = $form[static::COMPONENT]['#lettermint_source'] ?? NULL;
    if (!$form_object instanceof EntityFormInterface || !is_string($source)) {
      return;
    }
    $account = $form_object->getEntity();
    if (!$account instanceof UserInterface) {
      return;
    }

    $values = $form_state->getValue(static::COMPONENT) ?? [];
    $shown = $values['shown-topics'] ?? NULL;
    $shown_ids = is_string($shown) ? explode(',', $shown) : [];
    unset($values['shown-topics']);
    $checked_ids = array_map('strval', array_keys(array_filter($values)));
    $subscription_manager = \Drupal::service(SubscriptionManager::class);
    $choices = $subscription_manager
      ->saveChoices($account, $shown_ids, $checked_ids, $source);

    $messenger = \Drupal::messenger();
    foreach ($choices['kept'] as $topic) {
      $messenger->addWarning(t('The choice for %topic has changed since this page was opened, so it was left as it is.', [
        '%topic' => $topic->label(),
      ]));
    }
    foreach ($choices['pending'] as $topic) {
      $messenger->addStatus(t('%topic awaits confirmation through the link sent by mail.', [
        '%topic' => $topic->label(),
      ]));
    }
    foreach ($choices['refused'] as $topic) {
      $messenger->addWarning(t('The user cannot be subscribed to %topic.', [
        '%topic' => $topic->label(),
      ]));
    }
  }

  /**
   * Gets the source of changes to a user's subscriptions by the current user.
   *
   * @return string|null
   *   "profile" on the own account, "staff" with the admin permission, or
   *   NULL when the current user may not change them.
   */
  protected function source(UserInterface $account): ?string {
    if ((int) $account->id() === (int) $this->currentUser->id()) {
      return SubscriptionInterface::SOURCE_PROFILE;
    }
    $is_staff = $this->currentUser
      ->hasPermission('administer lettermint subscriptions');
    return $is_staff ? SubscriptionInterface::SOURCE_STAFF : NULL;
  }

  /**
   * Builds the consent history of the user's subscriptions.
   *
   * Lists every revision of every subscription of the user, also to topics
   * that are no longer offered, such as after a spam complaint.
   *
   * @return array<string, mixed>
   *   A closed details element with a table, oldest change first.
   */
  protected function buildHistory(UserInterface $account): array {

    $history = [
      '#type' => 'details',
      '#title' => $this->t('Consent history'),
      'table' => [
        '#theme' => 'table',
        '#header' => [
          $this->t('Time'),
          $this->t('Topic'),
          $this->t('Status'),
          $this->t('Source'),
          $this->t('Consent version'),
          $this->t('Confirmed'),
        ],
        '#rows' => [],
        '#empty' => $this->t('No subscriptions yet.'),
      ],
    ];
    $storage = $this->entityTypeManager->getStorage('lettermint_subscription');
    if (!$storage instanceof RevisionableStorageInterface) {
      return $history;
    }

    // Only holders of the admin permission get here.
    $revision_ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->allRevisions()
      ->condition('user', $account->id())
      ->sort('revision_id')
      ->execute();
    foreach ($storage->loadMultipleRevisions(array_keys($revision_ids)) as $revision) {
      if (!$revision instanceof SubscriptionInterface) {
        continue;
      }
      $changed_at = $revision->getRevisionCreationTime();
      $confirmed_at = $revision->getConfirmedAt();
      $history['table']['#rows'][] = [
        $this->dateFormatter->format($changed_at, 'short'),
        $revision->getTopic()?->label() ?? $revision->getTopicId(),
        $revision->getStatus(),
        $revision->getSource(),
        $revision->getConsentVersion(),
        $confirmed_at === NULL
          ? ''
          : $this->dateFormatter->format($confirmed_at, 'short'),
      ];
    }
    return $history;
  }

}
