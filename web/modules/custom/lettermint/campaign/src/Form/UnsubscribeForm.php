<?php

namespace Drupal\lettermint_campaign\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Service\ConsentTokens;
use Drupal\lettermint_campaign\Service\SubscriptionManager;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Asks to unsubscribe from a topic with a button, for the unsubscribe link.
 *
 * Mail scanners open the links in a mail, so the link only shows this form;
 * only its submission unsubscribes. The form keeps no state: it is never
 * cached, so it starts no session for anonymous users, and the result is
 * shown in the rebuilt form of the same request. Both link to the user's
 * preference page.
 */
class UnsubscribeForm extends FormBase {

  public function __construct(
    protected ConsentTokens $consentTokens,
    protected SubscriptionManager $subscriptionManager,
  ) {}

  /**
   * Creates the form.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('lettermint_campaign.consent_tokens'),
      $container->get('lettermint_campaign.subscription_manager'),
    );
  }

  /**
   * Gets the form ID.
   */
  public function getFormId(): string {
    return 'lettermint_campaign_unsubscribe';
  }

  /**
   * Builds the question and the button, or the result after the submission.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param \Drupal\user\UserInterface|null $account
   *   The user of the link.
   * @param \Drupal\lettermint_campaign\Entity\TopicInterface|null $topic
   *   The topic of the link.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?UserInterface $account = NULL, ?TopicInterface $topic = NULL): array {

    $form_state->disableCache();
    if (!$account instanceof UserInterface || !$topic instanceof TopicInterface) {
      return $form;
    }
    $args = ['%topic' => $topic->label()];

    if ($form_state->get('unsubscribed')) {
      $form['result'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('You are unsubscribed from %topic.', $args),
      ];
    }
    else {
      $form['question'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Do you want to unsubscribe from %topic?', $args),
      ];
      $form['actions'] = ['#type' => 'actions'];
      $form['actions']['submit'] = [
        '#type' => 'submit',
        '#value' => $this->t('Unsubscribe'),
      ];
    }

    $token = $this->consentTokens->preferences($account);
    $form['preferences'] = [
      '#type' => 'link',
      '#title' => $this->t('Manage all email preferences'),
      '#url' => Url::fromRoute('lettermint_campaign.preferences', ['token' => $token]),
      '#prefix' => '<p>',
      '#suffix' => '</p>',
    ];
    return $form;
  }

  /**
   * Unsubscribes the user from the topic and shows the result.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {

    [$account, $topic] = $form_state->getBuildInfo()['args'];
    $source = SubscriptionInterface::SOURCE_UNSUBSCRIBE;
    $this->subscriptionManager->unsubscribe($account, $topic, $source);

    $form_state->set('unsubscribed', TRUE);
    $form_state->setRebuild();
  }

}
