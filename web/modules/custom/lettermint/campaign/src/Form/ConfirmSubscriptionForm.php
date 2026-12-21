<?php

namespace Drupal\lettermint_campaign\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Service\SubscriptionManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Asks to confirm a pending subscription with a button.
 *
 * Mail scanners open the links in a mail, so the link only shows this form;
 * only its submission confirms. The form keeps no state: it is never cached,
 * so it starts no session for anonymous users, and the result is shown in
 * the rebuilt form of the same request.
 */
class ConfirmSubscriptionForm extends FormBase {

  public function __construct(
    protected SubscriptionManager $subscriptionManager,
  ) {}

  /**
   * Creates the form.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('lettermint_campaign.subscription_manager'),
    );
  }

  /**
   * Gets the form ID.
   */
  public function getFormId(): string {
    return 'lettermint_campaign_confirm_subscription';
  }

  /**
   * Builds the question and the button, or the result after the submission.
   *
   * The question shows the topic's consent text, which the user agrees to
   * with the button.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param \Drupal\lettermint_campaign\Entity\SubscriptionInterface|null $subscription
   *   The pending subscription.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?SubscriptionInterface $subscription = NULL): array {

    $form_state->disableCache();
    $topic = $subscription?->getTopic();
    $result = $form_state->get('result');
    if ($result === NULL && !$topic instanceof TopicInterface) {
      $result = $this->t('This link is no longer valid.');
    }
    if ($result !== NULL) {
      $form['result'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $result,
      ];
      return $form;
    }

    $form['question'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Please confirm your subscription to %topic.', [
        '%topic' => $topic->label(),
      ]),
    ];
    // The consent text is plain text, so it is escaped.
    $consent_text = $topic->getConsentText();
    if ($consent_text !== '') {
      $form['consent_text'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        'text' => ['#plain_text' => $consent_text],
      ];
    }
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Confirm subscription'),
    ];
    return $form;
  }

  /**
   * Confirms the subscription and shows the result.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {

    $form_state->setRebuild();
    $form_state->set('result', $this->t('This link is no longer valid.'));
    $subscription = $form_state->getBuildInfo()['args'][0] ?? NULL;
    if (!$subscription instanceof SubscriptionInterface) {
      return;
    }

    if ($this->subscriptionManager->confirm($subscription)) {
      $form_state->set('result', $this->t('Your subscription to %topic is confirmed.', [
        '%topic' => $subscription->getTopic()?->label(),
      ]));
    }
  }

}
