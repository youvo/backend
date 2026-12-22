<?php

namespace Drupal\Tests\lettermint_campaign\ExistingSite;

use Drupal\lettermint\Entity\LettermintEventInterface;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint\Entity\LettermintRouteInterface;
use Drupal\lettermint\Service\LettermintSync;
use Drupal\lettermint_campaign\Entity\Subscription;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\Topic;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Exception\SubscriptionRefusedException;
use Drupal\lettermint_campaign\Service\SubscriptionManager;
use Drupal\Tests\lettermint\Traits\LettermintWebhookTrait;
use Drupal\Tests\youvo\Traits\MailInterceptTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests that Lettermint's unsubscribes and spam complaints reach topics.
 */
#[Group('lettermint_campaign')]
class SubscriptionWebhookTest extends ExistingSiteBase {

  use LettermintWebhookTrait;
  use MailInterceptTrait;

  /**
   * The broadcast route of topics A and A2.
   */
  protected LettermintRouteInterface $routeA;

  /**
   * The broadcast route of topic B.
   */
  protected LettermintRouteInterface $routeB;

  /**
   * A transactional route.
   */
  protected LettermintRouteInterface $transactionalRoute;

  /**
   * A topic on route A without double opt-in.
   */
  protected TopicInterface $topicA;

  /**
   * A second topic on route A, with double opt-in.
   */
  protected TopicInterface $topicA2;

  /**
   * A topic on route B without double opt-in.
   */
  protected TopicInterface $topicB;

  /**
   * The subscription manager.
   */
  protected SubscriptionManager $manager;

  /**
   * The Lettermint ID of route A, as the sync maps it.
   */
  protected string $remoteRouteIdA;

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
   * Creates the routes and topics.
   */
  protected function setUp(): void {

    parent::setUp();
    $this->interceptMails();

    $suffix = strtolower($this->randomMachineName(8));
    $this->routeA = $this->createRoute('test-webhook-a-' . $suffix, LettermintRouteInterface::ROUTE_TYPE_BROADCAST);
    $this->routeB = $this->createRoute('test-webhook-b-' . $suffix, LettermintRouteInterface::ROUTE_TYPE_BROADCAST);
    $this->transactionalRoute = $this->createRoute('test-webhook-tx-' . $suffix, LettermintRouteInterface::ROUTE_TYPE_TRANSACTIONAL);
    $this->topicA = $this->createTopic('test_webhook_a_' . $suffix, $this->routeA, FALSE);
    $this->topicA2 = $this->createTopic('test_webhook_a2_' . $suffix, $this->routeA, TRUE);
    $this->topicB = $this->createTopic('test_webhook_b_' . $suffix, $this->routeB, FALSE);

    $this->manager = $this->container
      ->get('lettermint_campaign.subscription_manager');

    // The sync maps the slug of route A to its Lettermint ID.
    $state = $this->container->get('state');
    $this->routeIdsBefore = $state->get(LettermintSync::ROUTE_IDS_STATE);
    $this->remoteRouteIdA = $this->container->get('uuid')->generate();
    $route_ids = $this->routeIdsBefore ?? [];
    $route_ids[$this->routeA->id()] = $this->remoteRouteIdA;
    $state->set(LettermintSync::ROUTE_IDS_STATE, $route_ids);
  }

  /**
   * Restores the state and deletes the suppressions, topics and routes.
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
    $topic_ids = [
      $this->topicA->id(),
      $this->topicA2->id(),
      $this->topicB->id(),
    ];
    $subscription_storage = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_subscription');
    $subscription_ids = $subscription_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('topic', $topic_ids, 'IN')
      ->execute();
    $subscriptions = $subscription_storage->loadMultiple($subscription_ids);
    $subscription_storage->delete($subscriptions);

    $this->topicA->delete();
    $this->topicA2->delete();
    $this->topicB->delete();
    $this->routeA->delete();
    $this->routeB->delete();
    $this->transactionalRoute->delete();
    parent::tearDown();
  }

  /**
   * Tests that an unsubscribe ends the topic of the message's route only.
   */
  public function testUnsubscribeOnTopicRoute(): void {

    $user = $this->createAwkwardUser();
    $subscription_a = $this->subscribe($user, $this->topicA);
    $subscription_b = $this->subscribe($user, $this->topicB);
    $message = $this->createMessage($this->routeA, $user);

    $this->process('message.unsubscribed', $message->uuid(), (string) $user->getEmail());

    $stored_a = $this->reload($subscription_a);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $stored_a->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_UNSUBSCRIBE, $stored_a->getSource());
    $this->assertNotNull($stored_a->getUnsubscribedAt());
    $stored_b = $this->reload($subscription_b);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $stored_b->getStatus());
  }

  /**
   * Tests that every topic of the route ends, a pending one too.
   */
  public function testUnsubscribeEveryTopicOfRoute(): void {

    $user = $this->createAwkwardUser();
    $subscription_a = $this->subscribe($user, $this->topicA);
    $subscription_a2 = $this->subscribe($user, $this->topicA2);
    $status_a2 = $this->reload($subscription_a2)->getStatus();
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $status_a2);
    $message = $this->createMessage($this->routeA, $user);

    $this->process('message.unsubscribed', $message->uuid(), (string) $user->getEmail());

    foreach ([$subscription_a, $subscription_a2] as $subscription) {
      $stored = $this->reload($subscription);
      $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $stored->getStatus());
      $this->assertSame(SubscriptionInterface::SOURCE_UNSUBSCRIBE, $stored->getSource());
    }
  }

  /**
   * Tests the unsubscribe of a message without user and address.
   *
   * After day 30 the message no longer names its recipient. The user is the
   * one whose current address is the event's recipient, whatever the case.
   */
  public function testUnsubscribeAfterAnonymization(): void {

    $user = $this->createAwkwardUser();
    $other = $this->createAwkwardUser();
    $subscription = $this->subscribe($user, $this->topicA);
    $other_subscription = $this->subscribe($other, $this->topicA);
    $message = $this->createMessage($this->routeA, NULL);
    $this->assertNull($message->getUserId());
    $this->assertNull($message->getEmail());

    $recipient = mb_strtolower((string) $user->getEmail());
    $this->assertNotSame($user->getEmail(), $recipient);
    $this->process('message.unsubscribed', $message->uuid(), $recipient);

    $stored = $this->reload($subscription);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $stored->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_UNSUBSCRIBE, $stored->getSource());
    $other_status = $this->reload($other_subscription)->getStatus();
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $other_status);
  }

  /**
   * Tests that a spam complaint always leaves the source spam_complaint.
   *
   * Also on a row that was unsubscribed another way and where there was no
   * row, as a record of the complaint. The complaint suppression that
   * Lettermint adds, not the record, refuses a later self-subscribe.
   */
  public function testSpamComplaint(): void {

    $subscribed = $this->createAwkwardUser();
    $subscription = $this->subscribe($subscribed, $this->topicA);

    $unsubscribed = $this->createAwkwardUser();
    $earlier = $this->subscribe($unsubscribed, $this->topicA);
    $this->manager
      ->unsubscribe($unsubscribed, $this->topicA, SubscriptionInterface::SOURCE_PREFERENCES);
    $unsubscribed_at = time() - 3600;
    $this->reload($earlier)
      ->setUnsubscribedAt($unsubscribed_at)
      ->markSavedByManager()
      ->save();

    $without_row = $this->createAwkwardUser();

    foreach ([$subscribed, $unsubscribed, $without_row] as $user) {
      $message = $this->createMessage($this->routeA, $user);
      $this->process('message.spam_complaint', $message->uuid(), (string) $user->getEmail());
    }

    $stored = $this->reload($subscription);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $stored->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_SPAM_COMPLAINT, $stored->getSource());

    $stored = $this->reload($earlier);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $stored->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_SPAM_COMPLAINT, $stored->getSource());
    $this->assertSame($unsubscribed_at, $stored->getUnsubscribedAt());

    $created = $this->loadSubscription($without_row, $this->topicA);
    $this->assertInstanceOf(SubscriptionInterface::class, $created);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $created->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_SPAM_COMPLAINT, $created->getSource());
    $this->assertNotNull($created->getUnsubscribedAt());
    // The second topic of the route got its row too.
    $created_a2 = $this->loadSubscription($without_row, $this->topicA2);
    $this->assertInstanceOf(SubscriptionInterface::class, $created_a2);
    $this->assertSame(SubscriptionInterface::SOURCE_SPAM_COMPLAINT, $created_a2->getSource());

    // Lettermint's suppression webhook mirrors the complaint suppression.
    foreach ([$subscribed, $unsubscribed, $without_row] as $user) {
      $this->storeComplaintSuppression($user);
    }
    foreach ([$subscribed, $unsubscribed, $without_row] as $user) {
      $refused = FALSE;
      try {
        $this->manager
          ->subscribe($user, $this->topicA, SubscriptionInterface::SOURCE_PREFERENCES);
      }
      catch (SubscriptionRefusedException) {
        $refused = TRUE;
      }
      $this->assertTrue($refused);
    }
  }

  /**
   * Tests that an unsubscribe without a broadcast message changes nothing.
   */
  public function testTransactionalAndUnknownMessagesIgnored(): void {

    $user = $this->createAwkwardUser();
    $subscription = $this->subscribe($user, $this->topicA);

    // A transactional message on the topic's route, to test the type alone.
    $transactional = $this->createMessage($this->routeA, $user, 'transactional');
    $this->process('message.unsubscribed', $transactional->uuid(), (string) $user->getEmail());
    $this->process('message.spam_complaint', $transactional->uuid(), (string) $user->getEmail());

    $unknown_uuid = $this->container->get('uuid')->generate();
    $this->process('message.unsubscribed', $unknown_uuid, (string) $user->getEmail());
    $this->process('message.spam_complaint', $unknown_uuid, (string) $user->getEmail());

    $stored = $this->reload($subscription);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $stored->getStatus());
    $this->assertNull($this->loadSubscription($user, $this->topicA2));
  }

  /**
   * Tests that an unsubscribe or complaint of a test message changes nothing.
   *
   * A test goes to the sender or a check recipient, so its address can belong
   * to any user, and the link was clicked while checking the mail.
   */
  public function testTestMessagesIgnored(): void {

    $user = $this->createAwkwardUser();
    $subscription = $this->subscribe($user, $this->topicA);
    $test_message = $this->createMessage($this->routeA, $user);
    $test_message->set('test', TRUE)->save();
    // After day 30 the user is found by the address alone.
    $anonymized_test_message = $this->createMessage($this->routeA, NULL);
    $anonymized_test_message->set('test', TRUE)->save();

    foreach ([$test_message, $anonymized_test_message] as $message) {
      $this->process('message.unsubscribed', $message->uuid(), (string) $user->getEmail());
      $this->process('message.spam_complaint', $message->uuid(), (string) $user->getEmail());
    }

    $stored = $this->reload($subscription);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $stored->getStatus());
    $this->assertNull($this->loadSubscription($user, $this->topicA2));
  }

  /**
   * Tests that a repeated unsubscribe keeps the first source and time.
   */
  public function testRepeatedUnsubscribeKeepsFirst(): void {

    $user = $this->createAwkwardUser();
    $subscription = $this->subscribe($user, $this->topicA);
    $message = $this->createMessage($this->routeA, $user);

    $this->process('message.unsubscribed', $message->uuid(), (string) $user->getEmail());
    $unsubscribed_at = time() - 3600;
    $this->reload($subscription)
      ->setUnsubscribedAt($unsubscribed_at)
      ->markSavedByManager()
      ->save();
    $this->process('message.unsubscribed', $message->uuid(), (string) $user->getEmail());

    $stored = $this->reload($subscription);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $stored->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_UNSUBSCRIBE, $stored->getSource());
    $this->assertSame($unsubscribed_at, $stored->getUnsubscribedAt());
  }

  /**
   * Tests that the module declares the webhook events it requires.
   */
  public function testRequiredEvents(): void {
    $required = $this->container
      ->get('lettermint.webhook_config')
      ->requiredEvents();
    $this->assertContains('lettermint_campaign', $required['message.unsubscribed'] ?? []);
    $this->assertContains('lettermint_campaign', $required['message.spam_complaint'] ?? []);
  }

  /**
   * Creates a route.
   */
  protected function createRoute(string $id, string $route_type): LettermintRouteInterface {
    $route = LettermintRoute::create([
      'id' => $id,
      'label' => 'Test webhook ' . $route_type,
      'route_type' => $route_type,
      'default' => FALSE,
    ]);
    $route->save();
    return $route;
  }

  /**
   * Creates a topic on a route.
   */
  protected function createTopic(string $id, LettermintRouteInterface $route, bool $double_opt_in): TopicInterface {
    $topic = Topic::create([
      'id' => $id,
      'label' => 'Test topic ' . $id,
      'route' => $route->id(),
      'from_name' => 'Test',
      'from_address' => 'test@example.org',
      'double_opt_in' => $double_opt_in,
    ]);
    $topic->save();
    return $topic;
  }

  /**
   * Creates a user with an awkward, mixed-case address.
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
  protected function subscribe(UserInterface $user, TopicInterface $topic): SubscriptionInterface {
    $subscription = $this->manager
      ->subscribe($user, $topic, SubscriptionInterface::SOURCE_PROFILE);
    $this->markEntityForCleanup($subscription);
    return $subscription;
  }

  /**
   * Creates an accepted message; without a user as after day 30.
   */
  protected function createMessage(LettermintRouteInterface $route, ?UserInterface $user, string $message_type = LettermintRouteInterface::ROUTE_TYPE_BROADCAST): LettermintMessageInterface {
    $message = LettermintMessage::create([
      'message_type' => $message_type,
      'route' => $route->id(),
      'user' => $user?->id(),
      'email' => $user?->getEmail(),
    ]);
    $message->markAccepted('lm-' . $this->randomMachineName(), time());
    $message->save();
    $this->markEntityForCleanup($message);
    return $message;
  }

  /**
   * Stores and processes a webhook event of a message.
   *
   * Every call has its own envelope ID, as a repeated delivery by
   * Lettermint of another event would.
   */
  protected function process(string $type, string $message_uuid, string $recipient): void {
    $envelope = $this->envelope($type, [
      'message_id' => 'lm-' . $this->randomMachineName(),
      'recipient' => $recipient,
      'metadata' => ['message' => $message_uuid],
    ]);
    $stored_event = $this->container
      ->get('lettermint.event_store')
      ->storeOnce($envelope);
    $this->assertInstanceOf(LettermintEventInterface::class, $stored_event);
    $this->markEntityForCleanup($stored_event);
    $this->container->get('lettermint.event_processor')->process($stored_event);
  }

  /**
   * Stores a complaint suppression of the user's address on route A.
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
        'route_id' => $this->remoteRouteIdA,
        'applies_to' => 'broadcast',
        'reason' => 'spam_complaint',
        'created_at' => '2026-12-01T10:00:00Z',
      ]);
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

}
