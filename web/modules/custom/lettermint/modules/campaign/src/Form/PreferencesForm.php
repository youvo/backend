<?php

namespace Drupal\lettermint_campaign\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Service\SubscriptionManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lets a user choose the topics they receive.
 *
 * Shared by the subscriptions block, for the logged-in user, and the
 * preference page of the signed link, which works without a login. The
 * account and the source of the changes are build arguments. The form keeps
 * no state: it is never cached, so it starts no session for anonymous users,
 * and the result is shown in the rebuilt form of the same request instead of
 * through the messenger.
 */
class PreferencesForm extends FormBase {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected SubscriptionManager $subscriptionManager,
  ) {}

  /**
   * Creates the form.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('lettermint_campaign.subscription_manager'),
    );
  }

  /**
   * Gets the form ID.
   */
  public function getFormId(): string {
    return 'lettermint_campaign_preferences';
  }

  /**
   * Builds one box per offered topic, and the buttons.
   *
   * Each box describes the topic and shows its consent text.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   The user whose subscriptions the form changes.
   * @param string $source
   *   The source of the changes, one of the SOURCE_* constants.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?AccountInterface $account = NULL, string $source = SubscriptionInterface::SOURCE_PROFILE): array {

    $form_state->disableCache();
    if (!$account instanceof AccountInterface) {
      return $form;
    }
    $subscription_type = $this->entityTypeManager
      ->getDefinition('lettermint_subscription');
    $topic_type = $this->entityTypeManager->getDefinition('lettermint_topic');
    $suppression_type = $this->entityTypeManager
      ->getDefinition('lettermint_suppression');
    // The offered topics also follow the suppressions of the user's current
    // address; see SubscriptionManager::canSubscribe().
    $form['#cache']['tags'] = array_merge(
      $subscription_type->getListCacheTags(),
      $topic_type->getListCacheTags(),
      $suppression_type->getListCacheTags(),
      ['user:' . $account->id()],
    );

    foreach ($form_state->get('results') ?? [] as $delta => $result) {
      $form['results'][$delta] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $result,
      ];
    }

    $form['topics'] = [
      '#type' => 'container',
      '#tree' => TRUE,
    ];
    $offered_topics = $this->subscriptionManager
      ->offeredTopics($account, $source);
    foreach ($offered_topics as $topic_id => $offered) {
      $topic = $offered['topic'];
      // The description is admin-filtered; the consent text is plain text.
      $consent_text = Html::escape($topic->getConsentText());
      $description = [$topic->getDescription(), $consent_text];
      if ($offered['status'] === SubscriptionInterface::STATUS_PENDING) {
        $description[] = (string) $this->t('Awaiting your confirmation by mail.');
      }
      $form['topics'][$topic_id] = [
        '#type' => 'checkbox',
        '#title' => $topic->label(),
        '#description' => implode(' ', array_filter($description)),
        '#default_value' => $offered['status'] !== '',
      ];
    }

    // The boxes as shown, so that saving an old page changes only the boxes
    // the user touched.
    $active_topics = array_filter($offered_topics, static fn (array $offered) => $offered['status'] !== '');
    $form['shown'] = [
      '#type' => 'hidden',
      '#default_value' => implode(',', array_keys($active_topics)),
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save'),
    ];
    $form['actions']['unsubscribe_all'] = [
      '#type' => 'submit',
      '#value' => $this->t('Unsubscribe from all'),
      '#submit' => ['::unsubscribeAll'],
    ];
    return $form;
  }

  /**
   * Subscribes to the newly checked topics and unsubscribes from the others.
   *
   * See SubscriptionManager::saveChoices().
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {

    [$account, $source] = $form_state->getBuildInfo()['args'] + [NULL, NULL];
    if (!$account instanceof AccountInterface || !is_string($source)) {
      return;
    }

    $shown = $form_state->getValue('shown');
    $shown_ids = is_string($shown) ? explode(',', $shown) : [];
    $checked = array_keys(array_filter($form_state->getValue('topics') ?? []));
    $checked_ids = array_map('strval', $checked);
    $choices = $this->subscriptionManager
      ->saveChoices($account, $shown_ids, $checked_ids, $source);
    $kept = [];
    foreach ($choices['kept'] as $topic) {
      $kept[] = $topic->label();
    }
    $pending = [];
    foreach ($choices['pending'] as $topic) {
      $pending[] = $topic->label();
    }
    $refused = [];
    foreach ($choices['refused'] as $topic) {
      $refused[] = $topic->label();
    }

    $results = [$this->t('Your preferences are saved.')];
    if ($kept !== []) {
      $results[] = $this->t('The choice for %topic has changed since this page was opened, so it was left as it is.', [
        '%topic' => implode(', ', $kept),
      ]);
    }
    if ($pending !== []) {
      $results[] = $this->t('Please confirm %topic through the link we sent you.', [
        '%topic' => implode(', ', $pending),
      ]);
    }
    if ($refused !== []) {
      $results[] = $this->t('You cannot subscribe to %topic.', [
        '%topic' => implode(', ', $refused),
      ]);
    }
    $this->showResults($form_state, $results);
  }

  /**
   * Unsubscribes from every topic.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function unsubscribeAll(array &$form, FormStateInterface $form_state): void {

    [$account, $source] = $form_state->getBuildInfo()['args'] + [NULL, NULL];
    if (!$account instanceof AccountInterface || !is_string($source)) {
      return;
    }

    $this->subscriptionManager->unsubscribeAll($account, $source);
    $this->showResults($form_state, [
      $this->t('You are unsubscribed from all topics.'),
    ]);
  }

  /* Results. */

  /**
   * Shows results in the rebuilt form, with the boxes as stored.
   *
   * The posted values are dropped, so the rebuilt boxes show the stored
   * subscriptions, including pending ones and refusals.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array<int, \Stringable|string> $results
   *   The messages.
   */
  protected function showResults(FormStateInterface $form_state, array $results): void {
    $form_state->set('results', $results);
    $form_state->setUserInput([]);
    $form_state->setRebuild();
  }

}
