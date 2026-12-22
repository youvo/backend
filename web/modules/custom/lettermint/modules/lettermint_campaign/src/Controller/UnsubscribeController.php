<?php

namespace Drupal\lettermint_campaign\Controller;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Form\UnsubscribeForm;
use Drupal\lettermint_campaign\Service\ConsentTokens;
use Drupal\lettermint_campaign\Service\SubscriptionManager;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Handles the one-click unsubscribe link of the List-Unsubscribe header.
 *
 * A mail provider posts "List-Unsubscribe=One-Click" (RFC 8058) without
 * cookies or a form token: that post unsubscribes at once and gets a short
 * plain-text answer. Anything else shows a form whose button unsubscribes;
 * opening the link alone changes nothing, because mail scanners open links.
 * An invalid link, or one whose user or topic is gone, shows a plain message
 * or gets a 404. The page is public, shows no address, starts no session and
 * never fails.
 */
class UnsubscribeController implements ContainerInjectionInterface {

  use StringTranslationTrait;

  public function __construct(
    protected ConsentTokens $consentTokens,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FormBuilderInterface $formBuilder,
    protected LoggerInterface $logger,
    protected SubscriptionManager $subscriptionManager,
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
      $container->get('lettermint_campaign.subscription_manager'),
    );
  }

  /**
   * Unsubscribes on a one-click post, or shows the unsubscribe form.
   *
   * @return array<string, mixed>|\Symfony\Component\HttpFoundation\Response
   *   The page, or the answer to a one-click post.
   */
  public function unsubscribe(Request $request, string $topic_id, string $token): array|Response {

    $one_click = $request->isMethod('POST')
      && $request->request->get('List-Unsubscribe') === 'One-Click';

    try {
      $page = $this->invalid();
      $loaded = $this->load($topic_id, $token);
      if ($one_click) {
        return $this->oneClick($loaded);
      }
      if ($loaded !== NULL) {
        $page = $this->formBuilder->getForm(UnsubscribeForm::class, ...$loaded);
      }
    }
    catch (\Throwable $e) {
      $this->logger
        ->error('Unsubscribing through the one-click link failed: @class.', [
          '@class' => $e::class,
        ]);
      if ($one_click) {
        return $this->plainResponse('Unsubscribing failed.', 500);
      }
      $page = $this->invalid();
    }

    $page['#attached']['http_header'][] = ['X-Robots-Tag', 'noindex'];
    $page['#attached']['http_header'][] = ['Referrer-Policy', 'no-referrer'];
    $page['#cache']['max-age'] = 0;
    return $page;
  }

  /* Unsubscribing. */

  /**
   * Loads the user and the topic of a valid link.
   *
   * A blocked user can still unsubscribe: it only ends a subscription.
   *
   * @return array{0: \Drupal\user\UserInterface, 1: \Drupal\lettermint_campaign\Entity\TopicInterface}|null
   *   The user and the topic, or NULL for an invalid link or when either is
   *   gone.
   */
  protected function load(string $topic_id, string $token): ?array {
    $uid = $this->consentTokens->verifyUnsubscribe($token, $topic_id);
    if ($uid === NULL) {
      return NULL;
    }
    $account = $this->entityTypeManager->getStorage('user')->load($uid);
    $topic = $this->entityTypeManager
      ->getStorage('lettermint_topic')
      ->load($topic_id);
    if (!$account instanceof UserInterface || !$topic instanceof TopicInterface) {
      return NULL;
    }
    return [$account, $topic];
  }

  /**
   * Unsubscribes the user of a valid link, for a one-click post.
   *
   * @param array{0: \Drupal\user\UserInterface, 1: \Drupal\lettermint_campaign\Entity\TopicInterface}|null $loaded
   *   The user and the topic of the link, NULL for an invalid one.
   */
  protected function oneClick(?array $loaded): Response {
    if ($loaded === NULL) {
      return $this->plainResponse('This link is no longer valid.', 404);
    }
    [$account, $topic] = $loaded;
    $source = SubscriptionInterface::SOURCE_UNSUBSCRIBE;
    $this->subscriptionManager->unsubscribe($account, $topic, $source);
    return $this->plainResponse('Unsubscribed.', 200);
  }

  /* Responses. */

  /**
   * Builds the message of an invalid link.
   *
   * @return array<string, mixed>
   *   The message.
   */
  protected function invalid(): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('This link is no longer valid. The link to the email preferences in a newer mail still lets you unsubscribe.'),
    ];
  }

  /**
   * Builds a short plain-text answer for a mail provider.
   */
  protected function plainResponse(string $text, int $status): Response {
    return new Response($text, $status, [
      'Content-Type' => 'text/plain; charset=UTF-8',
      'Cache-Control' => 'no-store',
      'X-Robots-Tag' => 'noindex',
    ]);
  }

}
