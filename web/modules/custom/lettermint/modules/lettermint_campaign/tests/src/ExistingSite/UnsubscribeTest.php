<?php

namespace Drupal\Tests\lettermint_campaign\ExistingSite;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint_campaign\Entity\Subscription;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Service\ConsentTokens;
use Drupal\Tests\lettermint_campaign\Traits\CampaignTestTrait;
use Drupal\Tests\youvo\Traits\RequestTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the one-click unsubscribe link of the List-Unsubscribe header.
 */
#[Group('lettermint_campaign')]
class UnsubscribeTest extends ExistingSiteBase {

  use CampaignTestTrait;
  use RequestTrait;
  use StringTranslationTrait;

  /**
   * The topic of the links.
   */
  protected TopicInterface $topic;

  /**
   * Another topic of the same users.
   */
  protected TopicInterface $otherTopic;

  /**
   * The tokens service.
   */
  protected ConsentTokens $tokens;

  /**
   * Creates the topics.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->topic = $this->createCampaignTopic();
    $this->otherTopic = $this->createCampaignTopic();
    $this->tokens = $this->container
      ->get('lettermint_campaign.consent_tokens');
  }

  /**
   * Deletes the topics after their rows.
   */
  protected function tearDown(): void {
    $this->deleteCampaignTopics();
    parent::tearDown();
  }

  /**
   * Tests that a one-click post unsubscribes at once, and again harmlessly.
   *
   * The post goes to the exact URL of the header, in a language with a path
   * prefix, without a session or a form token.
   */
  public function testOneClickPost(): void {

    $user = $this->createAwkwardUser();
    $this->createSubscriptionRow($user, $this->topic, SubscriptionInterface::STATUS_SUBSCRIBED);
    $this->createSubscriptionRow($user, $this->otherTopic, SubscriptionInterface::STATUS_SUBSCRIBED);
    $other = $this->createAwkwardUser();
    $this->createSubscriptionRow($other, $this->topic, SubscriptionInterface::STATUS_SUBSCRIBED);
    $url = $this->tokens->unsubscribeUrl($user, $this->topic, 'en');
    $this->assertStringContainsString('/en/lettermint/unsubscribe/', $url);

    $response = $this->oneClick($url);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame('Unsubscribed.', $response->getContent());
    $this->assertSame([], $response->headers->getCookies());
    $subscription = $this->loadRow($user, $this->topic);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $subscription->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_UNSUBSCRIBE, $subscription->getSource());
    $unsubscribed_at = $subscription->getUnsubscribedAt();
    $this->assertNotNull($unsubscribed_at);

    // A second post answers the same and changes nothing.
    $response = $this->oneClick($url);
    $this->assertSame(200, $response->getStatusCode());
    $subscription = $this->loadRow($user, $this->topic);
    $this->assertSame($unsubscribed_at, $subscription->getUnsubscribedAt());

    // The other topic and the other user stay subscribed.
    $other_topic_row = $this->loadRow($user, $this->otherTopic);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $other_topic_row->getStatus());
    $other_user_row = $this->loadRow($other, $this->topic);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $other_user_row->getStatus());
  }

  /**
   * Tests that opening the link shows a form and only its button unsubscribes.
   */
  public function testFormUnsubscribes(): void {

    $user = $this->createAwkwardUser();
    $this->createSubscriptionRow($user, $this->topic, SubscriptionInterface::STATUS_SUBSCRIBED);
    $path = $this->path($user, $this->topic);

    $response = $this->request($path);
    $content = (string) $response->getContent();
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame([], $response->headers->getCookies());
    $robots = (string) $response->headers->get('X-Robots-Tag');
    $this->assertStringContainsString('noindex', $robots);
    $this->assertStringContainsString('lettermint-campaign-unsubscribe', $content);
    $this->assertStringContainsString('value="' . $this->t('Unsubscribe') . '"', $content);
    $this->assertStringNotContainsString('/lettermint/preferences/', $content);
    $this->assertStringNotContainsStringIgnoringCase('Example.com', $content);
    $subscription = $this->loadRow($user, $this->topic);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $subscription->getStatus());

    $response = $this->request($path, [
      'form_id' => 'lettermint_campaign_unsubscribe',
      'op' => (string) $this->t('Unsubscribe'),
    ]);
    $content = (string) $response->getContent();
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame([], $response->headers->getCookies());
    $result = $this->t('You are unsubscribed from %topic.', [
      '%topic' => $this->topic->label(),
    ]);
    $this->assertStringContainsString((string) $result, $content);
    $this->assertStringNotContainsString('/lettermint/preferences/', $content);
    $subscription = $this->loadRow($user, $this->topic);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $subscription->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_UNSUBSCRIBE, $subscription->getSource());
  }

  /**
   * Tests that invalid links change nothing and tell nothing.
   */
  public function testInvalidLinks(): void {

    $user = $this->createAwkwardUser();
    $this->createSubscriptionRow($user, $this->topic, SubscriptionInterface::STATUS_SUBSCRIBED);
    $token = $this->tokens->unsubscribeToken($user, $this->topic);
    [$id, $expires, $hmac] = explode('.', $token);
    $preferences_token = $this->tokens->preferencesToken($user);

    $topic_id = $this->topic->id();
    $other_topic_id = $this->otherTopic->id();
    $invalid_paths = [
      'other topic' => "/lettermint/unsubscribe/$other_topic_id/$token",
      'unknown topic' => "/lettermint/unsubscribe/gone_topic/$token",
      'signature' => "/lettermint/unsubscribe/$topic_id/$id.$expires." . strrev($hmac),
      'preferences token' => "/lettermint/unsubscribe/$topic_id/$preferences_token",
      'malformed' => "/lettermint/unsubscribe/$topic_id/x",
    ];
    $invalid = (string) $this->t('This link is no longer valid. The link to the email preferences in a newer mail still lets you unsubscribe.');
    foreach ($invalid_paths as $label => $path) {
      $response = $this->request($path);
      $this->assertSame(200, $response->getStatusCode(), $label);
      $content = (string) $response->getContent();
      $this->assertStringContainsString($invalid, $content, $label);
      $this->assertStringNotContainsString('lettermint-campaign-unsubscribe', $content, $label);

      $response = $this->oneClick($path);
      $this->assertSame(404, $response->getStatusCode(), $label);
    }

    // A deleted user's link is invalid too.
    $gone = $this->createAwkwardUser();
    $gone_path = $this->path($gone, $this->topic);
    $gone->delete();
    $this->assertSame(404, $this->oneClick($gone_path)->getStatusCode());

    $subscription = $this->loadRow($user, $this->topic);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $subscription->getStatus());
  }

  /**
   * Gets the path of a user's unsubscribe link for a topic.
   */
  protected function path(UserInterface $user, TopicInterface $topic): string {
    $token = $this->tokens->unsubscribeToken($user, $topic);
    return '/lettermint/unsubscribe/' . $topic->id() . '/' . $token;
  }

  /**
   * Posts the one-click body of RFC 8058, as a mail provider does.
   */
  protected function oneClick(string $url): Response {
    return $this->request($url, ['List-Unsubscribe' => 'One-Click']);
  }

  /**
   * Opens a URL anonymously; posts any parameters.
   *
   * Blocker mode is on, as in production: the mail providers' posts have to
   * pass it.
   *
   * @param string $url
   *   The path or absolute URL.
   * @param array<string, string>|null $parameters
   *   The posted parameters, or NULL for a GET.
   */
  protected function request(string $url, ?array $parameters = NULL): Response {

    $method = $parameters === NULL ? 'GET' : 'POST';
    $request = Request::create($url, $method, $parameters ?? []);

    $state = $this->container->get('state');
    $blocker_mode = $state->get('system.blocker_mode');
    $state->set('system.blocker_mode', TRUE);
    try {
      return $this->doRequest($request);
    }
    finally {
      $state->set('system.blocker_mode', $blocker_mode);
    }
  }

  /**
   * Loads the stored row of a user and topic.
   */
  protected function loadRow(UserInterface $user, TopicInterface $topic): SubscriptionInterface {
    $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_subscription')
      ->resetCache();
    $subscription = Subscription::loadByUserAndTopic((int) $user->id(), (string) $topic->id());
    $this->assertInstanceOf(SubscriptionInterface::class, $subscription);
    return $subscription;
  }

}
