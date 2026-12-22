<?php

namespace Drupal\Tests\lettermint_campaign\ExistingSite;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint\Service\LettermintSync;
use Drupal\lettermint_campaign\Entity\Subscription;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\Topic;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Service\ConsentTokens;
use Drupal\lettermint_campaign\Service\SubscriptionManager;
use Drupal\Tests\youvo\Traits\MailInterceptTrait;
use Drupal\Tests\youvo\Traits\RequestTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the preference page of the signed link and the subscriptions block.
 */
#[Group('lettermint_campaign')]
class PreferencesTest extends ExistingSiteBase {

  use MailInterceptTrait;
  use RequestTrait;
  use StringTranslationTrait;

  /**
   * The broadcast route of the topics.
   */
  protected LettermintRoute $broadcastRoute;

  /**
   * A topic with double opt-in.
   */
  protected TopicInterface $doubleOptInTopic;

  /**
   * A topic without double opt-in.
   */
  protected TopicInterface $directTopic;

  /**
   * The subscription manager.
   */
  protected SubscriptionManager $manager;

  /**
   * The tokens service.
   */
  protected ConsentTokens $tokens;

  /**
   * The Lettermint ID of the test route, as the sync maps it.
   */
  protected string $remoteRouteId;

  /**
   * The route ID map in State before the test.
   *
   * @var array<string, string>|null
   */
  protected ?array $routeIdsBefore;

  /**
   * The suppression IDs the test stored in the mirror.
   *
   * @var string[]
   */
  protected array $suppressionIds = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {

    parent::setUp();
    $this->interceptMails();

    $suffix = strtolower($this->randomMachineName(8));
    $this->broadcastRoute = LettermintRoute::create([
      'id' => 'test-prefs-bc-' . $suffix,
      'label' => 'Test preferences broadcast',
      'route_type' => LettermintRoute::ROUTE_TYPE_BROADCAST,
    ]);
    $this->broadcastRoute->save();
    $this->doubleOptInTopic = $this->createTopic('test_prefs_doi_' . $suffix, TRUE, 5);
    $this->directTopic = $this->createTopic('test_prefs_direct_' . $suffix, FALSE, -5);

    $this->manager = $this->container
      ->get('lettermint_campaign.subscription_manager');
    $this->tokens = $this->container
      ->get('lettermint_campaign.consent_tokens');

    // The sync maps the route's slug to its Lettermint ID.
    $state = $this->container->get('state');
    $this->routeIdsBefore = $state->get(LettermintSync::ROUTE_IDS_STATE);
    $this->remoteRouteId = $this->container->get('uuid')->generate();
    $route_ids = $this->routeIdsBefore ?? [];
    $route_ids[$this->broadcastRoute->id()] = $this->remoteRouteId;
    $state->set(LettermintSync::ROUTE_IDS_STATE, $route_ids);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {

    $state = $this->container->get('state');
    if ($this->routeIdsBefore === NULL) {
      $state->delete(LettermintSync::ROUTE_IDS_STATE);
    }
    else {
      $state->set(LettermintSync::ROUTE_IDS_STATE, $this->routeIdsBefore);
    }
    if ($this->suppressionIds !== []) {
      $storage = $this->container
        ->get('entity_type.manager')
        ->getStorage('lettermint_suppression');
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('suppression_id', $this->suppressionIds, 'IN')
        ->execute();
      $storage->delete($storage->loadMultiple($ids));
    }

    // A topic with subscriptions can't be deleted, so the rows go first.
    $topic_ids = [$this->doubleOptInTopic->id(), $this->directTopic->id()];
    $subscription_storage = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_subscription');
    $subscription_ids = $subscription_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('topic', $topic_ids, 'IN')
      ->execute();
    $subscriptions = $subscription_storage->loadMultiple($subscription_ids);
    $subscription_storage->delete($subscriptions);

    $this->doubleOptInTopic->delete();
    $this->directTopic->delete();
    $this->broadcastRoute->delete();
    parent::tearDown();
  }

  /**
   * Tests subscribing and unsubscribing on the page, without a session.
   */
  public function testPageSubscribeAndUnsubscribe(): void {

    $doi_topic = $this->doubleOptInTopic;
    $direct_topic = $this->directTopic;
    $user = $this->createAwkwardUser();
    $token = $this->tokens->preferencesToken($user);
    $other = $this->createAwkwardUser();
    $other_rows = $this->subscribeOther($other);

    // The page lists both topics, by weight, unchecked, and no address.
    $response = $this->preferencesPage($token);
    $content = (string) $response->getContent();
    $this->assertPrivateResponse($response);
    $this->assertStringContainsString((string) $this->t('Email preferences'), $content);
    $this->assertStringContainsString(Html::escape($doi_topic->getDescription()), $content);
    $direct_position = strpos($content, $direct_topic->label());
    $doi_position = strpos($content, $doi_topic->label());
    $this->assertNotFalse($direct_position);
    $this->assertNotFalse($doi_position);
    $this->assertLessThan($doi_position, $direct_position);
    $this->assertFalse($this->isChecked($content, $doi_topic));
    $this->assertFalse($this->isChecked($content, $direct_topic));
    $this->assertNoAddress($content, $user);

    // Checking the double opt-in topic makes it pending and sends a mail.
    $cached_forms = $this->cachedFormCount();
    $response = $this->preferencesPage($token, [$doi_topic]);
    $content = (string) $response->getContent();
    $this->assertPrivateResponse($response);
    $this->assertSame($cached_forms, $this->cachedFormCount());
    $this->assertStringContainsString((string) $this->t('Your preferences are saved.'), $content);
    $this->assertStringContainsString($this->pleaseConfirmText($doi_topic), $content);
    $subscription = $this->loadSubscription($user, $doi_topic);
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $subscription->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_PREFERENCES, $subscription->getSource());
    $this->assertCount(1, $this->mailsTo($user));
    $this->assertTrue($this->isChecked($content, $doi_topic));
    $this->assertStringContainsString((string) $this->t('Awaiting your confirmation by mail.'), $content);
    $this->assertNoAddress($content, $user);

    // Checking the other topic subscribes directly; the pending topic stays
    // pending and gets no second mail.
    $this->interceptedMails = [];
    $content = (string) $this->preferencesPage($token, [$doi_topic, $direct_topic])
      ->getContent();
    $this->assertStringNotContainsString($this->pleaseConfirmText($doi_topic), $content);
    $subscription = $this->loadSubscription($user, $direct_topic);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $subscription->getStatus());
    $subscription = $this->loadSubscription($user, $doi_topic);
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $subscription->getStatus());
    $this->assertSame([], $this->mailsTo($user));
    $this->assertTrue($this->isChecked($content, $direct_topic));

    // Unchecking unsubscribes, with the source of the page.
    $content = (string) $this->preferencesPage($token, [$doi_topic])
      ->getContent();
    $subscription = $this->loadSubscription($user, $direct_topic);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $subscription->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_PREFERENCES, $subscription->getSource());
    $this->assertFalse($this->isChecked($content, $direct_topic));
    $subscription = $this->loadSubscription($user, $doi_topic);
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $subscription->getStatus());

    $this->assertOtherRowsUnchanged($other_rows);
  }

  /**
   * Tests that saving an old page keeps a change made since it was opened.
   */
  public function testOldPageKeepsNewerChoice(): void {

    $doi_topic = $this->doubleOptInTopic;
    $direct_topic = $this->directTopic;
    $user = $this->createAwkwardUser();
    $token = $this->tokens->preferencesToken($user);
    $source = SubscriptionInterface::SOURCE_PROFILE;
    $this->subscribe($user, $direct_topic, $source);
    $content = (string) $this->preferencesPage($token)->getContent();
    $this->assertMatchesRegularExpression('/<input[^>]*name="shown"[^>]*value="[^"]*' . $direct_topic->id() . '/', $content);

    // The page showed the direct topic as checked; the user then left it.
    $manager = $this->container
      ->get('lettermint_campaign.subscription_manager');
    $manager->unsubscribe($user, $direct_topic, SubscriptionInterface::SOURCE_UNSUBSCRIBE);
    $shown = (string) $direct_topic->id();
    $this->preferencesPage($token, [$direct_topic, $doi_topic], shown: $shown);

    $left = $this->loadSubscription($user, $direct_topic);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $left->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_UNSUBSCRIBE, $left->getSource());
    $checked = $this->loadSubscription($user, $doi_topic);
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $checked->getStatus());

    // The other way round, a new subscription stays.
    $manager->subscribe($user, $direct_topic, $source);
    $shown = (string) $doi_topic->id();
    $response = $this->preferencesPage($token, [$doi_topic], shown: $shown);
    $content = (string) $response->getContent();
    $message = (string) $this->t('The choice for %topic has changed since this page was opened, so it was left as it is.', [
      '%topic' => $direct_topic->label(),
    ]);
    $this->assertStringContainsString($message, $content);
    $this->assertTrue($this->isChecked($content, $direct_topic));
    $kept = $this->loadSubscription($user, $direct_topic);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $kept->getStatus());
  }

  /**
   * Tests that each box shows the topic's consent text, escaped.
   */
  public function testConsentTextShown(): void {
    $consent_text = 'Ich willige ein <b>&amp; "zu"</b>';
    $this->directTopic->set('consent_text', $consent_text)->save();
    $token = $this->tokens->preferencesToken($this->createAwkwardUser());
    $content = (string) $this->preferencesPage($token)->getContent();
    $this->assertStringContainsString(Html::escape($consent_text), $content);
    $this->assertStringNotContainsString('<b>&amp;', $content);
  }

  /**
   * Tests unsubscribing from all topics on the page.
   */
  public function testPageUnsubscribeFromAll(): void {

    $doi_topic = $this->doubleOptInTopic;
    $direct_topic = $this->directTopic;
    $user = $this->createAwkwardUser();
    $this->subscribe($user, $doi_topic, SubscriptionInterface::SOURCE_PROFILE);
    $this->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PROFILE);
    $other = $this->createAwkwardUser();
    $other_rows = $this->subscribeOther($other);

    // A pending and a subscribed topic are both checked.
    $token = $this->tokens->preferencesToken($user);
    $content = (string) $this->preferencesPage($token)->getContent();
    $this->assertTrue($this->isChecked($content, $doi_topic));
    $this->assertTrue($this->isChecked($content, $direct_topic));
    $this->assertStringContainsString((string) $this->t('Awaiting your confirmation by mail.'), $content);

    $cached_forms = $this->cachedFormCount();
    $response = $this->preferencesPage($token, [$doi_topic, $direct_topic], (string) $this->t('Unsubscribe from all'));
    $content = (string) $response->getContent();
    $this->assertPrivateResponse($response);
    $this->assertSame($cached_forms, $this->cachedFormCount());
    $this->assertStringContainsString((string) $this->t('You are unsubscribed from all topics.'), $content);
    foreach ([$doi_topic, $direct_topic] as $topic) {
      $subscription = $this->loadSubscription($user, $topic);
      $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $subscription->getStatus());
      $this->assertSame(SubscriptionInterface::SOURCE_PREFERENCES, $subscription->getSource());
      $this->assertFalse($this->isChecked($content, $topic));
    }

    $this->assertOtherRowsUnchanged($other_rows);
  }

  /**
   * Tests that invalid links show a plain message and no form.
   */
  public function testInvalidLinks(): void {

    $doi_topic = $this->doubleOptInTopic;
    $direct_topic = $this->directTopic;
    $user = $this->createAwkwardUser();
    $this->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PROFILE);
    $token = $this->tokens->preferencesToken($user);
    [$id, $expires, $hmac] = explode('.', $token);

    $expired_tokens = $this->tokensAt(time() - ConsentTokens::PREFERENCES_LIFETIME - 86400);
    $blocked = $this->createAwkwardUser();
    $blocked->block()->save();
    $missing = $this->createMock(AccountInterface::class);
    $missing->method('id')->willReturn(2147483000);
    $moved = $this->createAwkwardUser();
    $moved_token = $this->tokens->preferencesToken($moved);
    $moved->setEmail('moved.' . $moved->getEmail())->save();

    $invalid_tokens = [
      'tampered' => "$id.$expires." . strrev($hmac),
      'expired' => $expired_tokens->preferencesToken($user),
      'blocked' => $this->tokens->preferencesToken($blocked),
      'missing' => $this->tokens->preferencesToken($missing),
      'other address' => $moved_token,
      'malformed' => 'not-a-token',
    ];
    $invalid_text = (string) $this->t('This link is no longer valid.');
    foreach ($invalid_tokens as $label => $invalid_token) {
      $responses = [
        $this->preferencesPage($invalid_token),
        $this->preferencesPage($invalid_token, [$doi_topic]),
      ];
      foreach ($responses as $response) {
        $content = (string) $response->getContent();
        $this->assertSame(200, $response->getStatusCode(), $label);
        $this->assertStringContainsString($invalid_text, $content, $label);
        $this->assertStringNotContainsString('name="topics[', $content, $label);
        $this->assertStringNotContainsString((string) $this->t('Unsubscribe from all'), $content, $label);
        $this->assertPrivateResponse($response);
      }
    }
    $doi_topic_id = (string) $doi_topic->id();
    $this->assertNull(Subscription::loadByUserAndTopic((int) $user->id(), $doi_topic_id));
    $subscription = $this->loadSubscription($user, $direct_topic);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $subscription->getStatus());
  }

  /**
   * Tests that a topic refused after a spam complaint is not offered.
   *
   * The user's address has a complaint suppression on the topics' route, so
   * neither topic is offered.
   */
  public function testSpamComplaintTopicNotOffered(): void {

    $doi_topic = $this->doubleOptInTopic;
    $direct_topic = $this->directTopic;
    $user = $this->createAwkwardUser();
    $this->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PROFILE);
    $this->manager
      ->unsubscribe($user, $direct_topic, SubscriptionInterface::SOURCE_SPAM_COMPLAINT);
    $this->storeComplaintSuppression($user);

    $token = $this->tokens->preferencesToken($user);
    $content = (string) $this->preferencesPage($token)->getContent();
    $this->assertStringContainsString((string) $this->t('Unsubscribe from all'), $content);
    $this->assertStringNotContainsString($doi_topic->label(), $content);
    $this->assertStringNotContainsString($direct_topic->label(), $content);

    // A posted box for it changes nothing.
    $this->preferencesPage($token, [$direct_topic, $doi_topic]);
    $doi_topic_id = (string) $doi_topic->id();
    $this->assertNull(Subscription::loadByUserAndTopic((int) $user->id(), $doi_topic_id));
    $subscription = $this->loadSubscription($user, $direct_topic);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $subscription->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_SPAM_COMPLAINT, $subscription->getSource());
  }

  /**
   * Tests that a topic the user may not subscribe to can still be left.
   *
   * Staff subscribed the user again after a complaint. The page shows the
   * topic while the user is on it, and refuses it once they left.
   */
  public function testSubscribedTopicNotOfferedCanBeLeft(): void {

    $direct_topic = $this->directTopic;
    $user = $this->createAwkwardUser();
    $this->storeComplaintSuppression($user);
    $this->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_STAFF);

    $token = $this->tokens->preferencesToken($user);
    $content = (string) $this->preferencesPage($token)->getContent();
    $this->assertTrue($this->isChecked($content, $direct_topic));

    // Unchecking unsubscribes, and the topic is no longer offered.
    $content = (string) $this->preferencesPage($token, [])->getContent();
    $subscription = $this->loadSubscription($user, $direct_topic);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $subscription->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_PREFERENCES, $subscription->getSource());
    $this->assertStringNotContainsString($direct_topic->label(), $content);

    // Checking it again is refused.
    $this->preferencesPage($token, [$direct_topic]);
    $subscription = $this->loadSubscription($user, $direct_topic);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $subscription->getStatus());
  }

  /**
   * Tests the block for the logged-in user, with the source "profile".
   */
  public function testBlock(): void {

    $doi_topic = $this->doubleOptInTopic;
    $direct_topic = $this->directTopic;
    $user = $this->createAwkwardUser();
    $other = $this->createAwkwardUser();
    $other_rows = $this->subscribeOther($other);
    $block = $this->container
      ->get('plugin.manager.block')
      ->createInstance('lettermint_campaign_subscriptions');
    $this->assertFalse($block->access(new AnonymousUserSession()));
    $this->assertTrue($block->access($user));
    $this->assertContains('user', $block->getCacheContexts());

    // On the preference page the block is hidden: its form has the same ID.
    $route = $this->container
      ->get('router.route_provider')
      ->getRouteByName('lettermint_campaign.preferences');
    $page_request = Request::create('/lettermint/preferences/1.1.x');
    $attributes = $page_request->attributes;
    $attributes->set(RouteObjectInterface::ROUTE_NAME, 'lettermint_campaign.preferences');
    $attributes->set(RouteObjectInterface::ROUTE_OBJECT, $route);
    $request_stack = $this->container->get('request_stack');
    $request_stack->push($page_request);
    try {
      $this->assertFalse($block->access($user));
    }
    finally {
      $request_stack->pop();
    }

    $account_switcher = $this->container->get('account_switcher');
    $account_switcher->switchTo($user);
    try {
      $build = $block->build();
      $html = (string) $this->container
        ->get('renderer')
        ->renderInIsolation($build);
      $this->assertStringContainsString($direct_topic->label(), $html);
      $this->assertStringContainsString($doi_topic->label(), $html);
      $this->assertNoAddress($html, $user);

      // Submitting the block's form changes the user's rows with "profile".
      // The post carries the rendered form token and reuses the session that
      // holds its seed.
      $this->assertSame(1, preg_match('#name="form_token" value="([^"]+)"#', $html, $matches));
      $form_token = $matches[1];
      $request = Request::create('/', 'POST', [
        'form_id' => 'lettermint_campaign_preferences',
        'form_token' => $form_token,
        'topics' => [$direct_topic->id() => '1'],
        'op' => (string) $this->t('Save'),
      ]);
      $request->setSession($request_stack->getCurrentRequest()->getSession());
      $request_stack->push($request);
      try {
        $block->build();
      }
      finally {
        $request_stack->pop();
      }
    }
    finally {
      $account_switcher->switchBack();
    }

    $subscription = $this->loadSubscription($user, $direct_topic);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $subscription->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_PROFILE, $subscription->getSource());
    $this->assertOtherRowsUnchanged($other_rows);
  }

  /**
   * Tests that the preference URL opens the user's page.
   */
  public function testPreferencesUrl(): void {

    $direct_topic = $this->directTopic;
    $user = $this->createAwkwardUser();
    $this->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PROFILE);
    $langcode = $this->container
      ->get('language_manager')
      ->getDefaultLanguage()
      ->getId();
    $url = $this->tokens->preferencesUrl($user, $langcode);
    $this->assertMatchesRegularExpression('#^https?://[^/]+/lettermint/preferences/[0-9]+\.[0-9]+\.[A-Za-z0-9_-]{43}$#', $url);

    $path = (string) parse_url($url, PHP_URL_PATH);
    $token = substr($path, strlen('/lettermint/preferences/'));
    $uid = $this->tokens->verifyPreferences($token, (string) $user->getEmail());
    $this->assertSame((int) $user->id(), $uid);
    $content = (string) $this->preferencesPage($token)->getContent();
    $this->assertTrue($this->isChecked($content, $direct_topic));
  }

  /**
   * Creates a topic on the test route.
   */
  protected function createTopic(string $id, bool $double_opt_in, int $weight): TopicInterface {
    $topic = Topic::create([
      'id' => $id,
      'label' => 'Test topic ' . $id,
      'description' => 'About ' . $id . ' & more',
      'route' => $this->broadcastRoute->id(),
      'from_name' => 'Test',
      'from_address' => 'test@example.org',
      'double_opt_in' => $double_opt_in,
      'weight' => $weight,
    ]);
    $topic->save();
    return $topic;
  }

  /**
   * Creates a user with an awkward address.
   */
  protected function createAwkwardUser(): UserInterface {
    $user = $this->createUser([], NULL, FALSE, [
      'mail' => "O'Neil+Test" . $this->randomMachineName(8) . '@Example.com',
    ]);
    $this->markEntityForCleanup($user);
    return $user;
  }

  /**
   * Subscribes through the manager and marks the row for cleanup.
   */
  protected function subscribe(UserInterface $user, TopicInterface $topic, string $source): SubscriptionInterface {
    $subscription = $this->manager->subscribe($user, $topic, $source);
    $this->markEntityForCleanup($subscription);
    return $subscription;
  }

  /**
   * Stores a complaint suppression of the user's address on the test route.
   */
  protected function storeComplaintSuppression(UserInterface $user): void {
    $suppression_id = 'sup-test-' . strtolower($this->randomMachineName(12));
    $this->suppressionIds[] = $suppression_id;
    $this->container
      ->get('lettermint.suppression_mirror')
      ->upsert([
        'id' => $suppression_id,
        'type' => 'email',
        'value' => $user->getEmail(),
        'scope' => 'route',
        'route_id' => $this->remoteRouteId,
        'applies_to' => 'broadcast',
        'reason' => 'spam_complaint',
        'created_at' => '2026-12-01T10:00:00Z',
      ]);
  }

  /**
   * Gives another user a pending and a subscribed row.
   *
   * @return array<int, array{id: int|string|null, status: string, source: string|null}>
   *   The rows as stored.
   */
  protected function subscribeOther(UserInterface $other): array {
    $rows = [];
    foreach ([$this->doubleOptInTopic, $this->directTopic] as $topic) {
      $subscription = $this->subscribe($other, $topic, SubscriptionInterface::SOURCE_PROFILE);
      $rows[] = [
        'id' => $subscription->id(),
        'status' => $subscription->getStatus(),
        'source' => $subscription->getSource(),
      ];
    }
    return $rows;
  }

  /**
   * Asserts that the rows of another user are unchanged.
   *
   * @param array<int, array{id: int|string|null, status: string, source: string|null}> $rows
   *   The rows as stored before.
   */
  protected function assertOtherRowsUnchanged(array $rows): void {
    $storage = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_subscription');
    foreach ($rows as $row) {
      $stored = $storage->loadUnchanged($row['id']);
      $this->assertInstanceOf(SubscriptionInterface::class, $stored);
      $this->assertSame($row['status'], $stored->getStatus());
      $this->assertSame($row['source'], $stored->getSource());
    }
  }

  /**
   * Loads the stored row of a user and topic, and marks it for cleanup.
   */
  protected function loadSubscription(UserInterface $user, TopicInterface $topic): SubscriptionInterface {
    $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_subscription')
      ->resetCache();
    $subscription = Subscription::loadByUserAndTopic((int) $user->id(), (string) $topic->id());
    $this->assertInstanceOf(SubscriptionInterface::class, $subscription);
    $this->markEntityForCleanup($subscription);
    return $subscription;
  }

  /**
   * Gets the intercepted mails to a user.
   *
   * @return array<int, array<string, mixed>>
   *   The mails.
   */
  protected function mailsTo(UserInterface $user): array {
    $mails = array_filter($this->interceptedMails, static fn ($mail) => $mail['to'] === [$user->getEmail()]);
    return array_values($mails);
  }

  /**
   * Opens the preference page anonymously, with blocker mode off.
   *
   * With checked topics or another button, it posts the form, as a browser
   * does: an unchecked box is not sent.
   *
   * @param string $token
   *   The token of the link.
   * @param \Drupal\lettermint_campaign\Entity\TopicInterface[]|null $checked
   *   The topics to post as checked, or NULL for a GET.
   * @param string|null $op
   *   The button to post, or NULL for the save button.
   * @param string|null $shown
   *   The IDs of the topics the posted page showed as checked, or NULL for
   *   the current ones.
   */
  protected function preferencesPage(string $token, ?array $checked = NULL, ?string $op = NULL, ?string $shown = NULL): Response {

    $method = 'GET';
    $parameters = [];
    if ($checked !== NULL) {
      $method = 'POST';
      $parameters = [
        'form_id' => 'lettermint_campaign_preferences',
        'op' => $op ?? (string) $this->t('Save'),
      ];
      foreach ($checked as $topic) {
        $parameters['topics'][$topic->id()] = '1';
      }
      if ($shown !== NULL) {
        $parameters['shown'] = $shown;
      }
    }
    $request = Request::create('/lettermint/preferences/' . $token, $method, $parameters);

    $state = $this->container->get('state');
    $blocker_mode = $state->get('system.blocker_mode');
    $state->set('system.blocker_mode', FALSE);
    try {
      return $this->doRequest($request);
    }
    finally {
      $state->set('system.blocker_mode', $blocker_mode);
    }
  }

  /**
   * Asserts a 200 that starts no session and is neither cached nor indexed.
   */
  protected function assertPrivateResponse(Response $response): void {
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame([], $response->headers->getCookies());
    $robots = (string) $response->headers->get('X-Robots-Tag');
    $this->assertStringContainsString('noindex', $robots);
    $referrer_policy = $response->headers->get('Referrer-Policy');
    $this->assertSame('no-referrer', $referrer_policy);
    $cache_control = (string) $response->headers->get('Cache-Control');
    $this->assertStringContainsString('no-cache', $cache_control);
    $this->assertStringNotContainsString('public', $cache_control);
  }

  /**
   * Asserts that a page shows no part of the user's address.
   */
  protected function assertNoAddress(string $content, UserInterface $user): void {
    $email = (string) $user->getEmail();
    $local_part = explode('@', $email)[0];
    foreach ([$email, Html::escape($email), $local_part, Html::escape($local_part)] as $needle) {
      $this->assertStringNotContainsStringIgnoringCase($needle, $content);
    }
  }

  /**
   * Checks whether the box of a topic is checked.
   */
  protected function isChecked(string $content, TopicInterface $topic): bool {
    $name = preg_quote('topics[' . $topic->id() . ']', '#');
    $this->assertSame(1, preg_match('#<input[^>]*name="' . $name . '"[^>]*>#', $content, $matches), (string) $topic->id());
    return str_contains($matches[0], 'checked');
  }

  /**
   * Counts the forms in the form cache.
   */
  protected function cachedFormCount(): int {
    $count = $this->container
      ->get('database')
      ->select('key_value_expire')
      ->condition('collection', 'form')
      ->countQuery()
      ->execute()
      ->fetchField();
    return (int) $count;
  }

  /**
   * Builds the tokens service at a fixed time.
   */
  protected function tokensAt(int $now): ConsentTokens {
    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn($now);
    return new ConsentTokens(
      $this->container->get('language_manager'),
      $this->container->get('private_key'),
      $time,
    );
  }

  /**
   * Returns the message that asks to confirm a topic by mail.
   */
  protected function pleaseConfirmText(TopicInterface $topic): string {
    $args = ['%topic' => $topic->label()];
    return (string) $this->t('Please confirm %topic through the link we sent you.', $args);
  }

}
