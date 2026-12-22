<?php

namespace Drupal\Tests\lettermint_campaign\ExistingSite;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\language\ConfigurableLanguageManagerInterface;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint\Service\LettermintSync;
use Drupal\lettermint_campaign\Entity\Subscription;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\Topic;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Exception\SubscriptionRefusedException;
use Drupal\lettermint_campaign\Service\ConfirmationMailer;
use Drupal\lettermint_campaign\Service\ConsentTokens;
use Drupal\lettermint_campaign\Service\SubscriptionManager;
use Drupal\Tests\youvo\Traits\MailInterceptTrait;
use Drupal\Tests\youvo\Traits\RequestTrait;
use Drupal\user\UserInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as HttpResponse;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests subscribing, double opt-in, the confirmation link and housekeeping.
 */
#[Group('lettermint_campaign')]
class SubscriptionManagerTest extends ExistingSiteBase {

  use MailInterceptTrait;
  use RequestTrait;
  use StringTranslationTrait;

  /**
   * The path of the subscription collection.
   */
  const string COLLECTION = '/api/lettermint_subscription/lettermint_subscription';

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
   * The suppression IDs the test stored in the mirror.
   *
   * @var string[]
   */
  protected array $suppressionIds = [];

  /**
   * The settings before the test changed the tokens.
   *
   * @var array<string, mixed>|null
   */
  protected ?array $settingsBefore = NULL;

  /**
   * The Lettermint ID of the test route, as the sync maps it.
   */
  protected string $remoteRouteId;

  /**
   * The state the test changes, as it was before the test.
   *
   * @var array<string, mixed>
   */
  protected array $stateBefore = [];

  /**
   * The requests of the mock client.
   *
   * @var array<int, array{request: \Psr\Http\Message\RequestInterface}>
   */
  protected array $history = [];

  /**
   * The entries logged to the lettermint channel.
   *
   * @var array<int, array{level: mixed, message: string, context: array<string, mixed>}>
   */
  protected array $logRecords = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {

    parent::setUp();
    $this->interceptMails();

    $suffix = strtolower($this->randomMachineName(8));
    $this->broadcastRoute = LettermintRoute::create([
      'id' => 'test-manager-bc-' . $suffix,
      'label' => 'Test manager broadcast',
      'route_type' => LettermintRoute::ROUTE_TYPE_BROADCAST,
    ]);
    $this->broadcastRoute->save();
    $this->doubleOptInTopic = $this->createTopic('test_manager_doi_' . $suffix, TRUE);
    $this->directTopic = $this->createTopic('test_manager_direct_' . $suffix, FALSE);

    $this->manager = $this->container
      ->get('lettermint_campaign.subscription_manager');
    $state = $this->container->get('state');
    $key = LettermintSync::ROUTE_IDS_STATE;
    $this->stateBefore[$key] = $state->get($key);

    // The sync maps the route's slug to its Lettermint ID.
    $this->remoteRouteId = $this->container->get('uuid')->generate();
    $route_ids = $state->get(LettermintSync::ROUTE_IDS_STATE, []);
    $route_ids[$this->broadcastRoute->id()] = $this->remoteRouteId;
    $state->set(LettermintSync::ROUTE_IDS_STATE, $route_ids);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {

    $state = $this->container->get('state');
    foreach ($this->stateBefore as $key => $value) {
      $value === NULL ? $state->delete($key) : $state->set($key, $value);
    }
    if ($this->settingsBefore !== NULL) {
      new Settings($this->settingsBefore);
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
   * Tests double opt-in from the mail to the confirmation link.
   */
  public function testDoubleOptInConfirmation(): void {

    $user = $this->createAwkwardUser();
    $topic = $this->doubleOptInTopic;
    $subscription = $this->subscribe($user, $topic, SubscriptionInterface::SOURCE_PROFILE);

    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $subscription->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_PROFILE, $subscription->getSource());
    $this->assertSame($topic->getConsentVersion(), $subscription->getConsentVersion());
    $this->assertNotNull($subscription->getSubscribedAt());
    $this->assertNull($subscription->getConfirmedAt());
    $mails = $this->mailsTo($user);
    $this->assertCount(1, $mails);
    // On this site the mailer policy words the mail.
    $this->assertSame('lettermint_campaign.subscription.confirmation', $mails[0]['tag']);
    $this->assertSame('Bitte bestätige Deine Anmeldung: ' . $topic->label(), $mails[0]['subject']);
    $this->assertStringContainsString($topic->label(), $mails[0]['html']);
    $this->assertStringContainsString('Anmeldung bestätigen', $mails[0]['html']);

    // Subscribing again later while pending sends the mail again.
    $this->backdate($subscription, 60);
    $this->interceptedMails = [];
    $this->subscribe($user, $topic, SubscriptionInterface::SOURCE_PREFERENCES);
    $subscription = $this->reload($subscription);
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $subscription->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_PREFERENCES, $subscription->getSource());
    $mails = $this->mailsTo($user);
    $this->assertCount(1, $mails);

    // Opening the link in the mail only asks, as a mail scanner would.
    $token = $this->confirmToken($mails[0]['html']);
    $response = $this->confirmPage($token);
    $content = (string) $response->getContent();
    $this->assertSame(200, $response->getStatusCode());
    $this->assertStringContainsString($this->confirmButton(), $content);
    $this->assertStringContainsString($topic->label(), $content);
    $robots = (string) $response->headers->get('X-Robots-Tag');
    $this->assertStringContainsString('noindex', $robots);
    $referrer_policy = $response->headers->get('Referrer-Policy');
    $this->assertSame('no-referrer', $referrer_policy);
    $this->assertSame([], $response->headers->getCookies());
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $this->statusOf($subscription));

    // The button confirms, without a session or a cached form.
    $cached_forms = $this->cachedFormCount();
    $response = $this->confirmPage($token, 'POST');
    $content = (string) $response->getContent();
    $this->assertSame(200, $response->getStatusCode());
    $this->assertStringContainsString($this->confirmedText($topic), $content);
    $this->assertStringNotContainsString($this->confirmButton(), $content);
    $referrer_policy = $response->headers->get('Referrer-Policy');
    $this->assertSame('no-referrer', $referrer_policy);
    $this->assertSame([], $response->headers->getCookies());
    $this->assertSame($cached_forms, $this->cachedFormCount());
    $subscription = $this->reload($subscription);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $subscription->getStatus());
    $this->assertNotNull($subscription->getConfirmedAt());

    // The link used again changes nothing.
    $confirmed_at = $subscription->getConfirmedAt();
    foreach ([$this->confirmPage($token), $this->confirmPage($token, 'POST')] as $response) {
      $content = (string) $response->getContent();
      $this->assertSame(200, $response->getStatusCode());
      $this->assertStringContainsString($this->confirmedText($topic, TRUE), $content);
      $this->assertStringNotContainsString($this->confirmButton(), $content);
    }
    $stored = $this->reload($subscription);
    $this->assertSame($confirmed_at, $stored->getConfirmedAt());

    // Subscribing while subscribed changes nothing and sends nothing.
    $this->interceptedMails = [];
    $this->subscribe($user, $topic, SubscriptionInterface::SOURCE_API);
    $subscription = $this->reload($subscription);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $subscription->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_PREFERENCES, $subscription->getSource());
    $this->assertSame([], $this->mailsTo($user));
  }

  /**
   * Tests that the confirm page shows the topic's consent text, escaped.
   */
  public function testConfirmPageShowsConsentText(): void {
    $consent_text = 'Ich willige ein <b>&amp; "zu"</b>';
    $topic = $this->doubleOptInTopic;
    $topic->set('consent_text', $consent_text)->save();
    $user = $this->createAwkwardUser();
    $this->subscribe($user, $topic, SubscriptionInterface::SOURCE_PROFILE);
    $token = $this->confirmToken($this->mailsTo($user)[0]['html']);
    $content = (string) $this->confirmPage($token)->getContent();
    $this->assertStringContainsString($this->confirmButton(), $content);
    $this->assertStringContainsString(Html::escape($consent_text), $content);
    $this->assertStringNotContainsString('<b>&amp;', $content);
  }

  /**
   * Tests that invalid confirmation links show a plain page and change nothing.
   */
  public function testConfirmLinkRefusesInvalidTokens(): void {

    $manager = $this->manager;
    $doi_topic = $this->doubleOptInTopic;

    $user = $this->createAwkwardUser();
    $subscription = $this->subscribe($user, $doi_topic, SubscriptionInterface::SOURCE_PROFILE);
    $email = (string) $user->getEmail();
    $tokens = $this->container->get('lettermint_campaign.consent_tokens');
    $token = $tokens->confirmationToken($subscription, $email);
    [$id, $expires, $hmac] = explode('.', $token);

    // A token signed eight days ago has expired.
    $expired_tokens = $this->tokensAt(time() - 8 * 86400);
    $expired = $expired_tokens->confirmationToken($subscription, $email);
    $unknown_subscription = Subscription::create(['id' => 2147483000]);
    $unknown = $tokens->confirmationToken($unknown_subscription, $email);

    $invalid_tokens = [
      'tampered' => "$id.$expires." . strrev($hmac),
      'expired' => $expired,
      'malformed' => 'not-a-token',
      'preferences' => $tokens->preferencesToken($user),
      'unknown' => $unknown,
    ];
    foreach ($invalid_tokens as $label => $invalid_token) {
      $response = $this->confirmPage($invalid_token, 'POST');
      $content = (string) $response->getContent();
      $this->assertSame(200, $response->getStatusCode(), $label);
      $this->assertStringNotContainsString($this->confirmButton(), $content, $label);
      $response = $this->confirmPage($invalid_token);
      $this->assertSame(200, $response->getStatusCode(), $label);
      $this->assertStringContainsString($this->invalidLinkText(), (string) $response->getContent(), $label);
      $robots = (string) $response->headers->get('X-Robots-Tag');
      $this->assertStringContainsString('noindex', $robots, $label);
    }
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $this->statusOf($subscription));

    // An unsubscribed row is not confirmed by an earlier link.
    $manager->unsubscribe($user, $doi_topic, SubscriptionInterface::SOURCE_PROFILE);
    $response = $this->confirmPage($token);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertStringContainsString($this->invalidLinkText(), (string) $response->getContent());
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $this->statusOf($subscription));
  }

  /**
   * Tests that a link from an earlier pending round is refused.
   */
  public function testConfirmLinkOfEarlierRoundRefused(): void {

    $manager = $this->manager;
    $user = $this->createAwkwardUser();
    $topic = $this->doubleOptInTopic;
    $subscription = $this->subscribe($user, $topic, SubscriptionInterface::SOURCE_PROFILE);

    // The round began two minutes ago, and its link was sent a minute ago.
    $this->backdate($subscription, 120);
    $earlier_tokens = $this->tokensAt(time() - 60);
    $earlier_token = $earlier_tokens
      ->confirmationToken($subscription, (string) $user->getEmail());
    $content = (string) $this->confirmPage($earlier_token)->getContent();
    $this->assertStringContainsString($this->confirmButton(), $content);

    // A new round after an unsubscribe makes the earlier link invalid.
    $manager->unsubscribe($user, $topic, SubscriptionInterface::SOURCE_PROFILE);
    $this->interceptedMails = [];
    $this->subscribe($user, $topic, SubscriptionInterface::SOURCE_PROFILE);
    $earlier_responses = [
      $this->confirmPage($earlier_token),
      $this->confirmPage($earlier_token, 'POST'),
    ];
    foreach ($earlier_responses as $response) {
      $content = (string) $response->getContent();
      $this->assertSame(200, $response->getStatusCode());
      $this->assertStringContainsString($this->invalidLinkText(), $content);
      $this->assertStringNotContainsString($this->confirmButton(), $content);
    }
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $this->statusOf($subscription));

    // The link of the new round works.
    $mails = $this->mailsTo($user);
    $this->assertCount(1, $mails);
    $response = $this->confirmPage($this->confirmToken($mails[0]['html']), 'POST');
    $this->assertStringContainsString($this->confirmedText($topic), (string) $response->getContent());
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $this->statusOf($subscription));
  }

  /**
   * Tests that a confirmation link counts only for the address it was sent to.
   */
  public function testConfirmLinkBoundToAddress(): void {

    $user = $this->createAwkwardUser();
    $original_email = (string) $user->getEmail();
    $topic = $this->doubleOptInTopic;
    $subscription = $this->subscribe($user, $topic, SubscriptionInterface::SOURCE_PROFILE);
    $mails = $this->mailsTo($user);
    $this->assertCount(1, $mails);
    $token = $this->confirmToken($mails[0]['html']);

    // After an email change the link is refused, on GET and on POST.
    $changed_email = "Changed+O'Neil" . $this->randomMachineName(8) . '@Example.com';
    $user->setEmail($changed_email)->save();
    foreach ([$this->confirmPage($token), $this->confirmPage($token, 'POST')] as $response) {
      $content = (string) $response->getContent();
      $this->assertSame(200, $response->getStatusCode());
      $this->assertStringContainsString($this->invalidLinkText(), $content);
      $this->assertStringNotContainsString($this->confirmButton(), $content);
    }
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $this->statusOf($subscription));

    // Changing back, in another case, makes it valid again.
    $user->setEmail(mb_strtoupper($original_email))->save();
    $content = (string) $this->confirmPage($token)->getContent();
    $this->assertStringContainsString($this->confirmButton(), $content);

    // A resend after a change mails a link for the new address.
    $changed_email = "Changed+O'Neil" . $this->randomMachineName(8) . '@Example.com';
    $user->setEmail($changed_email)->save();
    $this->backdate($subscription, 60);
    $this->interceptedMails = [];
    $this->subscribe($user, $topic, SubscriptionInterface::SOURCE_PREFERENCES);
    $mails = $this->mailsTo($user);
    $this->assertCount(1, $mails);
    $new_token = $this->confirmToken($mails[0]['html']);
    $response = $this->confirmPage($new_token, 'POST');
    $this->assertStringContainsString($this->confirmedText($topic), (string) $response->getContent());
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $this->statusOf($subscription));
  }

  /**
   * Tests that a blocked user's confirmation link is refused.
   */
  public function testConfirmLinkOfBlockedUserRefused(): void {

    $user = $this->createAwkwardUser();
    $topic = $this->doubleOptInTopic;
    $subscription = $this->subscribe($user, $topic, SubscriptionInterface::SOURCE_PROFILE);
    $mails = $this->mailsTo($user);
    $this->assertCount(1, $mails);
    $token = $this->confirmToken($mails[0]['html']);

    $user->block()->save();
    foreach ([$this->confirmPage($token), $this->confirmPage($token, 'POST')] as $response) {
      $content = (string) $response->getContent();
      $this->assertSame(200, $response->getStatusCode());
      $this->assertStringContainsString($this->invalidLinkText(), $content);
      $this->assertStringNotContainsString($this->confirmButton(), $content);
    }
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $this->statusOf($subscription));
  }

  /**
   * Tests that a failed confirmation mail keeps the pending row.
   */
  public function testMailFailureKeepsPendingRow(): void {

    $user = $this->createAwkwardUser();
    $topic = $this->doubleOptInTopic;
    $this->failMails();

    $response = $this->createThroughApi($user, $topic);
    $subscription = $this->loadSubscription($user, $topic);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    $this->assertNotNull($subscription);
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $subscription->getStatus());

    // A later subscribe sends the mail again.
    $this->mailTransportDsn = 'null://smtp.lettermint.co';
    $this->backdate($subscription, 60);
    $this->interceptedMails = [];
    $this->subscribe($user, $topic, SubscriptionInterface::SOURCE_PROFILE);
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $this->statusOf($subscription));
    $this->assertCount(1, $this->mailsTo($user));
  }

  /**
   * Tests that the confirmation mail waits for the commit of the save.
   *
   * A subscribe in a transaction that is rolled back sends no mail; one in a
   * transaction that commits sends exactly one, once it commits.
   */
  public function testConfirmationMailAfterCommit(): void {

    $user = $this->createAwkwardUser();
    $topic = $this->doubleOptInTopic;
    $database = $this->container->get('database');

    $transaction = $database->startTransaction();
    $this->manager
      ->subscribe($user, $topic, SubscriptionInterface::SOURCE_PROFILE);
    $this->assertSame([], $this->mailsTo($user));
    $transaction->rollBack();
    unset($transaction);
    $this->assertNull($this->loadSubscription($user, $topic));
    $this->assertSame([], $this->mailsTo($user));

    $transaction = $database->startTransaction();
    $subscription = $this->subscribe($user, $topic, SubscriptionInterface::SOURCE_PROFILE);
    $this->assertSame([], $this->mailsTo($user));
    unset($transaction);
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $this->statusOf($subscription));
    $this->assertCount(1, $this->mailsTo($user));
  }

  /**
   * Tests that a topic without double opt-in subscribes at once.
   */
  public function testSubscribeWithoutDoubleOptIn(): void {

    $manager = $this->manager;
    $doi_topic = $this->doubleOptInTopic;
    $direct_topic = $this->directTopic;
    $this->useTeamToken('lm_team_test');
    $this->useResponses([]);

    $user = $this->createAwkwardUser();
    $subscription = $this->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PROFILE);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $subscription->getStatus());
    $this->assertNotNull($subscription->getConfirmedAt());
    $this->assertSame([], $this->mailsTo($user));
    $this->assertSame([], $this->history);
    $this->assertTrue($manager->isSubscribed($user, $direct_topic));
    $this->assertFalse($manager->isSubscribed($user, $doi_topic));
  }

  /**
   * Tests that other suppressions don't hold up a direct subscribe.
   *
   * Hard bounces, and unsubscribes and spam complaints on other routes need
   * no confirmation, and nothing of them is lifted.
   */
  public function testOtherSuppressionsKeepDirectSubscribe(): void {

    $direct_topic = $this->directTopic;
    $this->useTeamToken('lm_team_test');
    $this->useResponses([]);

    $user = $this->createAwkwardUser();
    $hard_bounce_id = $this->storeSuppression($user, 'team', NULL, 'hard_bounce');
    $other_route = $this->container->get('uuid')->generate();
    $other_route_id = $this->storeSuppression($user, 'route', $other_route, 'unsubscribe');
    $complaint_id = $this->storeSuppression($user, 'route', $other_route, 'spam_complaint');

    $subscription = $this->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PROFILE);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $subscription->getStatus());
    $this->assertSame([], $this->mailsTo($user));
    $this->assertSame([], $this->history);
    $this->assertTrue($this->hasSuppression($hard_bounce_id));
    $this->assertTrue($this->hasSuppression($other_route_id));
    $this->assertTrue($this->hasSuppression($complaint_id));
  }

  /**
   * Tests that a JSON:API create starts double opt-in like the manager.
   */
  public function testApiCreateStartsDoubleOptIn(): void {

    $doi_topic = $this->doubleOptInTopic;

    $user = $this->createAwkwardUser();
    $response = $this->createThroughApi($user, $doi_topic);
    $subscription = $this->loadSubscription($user, $doi_topic);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    $this->assertNotNull($subscription);
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $subscription->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_API, $subscription->getSource());
    $this->assertSame($doi_topic->getConsentVersion(), $subscription->getConsentVersion());
    $this->assertNull($subscription->getConfirmedAt());
    $mails = $this->mailsTo($user);
    $this->assertCount(1, $mails);
    $this->assertNotNull($this->confirmToken($mails[0]['html']));
    $document = Json::decode((string) $response->getContent());
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $document['data']['status']);
  }

  /**
   * Tests status changes through JSON:API PATCH.
   */
  public function testApiStatusChanges(): void {

    $manager = $this->manager;
    $doi_topic = $this->doubleOptInTopic;

    $user = $this->createAwkwardUser();
    $this->createThroughApi($user, $doi_topic);
    $subscription = $this->loadSubscription($user, $doi_topic);
    $this->assertNotNull($subscription);
    $this->assertCount(1, $this->mailsTo($user));

    // Sending "subscribed" for a pending row changes nothing and sends no
    // mail again, however often.
    $this->backdate($subscription, 60);
    $subscribed_at = $this->reload($subscription)->getSubscribedAt();
    $this->interceptedMails = [];
    foreach ([1, 2] as $attempt) {
      $response = $this->patchStatus($subscription, $user, SubscriptionInterface::STATUS_SUBSCRIBED);
      $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
      $document = Json::decode((string) $response->getContent());
      $this->assertSame(SubscriptionInterface::STATUS_PENDING, $document['data']['status'], (string) $attempt);
    }
    $stored = $this->reload($subscription);
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $stored->getStatus());
    $this->assertNull($stored->getConfirmedAt());
    $this->assertSame($subscribed_at, $stored->getSubscribedAt());
    $this->assertSame(SubscriptionInterface::SOURCE_API, $stored->getSource());
    $this->assertSame([], $this->mailsTo($user));

    // "pending" is set only by the manager.
    $response = $this->patchStatus($subscription, $user, SubscriptionInterface::STATUS_PENDING);
    $this->assertSame(200, $response->getStatusCode(), 'Unchanged status');
    $manager->confirm($this->reload($subscription));
    $response = $this->patchStatus($subscription, $user, SubscriptionInterface::STATUS_PENDING);
    $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $this->statusOf($subscription));

    // Unsubscribing sets the time and the source.
    $response = $this->patchStatus($subscription, $user, SubscriptionInterface::STATUS_UNSUBSCRIBED);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $stored = $this->reload($subscription);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $stored->getStatus());
    $this->assertNotNull($stored->getUnsubscribedAt());
    $this->assertSame(SubscriptionInterface::SOURCE_API, $stored->getSource());

    // Subscribing again starts double opt-in again.
    $this->interceptedMails = [];
    $response = $this->patchStatus($subscription, $user, SubscriptionInterface::STATUS_SUBSCRIBED);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $this->statusOf($subscription));
    $this->assertCount(1, $this->mailsTo($user));
  }

  /**
   * Tests unsubscribing from one topic and from all.
   */
  public function testUnsubscribe(): void {

    $manager = $this->manager;
    $doi_topic = $this->doubleOptInTopic;
    $direct_topic = $this->directTopic;

    $user = $this->createAwkwardUser();
    $other_user = $this->createAwkwardUser();
    $direct = $this->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PROFILE);
    $pending = $this->subscribe($user, $doi_topic, SubscriptionInterface::SOURCE_PROFILE);
    $other = $this->subscribe($other_user, $direct_topic, SubscriptionInterface::SOURCE_PROFILE);

    $manager->unsubscribe($user, $direct_topic, SubscriptionInterface::SOURCE_UNSUBSCRIBE);
    $stored = $this->reload($direct);
    $unsubscribed_at = $stored->getUnsubscribedAt();
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $stored->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_UNSUBSCRIBE, $stored->getSource());
    $this->assertNotNull($unsubscribed_at);
    $this->assertFalse($manager->isSubscribed($user, $direct_topic));

    // A repeated unsubscribe keeps the first source. Only a spam complaint
    // replaces it; SubscriptionWebhookTest covers that.
    $manager->unsubscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PREFERENCES);
    $stored = $this->reload($direct);
    $this->assertSame(SubscriptionInterface::SOURCE_UNSUBSCRIBE, $stored->getSource());
    $this->assertSame($unsubscribed_at, $stored->getUnsubscribedAt());

    // Without a row there is nothing to unsubscribe.
    $manager->unsubscribe($other_user, $doi_topic, SubscriptionInterface::SOURCE_PROFILE);
    $this->assertNull($this->loadSubscription($other_user, $doi_topic));

    $manager->unsubscribeAll($user, SubscriptionInterface::SOURCE_PREFERENCES);
    $stored = $this->reload($pending);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $stored->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_PREFERENCES, $stored->getSource());
    $stored = $this->reload($direct);
    $this->assertSame(SubscriptionInterface::SOURCE_UNSUBSCRIBE, $stored->getSource());
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $this->statusOf($other));
  }

  /**
   * Tests that an unsubscribe suppression is lifted only on confirmation.
   *
   * Without double opt-in on the topic, a route unsubscribe still makes the
   * subscribe pending, so that the address proves itself before the
   * suppression goes.
   */
  public function testSuppressionForcesDoubleOptIn(): void {

    $manager = $this->manager;
    $direct_topic = $this->directTopic;
    $route_id = $this->remoteRouteId;

    $user = $this->createAwkwardUser();
    $this->useTeamToken('lm_team_test');
    $this->useResponses([
      new HttpResponse(200, [], Json::encode(['success' => TRUE, 'status' => 'deleted', 'message' => 'Deleted'])),
    ]);

    $subscription = $this->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PROFILE);
    $manager->unsubscribe($user, $direct_topic, SubscriptionInterface::SOURCE_UNSUBSCRIBE);
    $unsubscribe_id = $this->storeSuppression($user, 'route', $route_id, 'unsubscribe');
    $hard_bounce_id = $this->storeSuppression($user, 'team', NULL, 'hard_bounce');
    $this->interceptedMails = [];

    $this->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PREFERENCES);
    $stored = $this->reload($subscription);
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $stored->getStatus());
    $this->assertNull($stored->getConfirmedAt());
    $mails = $this->mailsTo($user);
    $this->assertCount(1, $mails);
    $this->assertSame([], $this->history);
    $this->assertTrue($this->hasSuppression($unsubscribe_id));

    $response = $this->confirmPage($this->confirmToken($mails[0]['html']), 'POST');
    $this->assertStringContainsString($this->confirmedText($direct_topic), (string) $response->getContent());
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $this->statusOf($subscription));
    $this->assertCount(1, $this->history);
    $request = $this->history[0]['request'];
    $this->assertSame('DELETE', $request->getMethod());
    $path = $request->getUri()->getPath();
    $this->assertSame('/v1/suppressions/' . $unsubscribe_id, $path);
    $this->assertFalse($this->hasSuppression($unsubscribe_id));
    $this->assertTrue($this->hasSuppression($hard_bounce_id));
  }

  /**
   * Tests that a staff subscribe also waits for the confirmation.
   */
  public function testStaffSubscribeWithSuppressionIsPending(): void {

    $direct_topic = $this->directTopic;
    $route_id = $this->remoteRouteId;
    $this->useTeamToken('lm_team_test');
    $this->useResponses([]);

    $user = $this->createAwkwardUser();
    $suppression_id = $this->storeSuppression($user, 'route', $route_id, 'unsubscribe');
    $subscription = $this->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_STAFF);

    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $subscription->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_STAFF, $subscription->getSource());
    $this->assertCount(1, $this->mailsTo($user));
    $this->assertSame([], $this->history);
    $this->assertTrue($this->hasSuppression($suppression_id));
  }

  /**
   * Tests that a JSON:API PATCH can't skip the confirmation.
   */
  public function testApiResubscribeWithSuppressionIsPending(): void {

    $manager = $this->manager;
    $direct_topic = $this->directTopic;
    $route_id = $this->remoteRouteId;
    $this->useTeamToken('lm_team_test');
    $this->useResponses([]);

    $user = $this->createAwkwardUser();
    $subscription = $this->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PROFILE);
    $manager->unsubscribe($user, $direct_topic, SubscriptionInterface::SOURCE_UNSUBSCRIBE);
    $suppression_id = $this->storeSuppression($user, 'route', $route_id, 'unsubscribe');

    $response = $this->patchStatus($subscription, $user, SubscriptionInterface::STATUS_SUBSCRIBED);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $this->statusOf($subscription));
    $this->assertCount(1, $this->mailsTo($user));

    // A second "subscribed" keeps it pending and lifts nothing.
    $this->backdate($subscription, 60);
    $response = $this->patchStatus($subscription, $user, SubscriptionInterface::STATUS_SUBSCRIBED);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $this->statusOf($subscription));
    $this->assertSame([], $this->history);
    $this->assertTrue($this->hasSuppression($suppression_id));
  }

  /**
   * Tests that a confirmation without a team token still subscribes.
   */
  public function testConfirmWithoutTeamToken(): void {

    $manager = $this->manager;
    $direct_topic = $this->directTopic;
    $route_id = $this->remoteRouteId;

    $user = $this->createAwkwardUser();
    $this->useTeamToken(NULL);
    $this->captureLogs();

    $suppression_id = $this->storeSuppression($user, 'route', $route_id, 'unsubscribe');
    $subscription = $this->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PROFILE);
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $subscription->getStatus());
    $this->assertTrue($manager->confirm($subscription));

    $this->assertTrue($manager->isSubscribed($user, $direct_topic));
    $this->assertTrue($this->hasSuppression($suppression_id));
    $warnings = $this->loggedMessages(RfcLogLevel::WARNING);
    $this->assertCount(1, $warnings);
    $this->assertStringContainsString('no team token', $warnings[0]);
    $this->assertStringContainsString((string) $subscription->id(), $warnings[0]);
    $this->assertStringContainsString((string) $direct_topic->id(), $warnings[0]);
    $this->assertStringNotContainsStringIgnoringCase($user->getEmail(), $warnings[0]);
  }

  /**
   * Tests that without the route's Lettermint ID nothing is held or lifted.
   */
  public function testResubscribeWithUnmappedRoute(): void {

    $manager = $this->manager;
    $topic = $this->directTopic;
    $user = $this->createAwkwardUser();
    $this->useTeamToken('lm_team_test');
    $this->useResponses([]);
    $this->captureLogs();
    $this->container->get('state')->set(LettermintSync::ROUTE_IDS_STATE, []);

    $this->subscribe($user, $topic, SubscriptionInterface::SOURCE_PROFILE);
    $manager->unsubscribe($user, $topic, SubscriptionInterface::SOURCE_UNSUBSCRIBE);
    $route_id = $this->remoteRouteId;
    $suppression_id = $this->storeSuppression($user, 'route', $route_id, 'unsubscribe');
    $this->subscribe($user, $topic, SubscriptionInterface::SOURCE_PROFILE);

    $this->assertTrue($manager->isSubscribed($user, $topic));
    $this->assertSame([], $this->mailsTo($user));
    $this->assertSame([], $this->history);
    $this->assertTrue($this->hasSuppression($suppression_id));
    $warnings = $this->loggedMessages(RfcLogLevel::WARNING);
    $this->assertCount(1, $warnings);
    $this->assertStringContainsString('drush lettermint:sync', $warnings[0]);
    $this->assertStringContainsString('user ' . $user->id(), $warnings[0]);
    $this->assertStringContainsString((string) $topic->id(), $warnings[0]);
    $this->assertStringNotContainsStringIgnoringCase($user->getEmail(), $warnings[0]);
  }

  /**
   * Tests that a refused deletion is logged and the subscription stays.
   */
  public function testLiftFailureKeepsSubscription(): void {

    $manager = $this->manager;
    $direct_topic = $this->directTopic;
    $route_id = $this->remoteRouteId;

    $user = $this->createAwkwardUser();
    $this->useTeamToken('lm_team_test');
    $this->useResponses([
      new HttpResponse(403, [], Json::encode([
        'message' => 'Forbidden for ' . $user->getEmail(),
        'error' => ['code' => 'missing_ability'],
      ])),
    ]);
    $this->captureLogs();

    $suppression_id = $this->storeSuppression($user, 'route', $route_id, 'unsubscribe');
    $subscription = $this->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PROFILE);
    $manager->confirm($subscription);

    $this->assertTrue($manager->isSubscribed($user, $direct_topic));
    $this->assertTrue($this->hasSuppression($suppression_id));
    $errors = $this->loggedMessages(RfcLogLevel::ERROR);
    $this->assertCount(1, $errors);
    $this->assertStringContainsString('HTTP 403, error code missing_ability', $errors[0]);
    $this->assertStringNotContainsStringIgnoringCase($user->getEmail(), $errors[0]);
  }

  /**
   * Tests that a complaint suppression refuses a self-subscribe.
   *
   * The user's current address has a complaint suppression on the topic's
   * route. Only staff may subscribe the user, and only while the address
   * stays the same.
   */
  public function testSpamComplaintRefusesSelfSubscribe(): void {

    $manager = $this->manager;
    $direct_topic = $this->directTopic;
    $route_id = $this->remoteRouteId;
    $this->useTeamToken('lm_team_test');
    $this->useResponses([]);

    $user = $this->createAwkwardUser();
    $subscription = $this->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PROFILE);
    $manager->unsubscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PREFERENCES);
    $this->storeSuppression($user, 'route', $route_id, 'spam_complaint');
    $this->assertRefused($user, $direct_topic);
    $this->assertFalse($manager->canSubscribe($user, $direct_topic, SubscriptionInterface::SOURCE_API));

    // Through JSON:API it is a validation error, not a server error.
    $response = $this->patchStatus($subscription, $user, SubscriptionInterface::STATUS_SUBSCRIBED);
    $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
    $stored = $this->reload($subscription);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $stored->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_PREFERENCES, $stored->getSource());

    // Staff may, through JSON:API and through the manager.
    $staff = $this->createAwkwardUser(['administer lettermint subscriptions']);
    $response = $this->patchStatus($subscription, $staff, SubscriptionInterface::STATUS_SUBSCRIBED);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $stored = $this->reload($subscription);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $stored->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_STAFF, $stored->getSource());
    $manager->unsubscribe($user, $direct_topic, SubscriptionInterface::SOURCE_STAFF);
    $manager->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_STAFF);
    $this->assertTrue($manager->isSubscribed($user, $direct_topic));

    // After the user leaves again, they are still refused.
    $manager->unsubscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PREFERENCES);
    $this->assertRefused($user, $direct_topic);
    $this->assertSame([], $this->history);

    // An address without a complaint suppression may subscribe.
    $changed_email = "Changed+O'Neil" . $this->randomMachineName(8) . '@Example.com';
    $user->setEmail($changed_email)->save();
    $manager->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PREFERENCES);
    $this->assertTrue($manager->isSubscribed($user, $direct_topic));
  }

  /**
   * Tests that the source "spam_complaint" alone refuses nothing.
   *
   * Without a complaint suppression in the mirror, the row's source is only
   * a record.
   */
  public function testSpamComplaintSourceAloneAllowsSubscribe(): void {

    $manager = $this->manager;
    $direct_topic = $this->directTopic;
    $user = $this->createAwkwardUser();
    $subscription = $this->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PROFILE);
    $manager->unsubscribe($user, $direct_topic, SubscriptionInterface::SOURCE_SPAM_COMPLAINT);
    $source = $this->reload($subscription)->getSource();
    $this->assertSame(SubscriptionInterface::SOURCE_SPAM_COMPLAINT, $source);

    $manager->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PREFERENCES);
    $this->assertTrue($manager->isSubscribed($user, $direct_topic));
  }

  /**
   * Tests that a complaint without the route's Lettermint ID refuses nothing.
   *
   * Lettermint still suppresses the sends to the address.
   */
  public function testSpamComplaintWithUnmappedRoute(): void {

    $direct_topic = $this->directTopic;
    $user = $this->createAwkwardUser();
    $this->storeSuppression($user, 'route', $this->remoteRouteId, 'spam_complaint');
    $this->container->get('state')->set(LettermintSync::ROUTE_IDS_STATE, []);

    $this->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PROFILE);
    $this->assertTrue($this->manager->isSubscribed($user, $direct_topic));
  }

  /**
   * Tests that the topic's subscribe access is checked.
   *
   * Topic access is narrowed through hook_lettermint_topic_access(), which
   * needs a module; the default access already refuses an anonymous account.
   */
  public function testTopicAccessRefusesSubscribe(): void {
    $manager = $this->manager;
    $direct_topic = $this->directTopic;
    $this->expectException(SubscriptionRefusedException::class);
    $manager->subscribe(new AnonymousUserSession(), $direct_topic, SubscriptionInterface::SOURCE_API);
  }

  /**
   * Tests the reminder after 3 days and the end when the last link expired.
   *
   * The jobs run at a time ten years ago, and the rows of the test are
   * backdated relative to it, so that no real row of the site qualifies.
   * SubscriptionHousekeepingHooksTest covers the cron schedule.
   */
  public function testHousekeeping(): void {

    $manager = $this->manager;
    $doi_topic = $this->doubleOptInTopic;
    $direct_topic = $this->directTopic;

    $request_time = $this->container->get('datetime.time')->getRequestTime();
    $now = $request_time - 10 * 365 * 86400;
    $names = ['remind', 'blocked', 'fresh', 'reminded', 'expire', 'resubscribed', 'subscribed', 'unsubscribed'];
    $users = [];
    foreach ($names as $name) {
      $users[$name] = $this->createAwkwardUser();
    }
    $remind = $this->subscribe($users['remind'], $doi_topic, SubscriptionInterface::SOURCE_PROFILE);
    $blocked = $this->subscribe($users['blocked'], $doi_topic, SubscriptionInterface::SOURCE_PROFILE);
    $fresh = $this->subscribe($users['fresh'], $doi_topic, SubscriptionInterface::SOURCE_PROFILE);
    $reminded = $this->subscribe($users['reminded'], $doi_topic, SubscriptionInterface::SOURCE_PROFILE);
    $expire = $this->subscribe($users['expire'], $doi_topic, SubscriptionInterface::SOURCE_PROFILE);
    $subscribed = $this->subscribe($users['subscribed'], $direct_topic, SubscriptionInterface::SOURCE_PROFILE);
    $unsubscribed = $this->subscribe($users['unsubscribed'], $direct_topic, SubscriptionInterface::SOURCE_PROFILE);
    $manager->unsubscribe($users['unsubscribed'], $direct_topic, SubscriptionInterface::SOURCE_PROFILE);
    $users['blocked']->block()->save();

    // A subscribe again after an unsubscribe that was never confirmed.
    $resubscribed = $this->subscribe($users['resubscribed'], $doi_topic, SubscriptionInterface::SOURCE_PROFILE);
    $manager->confirm($resubscribed);
    $manager->unsubscribe($users['resubscribed'], $doi_topic, SubscriptionInterface::SOURCE_UNSUBSCRIBE);
    $this->subscribe($users['resubscribed'], $doi_topic, SubscriptionInterface::SOURCE_PREFERENCES);
    $before = $this->reload($resubscribed);
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $before->getStatus());
    $this->assertNotNull($before->getUnsubscribedAt());

    $this->backdate($remind, SubscriptionManager::REMIND_AFTER + 60, $now);
    $this->backdate($blocked, SubscriptionManager::REMIND_AFTER + 60, $now);
    $this->backdate($fresh, SubscriptionManager::REMIND_AFTER - 3600, $now);
    // Reminded late: the reminder's link is still valid.
    $link_valid = $now - ConsentTokens::CONFIRMATION_LIFETIME + 3600;
    $link_expired = $now - ConsentTokens::CONFIRMATION_LIFETIME - 60;
    $this->backdate($reminded, SubscriptionManager::END_AFTER + 60, $now, $link_valid);
    $this->backdate($expire, SubscriptionManager::END_AFTER - 3600, $now, $link_expired);
    $this->backdate($resubscribed, SubscriptionManager::END_AFTER - 3600, $now, $link_expired);
    $this->backdate($subscribed, SubscriptionManager::END_AFTER + 60, $now);
    $this->backdate($unsubscribed, SubscriptionManager::END_AFTER + 60, $now);
    $this->interceptedMails = [];

    $this->assertSame(1, $manager->remindPending($now));
    $mails = $this->mailsTo($users['remind']);
    $this->assertCount(1, $mails);
    $this->assertSame('lettermint_campaign.subscription.reminder', $mails[0]['tag']);
    $this->assertSame('Erinnerung: Bitte bestätige Deine Anmeldung: ' . $doi_topic->label(), $mails[0]['subject']);
    $this->assertNotNull($this->confirmToken($mails[0]['html']));
    foreach (['blocked', 'fresh', 'reminded', 'expire', 'resubscribed', 'subscribed', 'unsubscribed'] as $name) {
      $this->assertSame([], $this->mailsTo($users[$name]), $name);
    }
    $this->assertSame($now, $this->reload($remind)->getRemindedAt());
    $this->assertNull($this->reload($blocked)->getRemindedAt());
    $this->assertNull($this->reload($fresh)->getRemindedAt());

    // One reminder only, also when the job runs again.
    $this->interceptedMails = [];
    $this->assertSame(0, $manager->remindPending($now));
    $this->assertSame([], $this->mailsTo($users['remind']));

    // A first subscribe is deleted, also without a reminder after
    // END_AFTER; a subscribe again goes back to unsubscribed and keeps
    // the earlier unsubscribe time, with the source "expired".
    $this->backdate($blocked, SubscriptionManager::END_AFTER + 60, $now);
    $this->assertSame(3, $manager->endPending($now));
    $this->assertNull(Subscription::load($expire->id()));
    $this->assertNull(Subscription::load($blocked->id()));
    $after = $this->reload($resubscribed);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $after->getStatus());
    $this->assertSame($before->getUnsubscribedAt(), $after->getUnsubscribedAt());
    $this->assertSame(SubscriptionInterface::SOURCE_EXPIRED, $after->getSource());
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $this->statusOf($remind));
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $this->statusOf($fresh));
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $this->statusOf($reminded));
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $this->statusOf($subscribed));
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $this->statusOf($unsubscribed));
  }

  /**
   * Tests that the confirmation links use the base URL of the subscribe.
   *
   * The cron reminder has no request of the site. A later subscribe without
   * one, as from Drush, keeps the stored base URL.
   */
  public function testConfirmationBaseUrl(): void {

    $manager = $this->manager;
    $base_url = 'https://mail.example.test:8443/sub';
    $user = $this->createAwkwardUser();
    $topic = $this->doubleOptInTopic;
    $request_stack = $this->container->get('request_stack');
    $request_context = $this->container->get('router.request_context');
    $site_request = Request::create($base_url . '/', 'GET', [], [], [], [
      'SCRIPT_NAME' => '/sub/index.php',
      'SCRIPT_FILENAME' => 'index.php',
    ]);
    $request_stack->push($site_request);
    $request_context->fromRequest($site_request);
    try {
      $subscription = $this->subscribe($user, $topic, SubscriptionInterface::SOURCE_PROFILE);
    }
    finally {
      $request_stack->pop();
      $request_context->fromRequest($request_stack->getCurrentRequest());
    }
    $this->assertSame($base_url, $this->reload($subscription)->getBaseUrl());
    $confirm_prefix = 'href="' . $base_url . '/lettermint/confirm/';
    $mails = $this->mailsTo($user);
    $this->assertCount(1, $mails);
    $this->assertStringContainsString($confirm_prefix, $mails[0]['html']);

    $request_time = $this->container->get('datetime.time')->getRequestTime();
    $now = $request_time - 10 * 365 * 86400;
    $this->backdate($subscription, SubscriptionManager::REMIND_AFTER + 60, $now);
    $this->interceptedMails = [];
    $this->assertSame(1, $manager->remindPending($now));
    $mails = $this->mailsTo($user);
    $this->assertCount(1, $mails);
    $this->assertStringContainsString($confirm_prefix, $mails[0]['html']);
    $process_host = $request_stack->getCurrentRequest()?->getHost();
    $this->assertSame($process_host, $request_context->getHost());

    $manager->unsubscribe($user, $topic, SubscriptionInterface::SOURCE_PROFILE);
    $request_stack->push(Request::create('http://default/'));
    try {
      $manager->subscribe($user, $topic, SubscriptionInterface::SOURCE_PROFILE);
    }
    finally {
      $request_stack->pop();
    }
    $this->assertSame($base_url, $this->reload($subscription)->getBaseUrl());
  }

  /**
   * Tests that a subscribe from the registration waits without a mail.
   *
   * The site proves the address with its own mail, also on a topic without
   * double opt-in.
   */
  public function testRegistrationIsPendingWithoutMail(): void {
    $user = $this->createAwkwardUser();
    $topics = [$this->doubleOptInTopic, $this->directTopic];
    foreach ($topics as $topic) {
      $subscription = $this->subscribe($user, $topic, SubscriptionInterface::SOURCE_REGISTRATION);
      $this->assertSame(SubscriptionInterface::STATUS_PENDING, $subscription->getStatus(), (string) $topic->id());
      $this->assertNull($subscription->getConfirmedAt());
    }
    $this->assertSame([], $this->mailsTo($user));
  }

  /**
   * Tests that the cron reminder is in the recipient's language.
   *
   * The process runs in the site's default language. The topic label comes
   * from the recipient's config translation and the confirmation link has the
   * recipient's language.
   */
  public function testReminderInRecipientLanguage(): void {

    $language_manager = $this->container->get('language_manager');
    if (!$language_manager instanceof ConfigurableLanguageManagerInterface) {
      $this->markTestSkipped('The site has no language module.');
    }
    $english = $language_manager->getLanguage('en');
    $default_langcode = $language_manager->getDefaultLanguage()->getId();
    if ($english === NULL || $default_langcode === 'en') {
      $this->markTestSkipped('The site has no English language besides its default.');
    }
    $topic = $this->doubleOptInTopic;
    $english_label = "O'Neil & English topic " . $this->randomMachineName(8);
    // Deleting the topic in tearDown() deletes its translation too.
    $language_manager
      ->getLanguageConfigOverride('en', $topic->getConfigDependencyName())
      ->set('label', $english_label)
      ->save();

    $request_time = $this->container->get('datetime.time')->getRequestTime();
    $now = $request_time - 10 * 365 * 86400;
    $user = $this->createAwkwardUser();
    $user->set('preferred_langcode', 'en')->save();
    $subscription = $this->subscribe($user, $topic, SubscriptionInterface::SOURCE_PROFILE);
    $this->backdate($subscription, SubscriptionManager::REMIND_AFTER + 60, $now);
    $this->interceptedMails = [];

    $this->assertSame(1, $this->manager->remindPending($now));
    $mails = $this->mailsTo($user);
    $this->assertCount(1, $mails);
    $this->assertStringContainsString($english_label, $mails[0]['subject']);
    $default_label = (string) $topic->label();
    $this->assertStringNotContainsString($default_label, $mails[0]['subject']);
    $confirm_url = Url::fromRoute('lettermint_campaign.confirm', ['token' => 'TOKEN'], [
      'absolute' => TRUE,
      'language' => $english,
    ]);
    $confirm_prefix = str_replace('TOKEN', '', $confirm_url->toString());
    $this->assertStringContainsString('href="' . $confirm_prefix, $mails[0]['html']);

    // Core's mail manager switches no language; the core mailer does.
    $mail_manager = $this->createMock(MailManagerInterface::class);
    $has_english_label = $this->callback(
      static fn (array $params) => $params['topic'] === $english_label,
    );
    $to = $user->getEmail();
    $mail_manager->expects($this->once())
      ->method('mail')
      ->with('lettermint_campaign', 'subscription.reminder', $to, 'en', $has_english_label)
      ->willReturn(['result' => TRUE]);
    $core_mailer = new ConfirmationMailer(
      $this->container->get('entity_type.manager'),
      $mail_manager,
      $this->container->get('lettermint.mail_render_context'),
    );
    $sent = $core_mailer
      ->sendConfirmation($user, $topic, 'https://example.org/confirm', TRUE);
    $this->assertTrue($sent);
  }

  /**
   * Tests that housekeeping reminds no registration but still ends it.
   *
   * Like testHousekeeping(), the jobs run at a time ten years ago.
   */
  public function testRegistrationHousekeeping(): void {

    $manager = $this->manager;
    $doi_topic = $this->doubleOptInTopic;
    $request_time = $this->container->get('datetime.time')->getRequestTime();
    $now = $request_time - 10 * 365 * 86400;

    $registered_user = $this->createAwkwardUser();
    $profile_user = $this->createAwkwardUser();
    $registered = $this->subscribe($registered_user, $doi_topic, SubscriptionInterface::SOURCE_REGISTRATION);
    $profile = $this->subscribe($profile_user, $doi_topic, SubscriptionInterface::SOURCE_PROFILE);
    $this->backdate($registered, SubscriptionManager::REMIND_AFTER + 60, $now);
    $this->backdate($profile, SubscriptionManager::REMIND_AFTER + 60, $now);
    $this->interceptedMails = [];

    $this->assertSame(1, $manager->remindPending($now));
    $this->assertSame([], $this->mailsTo($registered_user));
    $this->assertCount(1, $this->mailsTo($profile_user));
    $this->assertNull($this->reload($registered)->getRemindedAt());

    $this->backdate($registered, SubscriptionManager::END_AFTER + 60, $now);
    // The registration link still works while the user never logged in.
    $this->assertSame(0, $manager->endPending($now));
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $this->statusOf($registered));

    $registered_user->setLastAccessTime($now)->save();
    $this->assertSame(1, $manager->endPending($now));
    $this->assertNull(Subscription::load($registered->id()));
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $this->statusOf($profile));
  }

  /**
   * Tests that a reminder that fails doesn't block the later ones.
   *
   * The host of the first subscription's base URL is no longer trusted.
   */
  public function testFailedReminderBlocksNoOther(): void {

    $this->captureLogs();
    $request_time = $this->container->get('datetime.time')->getRequestTime();
    $now = $request_time - 10 * 365 * 86400;
    $source = SubscriptionInterface::SOURCE_PROFILE;
    $failing_user = $this->createAwkwardUser();
    $user = $this->createAwkwardUser();
    $failing = $this->subscribe($failing_user, $this->doubleOptInTopic, $source);
    $subscription = $this->subscribe($user, $this->doubleOptInTopic, $source);
    $this->backdate($failing, SubscriptionManager::REMIND_AFTER + 60, $now);
    $this->backdate($subscription, SubscriptionManager::REMIND_AFTER + 60, $now);
    $this->container
      ->get('database')
      ->update('lettermint_subscription')
      ->fields(['base_url' => 'https://untrusted.example.test'])
      ->condition('id', $failing->id())
      ->execute();
    $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_subscription')
      ->resetCache([$failing->id()]);
    $this->interceptedMails = [];

    $trusted_hosts = Request::getTrustedHosts();
    Request::setTrustedHosts(['^(?!untrusted\\.).+$']);
    try {
      // The failed one counts, or a full batch would look like the last.
      $this->assertSame(2, $this->manager->remindPending($now));
    }
    finally {
      Request::setTrustedHosts(array_map(static fn (string $pattern) => substr($pattern, 1, -2), $trusted_hosts));
    }

    $this->assertSame([], $this->mailsTo($failing_user));
    $this->assertNull($this->reload($failing)->getRemindedAt());
    $this->assertCount(1, $this->mailsTo($user));
    $this->assertSame($now, $this->reload($subscription)->getRemindedAt());
    $errors = implode("\n", $this->loggedMessages(RfcLogLevel::ERROR));
    $this->assertStringContainsString('Reminding the subscription ' . $failing->id() . ' failed', $errors);
    $this->assertStringNotContainsStringIgnoringCase((string) $failing_user->getEmail(), $errors);
  }

  /**
   * Tests that the site's address check confirms the registration.
   */
  public function testConfirmRegistration(): void {

    $manager = $this->manager;
    $route_id = $this->remoteRouteId;
    $this->useTeamToken('lm_team_test');
    $this->useResponses([
      new HttpResponse(200, [], Json::encode(['success' => TRUE, 'status' => 'deleted', 'message' => 'Deleted'])),
    ]);

    $user = $this->createAwkwardUser();
    $suppression_id = $this->storeSuppression($user, 'route', $route_id, 'unsubscribe');
    $registered = $this->subscribe($user, $this->directTopic, SubscriptionInterface::SOURCE_REGISTRATION);
    $profile = $this->subscribe($user, $this->doubleOptInTopic, SubscriptionInterface::SOURCE_PROFILE);
    $this->assertSame([], $this->history);

    $this->assertSame(1, $manager->confirmRegistration($user));
    $stored = $this->reload($registered);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $stored->getStatus());
    $this->assertNotNull($stored->getConfirmedAt());
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $this->statusOf($profile));
    $this->assertCount(1, $this->history);
    $path = $this->history[0]['request']->getUri()->getPath();
    $this->assertSame('/v1/suppressions/' . $suppression_id, $path);
    $this->assertFalse($this->hasSuppression($suppression_id));

    // Nothing is left to confirm.
    $this->assertSame(0, $manager->confirmRegistration($user));
  }

  /**
   * Tests that an import records the consent once, without a mail.
   */
  public function testImport(): void {

    $manager = $this->manager;
    $doi_topic = $this->doubleOptInTopic;
    $direct_topic = $this->directTopic;
    $this->useTeamToken('lm_team_test');
    $this->useResponses([]);

    $user = $this->createAwkwardUser();
    $suppression_id = $this->storeSuppression($user, 'route', $this->remoteRouteId, 'unsubscribe');
    $subscribed_at = 1500000000;
    $subscription = $manager->import($user, $doi_topic, SubscriptionInterface::SOURCE_MIGRATION, $subscribed_at, NULL);
    $this->assertNotNull($subscription);
    $this->markEntityForCleanup($subscription);
    $stored = $this->reload($subscription);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $stored->getStatus());
    $this->assertSame($subscribed_at, $stored->getSubscribedAt());
    $this->assertNull($stored->getConfirmedAt());
    $this->assertSame($doi_topic->getConsentVersion(), $stored->getConsentVersion());
    $this->assertSame(SubscriptionInterface::SOURCE_MIGRATION, $stored->getSource());
    $this->assertSame([], $this->mailsTo($user));
    $this->assertSame([], $this->history);
    $this->assertTrue($this->hasSuppression($suppression_id));

    // A second import changes nothing.
    $this->assertNull($manager->import($user, $doi_topic, SubscriptionInterface::SOURCE_MIGRATION, 1600000000, 1600000000));
    $again = $this->reload($subscription);
    $this->assertSame($subscribed_at, $again->getSubscribedAt());
    $this->assertNull($again->getConfirmedAt());

    // An unsubscribe stays.
    $this->subscribe($user, $direct_topic, SubscriptionInterface::SOURCE_STAFF);
    $manager->unsubscribe($user, $direct_topic, SubscriptionInterface::SOURCE_PREFERENCES);
    $this->assertNull($manager->import($user, $direct_topic, SubscriptionInterface::SOURCE_MIGRATION, $subscribed_at, $subscribed_at));
    $this->assertFalse($manager->isSubscribed($user, $direct_topic));
  }

  /**
   * Tests subscribing to every offered topic.
   *
   * The site may hold topics of its own; the assertions keep to the test's.
   */
  public function testSubscribeAll(): void {

    $manager = $this->manager;
    $doi_topic = $this->doubleOptInTopic;
    $direct_topic = $this->directTopic;
    $doi_id = (string) $doi_topic->id();
    $direct_id = (string) $direct_topic->id();

    $user = $this->createAwkwardUser();
    $subscriptions = $this->subscribeAll($user);
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $subscriptions[$doi_id]->getStatus());
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $subscriptions[$direct_id]->getStatus());
    $this->assertCount(1, $this->mailsAbout($user, $doi_topic));

    // A pending topic gets no second mail; a refused one is left out.
    $other_user = $this->createAwkwardUser();
    $pending = $this->subscribe($other_user, $doi_topic, SubscriptionInterface::SOURCE_PREFERENCES);
    $this->backdate($pending, 60);
    $subscribed_at = $this->reload($pending)->getSubscribedAt();
    $this->storeSuppression($other_user, 'route', $this->remoteRouteId, 'spam_complaint');
    $this->interceptedMails = [];
    $subscriptions = $this->subscribeAll($other_user);
    $this->assertSame((int) $pending->id(), (int) $subscriptions[$doi_id]->id());
    $stored = $this->reload($pending);
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $stored->getStatus());
    $this->assertSame($subscribed_at, $stored->getSubscribedAt());
    $this->assertSame([], $this->mailsAbout($other_user, $doi_topic));
    $this->assertArrayNotHasKey($direct_id, $subscriptions);
    $this->assertFalse($manager->isSubscribed($other_user, $direct_topic));
    $this->assertNull($this->loadSubscription($other_user, $direct_topic));
  }

  /**
   * Asserts that the manager refuses a self-subscribe of the user.
   */
  protected function assertRefused(UserInterface $user, TopicInterface $topic): void {
    try {
      $this->manager
        ->subscribe($user, $topic, SubscriptionInterface::SOURCE_PREFERENCES);
      $this->fail('The subscribe was not refused.');
    }
    catch (SubscriptionRefusedException) {
      $this->assertFalse($this->manager->isSubscribed($user, $topic));
    }
  }

  /**
   * Creates a topic on the test route.
   */
  protected function createTopic(string $id, bool $double_opt_in): TopicInterface {
    $topic = Topic::create([
      'id' => $id,
      'label' => 'Test topic ' . $id,
      'route' => $this->broadcastRoute->id(),
      'from_name' => 'Test',
      'from_address' => 'test@example.org',
      'double_opt_in' => $double_opt_in,
    ]);
    $topic->save();
    return $topic;
  }

  /**
   * Creates a user with an awkward address and the password "password".
   *
   * @param string[] $permissions
   *   The permissions of the user.
   */
  protected function createAwkwardUser(array $permissions = []): UserInterface {
    $user = $this->createUser($permissions, NULL, FALSE, [
      'mail' => "O'Neil+Test" . $this->randomMachineName(8) . '@Example.com',
      'pass' => 'password',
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
   * Subscribes to all offered topics and marks the rows for cleanup.
   *
   * The rows on the site's own topics are marked too.
   *
   * @return array<string, \Drupal\lettermint_campaign\Entity\SubscriptionInterface>
   *   The subscriptions by topic ID.
   */
  protected function subscribeAll(UserInterface $user): array {
    $subscriptions = $this->manager
      ->subscribeAll($user, SubscriptionInterface::SOURCE_PREFERENCES);
    foreach ($subscriptions as $subscription) {
      $this->markEntityForCleanup($subscription);
    }
    return $subscriptions;
  }

  /**
   * Moves the subscribe time of a row into the past, as time went by.
   */
  protected function backdate(SubscriptionInterface $subscription, int $seconds, ?int $now = NULL, ?int $reminded_at = NULL): void {
    $now ??= $this->container->get('datetime.time')->getCurrentTime();
    $this->reload($subscription)
      ->setSubscribedAt($now - $seconds)
      ->setRemindedAt($reminded_at)
      ->markSavedByManager()
      ->save();
  }

  /**
   * Loads the stored row of a subscription.
   */
  protected function reload(SubscriptionInterface $subscription): SubscriptionInterface {
    $stored = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_subscription')
      ->loadUnchanged($subscription->id());
    $this->assertInstanceOf(SubscriptionInterface::class, $stored);
    return $stored;
  }

  /**
   * Gets the stored status of a subscription.
   */
  protected function statusOf(SubscriptionInterface $subscription): string {
    return $this->reload($subscription)->getStatus();
  }

  /**
   * Loads the row of a user and topic, and marks it for cleanup.
   */
  protected function loadSubscription(UserInterface $user, TopicInterface $topic): ?SubscriptionInterface {
    $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_subscription')
      ->resetCache();
    $subscription = Subscription::loadByUserAndTopic((int) $user->id(), $topic->id());
    if ($subscription !== NULL) {
      $this->markEntityForCleanup($subscription);
    }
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
   * Gets the intercepted mails to a user about a topic.
   *
   * @return array<int, array<string, mixed>>
   *   The mails whose subject names the topic.
   */
  protected function mailsAbout(UserInterface $user, TopicInterface $topic): array {
    $label = (string) $topic->label();
    $mails = array_filter($this->mailsTo($user), static fn ($mail) => str_contains($mail['subject'], $label));
    return array_values($mails);
  }

  /**
   * Gets the token of the confirmation link in a mail body.
   */
  protected function confirmToken(string $html): ?string {
    if (!preg_match('#https?://[^"]+/lettermint/confirm/([0-9]+\.[0-9]+\.[A-Za-z0-9_-]{43})"#', $html, $matches)) {
      return NULL;
    }
    return $matches[1];
  }

  /**
   * Opens the confirm page anonymously, with blocker mode off.
   *
   * A POST submits the confirm form, as its button does.
   */
  protected function confirmPage(?string $token, string $method = 'GET'): Response {

    $this->assertNotNull($token);
    $parameters = [];
    if ($method === 'POST') {
      $parameters = [
        'form_id' => 'lettermint_campaign_confirm_subscription',
        'op' => $this->confirmButton(),
      ];
    }
    $request = Request::create('/lettermint/confirm/' . $token, $method, $parameters);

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
   * Creates a subscription through JSON:API with the status "subscribed".
   */
  protected function createThroughApi(UserInterface $user, TopicInterface $topic): Response {
    $body = [
      'data' => [
        'type' => 'lettermint_subscription--lettermint_subscription',
        'attributes' => ['status' => SubscriptionInterface::STATUS_SUBSCRIBED],
        'relationships' => [
          'topic' => [
            'data' => [
              'type' => 'lettermint_topic--lettermint_topic',
              'id' => $topic->uuid(),
            ],
          ],
        ],
      ],
    ];
    return $this->request('POST', static::COLLECTION, $user, $body);
  }

  /**
   * Changes the status of a row through JSON:API.
   */
  protected function patchStatus(SubscriptionInterface $subscription, AccountInterface $account, string $status): Response {
    $body = [
      'data' => [
        'type' => 'lettermint_subscription--lettermint_subscription',
        'id' => $subscription->uuid(),
        'attributes' => ['status' => $status],
      ],
    ];
    $path = static::COLLECTION . '/' . $subscription->uuid();
    return $this->request('PATCH', $path, $account, $body);
  }

  /**
   * Sends an authenticated JSON:API request.
   *
   * @param string $method
   *   The HTTP method.
   * @param string $path
   *   The path with its query.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account the request authenticates as.
   * @param array<string, mixed>|null $body
   *   The document to send.
   */
  protected function request(string $method, string $path, AccountInterface $account, ?array $body = NULL): Response {
    $content = $body === NULL ? NULL : Json::encode($body);
    $request = Request::create($path, $method, content: $content);
    $request->headers->set('Accept', 'application/vnd.api+json');
    $request->headers->set('Content-Type', 'application/vnd.api+json');
    $this->authenticateRequest($request, $account);
    return $this->doRequest($request);
  }

  /**
   * Sets the team token, or removes it with NULL, and no sending token.
   */
  protected function useTeamToken(?string $team_token): void {
    $this->settingsBefore ??= Settings::getAll();
    $settings = $this->settingsBefore;
    $lettermint = is_array($settings['lettermint'] ?? NULL) ? $settings['lettermint'] : [];
    $lettermint['sending_token'] = NULL;
    $lettermint['team_token'] = $team_token;
    new Settings(['lettermint' => $lettermint] + $settings);
  }

  /**
   * Lets the client factory answer with the given responses only.
   *
   * @param \GuzzleHttp\Psr7\Response[] $responses
   *   The responses of the Lettermint API; any further request fails.
   */
  protected function useResponses(array $responses): void {
    $handler_stack = HandlerStack::create(new MockHandler($responses));
    $handler_stack->push(Middleware::history($this->history));
    $this->container
      ->get('lettermint.client_factory')
      ->useHttpClient(new Client(['handler' => $handler_stack]));
  }

  /**
   * Stores a suppression of the user's address in the mirror.
   */
  protected function storeSuppression(UserInterface $user, string $scope, ?string $route_id, string $reason): string {
    $suppression_id = 'sup-test-' . strtolower($this->randomMachineName(12));
    $this->suppressionIds[] = $suppression_id;
    $this->container
      ->get('lettermint.suppression_mirror')
      ->upsert([
        'id' => $suppression_id,
        'type' => 'email',
        'value' => $user->getEmail(),
        'scope' => $scope,
        'route_id' => $route_id,
        'applies_to' => 'broadcast',
        'reason' => $reason,
        'created_at' => '2026-12-01T10:00:00Z',
      ]);
    return $suppression_id;
  }

  /**
   * Checks whether the mirror holds a suppression.
   */
  protected function hasSuppression(string $suppression_id): bool {
    $count = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_suppression')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('suppression_id', $suppression_id)
      ->count()
      ->execute();
    return $count > 0;
  }

  /**
   * Records every entry logged to the lettermint channel.
   */
  protected function captureLogs(): void {

    $record = function (array $record): void {
      $this->logRecords[] = $record;
    };

    $this->container
      ->get('logger.channel.lettermint')
      ->addLogger(new class($record) implements LoggerInterface {

        use RfcLoggerTrait;

        public function __construct(
          protected \Closure $record,
        ) {}

        /**
         * Records the log entry.
         */
        public function log($level, string|\Stringable $message, array $context = []): void {
          ($this->record)(['level' => $level, 'message' => (string) $message, 'context' => $context]);
        }

      });
  }

  /**
   * Gets the logged messages of a level with their placeholders filled in.
   *
   * @return string[]
   *   The messages.
   */
  protected function loggedMessages(int $level): array {
    $messages = [];
    foreach ($this->logRecords as $record) {
      if ($record['level'] === $level) {
        $placeholders = array_filter($record['context'], static fn ($key) => str_starts_with($key, '@'), ARRAY_FILTER_USE_KEY);
        $messages[] = strtr($record['message'], $placeholders);
      }
    }
    return $messages;
  }

  /**
   * Returns the label of the confirm button in the site's language.
   */
  protected function confirmButton(): string {
    return (string) $this->t('Confirm subscription');
  }

  /**
   * Returns the message of a confirmed subscription to a topic.
   *
   * @param \Drupal\lettermint_campaign\Entity\TopicInterface $topic
   *   The topic.
   * @param bool $already
   *   Whether the subscription was confirmed before.
   */
  protected function confirmedText(TopicInterface $topic, bool $already = FALSE): string {
    $args = ['%topic' => $topic->label()];
    if ($already) {
      return (string) $this->t('Your subscription to %topic is already confirmed.', $args);
    }
    return (string) $this->t('Your subscription to %topic is confirmed.', $args);
  }

  /**
   * Returns the message of an invalid link in the site's language.
   */
  protected function invalidLinkText(): string {
    return (string) $this->t('This link is no longer valid.');
  }

}
