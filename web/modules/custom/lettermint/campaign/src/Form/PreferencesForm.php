<?php

namespace Drupal\lettermint_campaign\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\lettermint_campaign\Entity\Subscription;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\Topic;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Exception\SubscriptionRefusedException;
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
    foreach ($this->offeredTopics($account, $source) as $topic_id => $offered) {
      $topic = $offered['topic'];
      $description = $topic->getDescription();
      if ($offered['status'] === SubscriptionInterface::STATUS_PENDING) {
        $awaiting = $this->t('Awaiting your confirmation by mail.');
        $description = trim($description . ' ' . $awaiting);
      }
      $form['topics'][$topic_id] = [
        '#type' => 'checkbox',
        '#title' => $topic->label(),
        '#description' => $description,
        '#default_value' => $offered['status'] !== '',
      ];
    }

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
   * Only the differences go to the manager: a checked topic that is pending
   * gets no second confirmation mail.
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

    $checked = $form_state->getValue('topics') ?? [];
    $pending = [];
    $refused = [];
    foreach ($this->offeredTopics($account, $source) as $topic_id => $offered) {
      $topic = $offered['topic'];
      $is_checked = !empty($checked[$topic_id]);
      $is_active = $offered['status'] !== '';
      if ($is_checked && !$is_active) {
        try {
          $subscription = $this->subscriptionManager
            ->subscribe($account, $topic, $source);
        }
        catch (SubscriptionRefusedException) {
          $refused[] = $topic->label();
          continue;
        }
        if ($subscription->getStatus() === SubscriptionInterface::STATUS_PENDING) {
          $pending[] = $topic->label();
        }
      }
      if (!$is_checked && $is_active) {
        $this->subscriptionManager->unsubscribe($account, $topic, $source);
      }
    }

    $results = [$this->t('Your preferences are saved.')];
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

  /* Topics. */

  /**
   * Gets the topics the user may subscribe to or is on, with the status.
   *
   * A topic the user may not subscribe to, such as after a spam complaint
   * (see SubscriptionManager::canSubscribe()), is offered only while the
   * user is subscribed to it or pending, so that they can leave it.
   *
   * @return array<string, array{topic: \Drupal\lettermint_campaign\Entity\TopicInterface, status: string}>
   *   The topics by ID, sorted by weight and label, each with the status of
   *   the user's subscription: "subscribed", "pending", or an empty string.
   */
  protected function offeredTopics(AccountInterface $account, string $source): array {

    $topics = $this->entityTypeManager
      ->getStorage('lettermint_topic')
      ->loadMultiple();

    $uid = (int) $account->id();
    $offered = [];
    foreach ($topics as $topic_id => $topic) {
      if (!$topic instanceof TopicInterface) {
        continue;
      }
      $subscription = Subscription::loadByUserAndTopic($uid, (string) $topic_id);
      $status = $subscription?->getStatus() ?? '';
      if ($status === SubscriptionInterface::STATUS_UNSUBSCRIBED) {
        $status = '';
      }
      $can_subscribe = $this->subscriptionManager
        ->canSubscribe($account, $topic, $source);
      if ($status === '' && !$can_subscribe) {
        continue;
      }
      $offered[$topic_id] = [
        'topic' => $topic,
        'status' => $status,
      ];
    }
    uasort($offered, static fn (array $a, array $b) => Topic::sort($a['topic'], $b['topic']));
    return $offered;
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
