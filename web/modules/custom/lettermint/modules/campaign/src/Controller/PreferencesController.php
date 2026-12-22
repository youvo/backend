<?php

namespace Drupal\lettermint_campaign\Controller;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Form\PreferencesForm;
use Drupal\lettermint_campaign\Service\ConsentTokens;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shows the preference page of the signed link in campaign mails.
 *
 * A valid link shows the preferences form for its user, without a login. An
 * invalid or expired link, one for a missing or blocked user, or one signed
 * for an address the user no longer has, shows a plain message. The page is
 * public, shows no address, starts no session and never fails.
 */
class PreferencesController implements ContainerInjectionInterface {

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
   * Shows the preferences form of a token, or a message.
   *
   * @return array<string, mixed>
   *   The page.
   */
  public function preferences(string $token): array {

    try {
      $page = $this->buildPage($token);
    }
    catch (\Throwable $e) {
      $this->logger->error('Showing the preference page failed: @class.', [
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
   * Builds the preferences form of a token, or a message.
   *
   * @return array<string, mixed>
   *   The form or the message.
   */
  protected function buildPage(string $token): array {

    $invalid = $this->message($this->t('This link is no longer valid.'));
    $uid = $this->consentTokens->unverifiedId($token);
    if ($uid === NULL) {
      return $invalid;
    }
    $user = $this->entityTypeManager->getStorage('user')->load($uid);
    if (!$user instanceof UserInterface || !$user->isActive()) {
      return $invalid;
    }

    // The link counts only while the user has the address it was mailed to.
    $email = (string) $user->getEmail();
    if ($this->consentTokens->verifyPreferences($token, $email) !== $uid) {
      return $invalid;
    }

    $source = SubscriptionInterface::SOURCE_PREFERENCES;
    return $this->formBuilder->getForm(PreferencesForm::class, $user, $source);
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
