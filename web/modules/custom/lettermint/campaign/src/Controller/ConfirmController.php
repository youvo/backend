<?php

namespace Drupal\lettermint_campaign\Controller;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Form\ConfirmSubscriptionForm;
use Drupal\lettermint_campaign\Service\ConsentTokens;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shows the confirm page of the signed link in the confirmation mail.
 *
 * A valid link for a pending subscription shows a button that confirms it;
 * opening the link alone changes nothing, because mail scanners open links.
 * A link from an earlier pending round, for another address than the user's
 * current one, for a blocked user, an invalid, expired or used link shows a
 * plain message. The page is public, starts no session and never fails.
 */
class ConfirmController implements ContainerInjectionInterface {

  use StringTranslationTrait;

  public function __construct(
    protected ConsentTokens $consentTokens,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FormBuilderInterface $formBuilder,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Creates the controller.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('lettermint_campaign.consent_tokens'),
      $container->get('entity_type.manager'),
      $container->get('form_builder'),
      $container->get('logger.channel.lettermint'),
    );
  }

  /**
   * Shows the confirm form of a token, or a message.
   *
   * @return array<string, mixed>
   *   The page.
   */
  public function confirm(string $token): array {

    try {
      $page = $this->buildPage($token);
    }
    catch (\Throwable $e) {
      $this->logger->error('Confirming a subscription failed: @class.', [
        '@class' => $e::class,
      ]);
      $page = $this->message($this->t('This link is no longer valid.'));
    }

    $page['#attached']['http_header'][] = ['X-Robots-Tag', 'noindex'];
    $page['#attached']['http_header'][] = ['Referrer-Policy', 'no-referrer'];
    $page['#cache']['max-age'] = 0;
    return $page;
  }

  /**
   * Builds the confirm form of a token, or a message.
   *
   * @return array<string, mixed>
   *   The form or the message.
   */
  protected function buildPage(string $token): array {

    $invalid = $this->message($this->t('This link is no longer valid.'));
    $subscription_id = $this->consentTokens->unverifiedId($token);
    if ($subscription_id === NULL) {
      return $invalid;
    }
    $subscription = $this->entityTypeManager
      ->getStorage('lettermint_subscription')
      ->load($subscription_id);
    if (!$subscription instanceof SubscriptionInterface) {
      return $invalid;
    }
    $topic = $subscription->getTopic();
    $account = $subscription->get('user')->entity;
    if (!$topic instanceof TopicInterface || !$account instanceof UserInterface) {
      return $invalid;
    }
    if (!$account->isActive()) {
      return $invalid;
    }

    // The link counts only for the address it was mailed to.
    $email = (string) $account->getEmail();
    $verified_id = $this->consentTokens->verifyConfirmation($token, $email);
    if ($verified_id !== $subscription_id) {
      return $invalid;
    }

    if ($subscription->isSubscribed()) {
      return $this->message($this->t('Your subscription to %topic is already confirmed.', [
        '%topic' => $topic->label(),
      ]));
    }
    if ($subscription->getStatus() !== SubscriptionInterface::STATUS_PENDING) {
      return $invalid;
    }

    // A link from an earlier pending round no longer counts.
    $issued_at = $this->consentTokens->confirmationIssuedAt($token, $email);
    if ($issued_at === NULL || $issued_at < (int) $subscription->getSubscribedAt()) {
      return $invalid;
    }
    return $this->formBuilder
      ->getForm(ConfirmSubscriptionForm::class, $subscription);
  }

  /**
   * Builds a plain message.
   *
   * @return array<string, mixed>
   *   The message.
   */
  protected function message(\Stringable|string $message): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $message,
    ];
  }

}
