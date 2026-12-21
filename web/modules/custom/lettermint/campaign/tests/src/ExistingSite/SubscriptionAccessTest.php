<?php

namespace Drupal\Tests\lettermint_campaign\ExistingSite;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint_campaign\Entity\Subscription;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\Topic;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\Tests\youvo\Traits\MailInterceptTrait;
use Drupal\Tests\youvo\Traits\RequestTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests who reaches which subscriptions, also through JSON:API.
 */
#[Group('lettermint_campaign')]
class SubscriptionAccessTest extends ExistingSiteBase {

  use MailInterceptTrait;
  use RequestTrait;

  /**
   * The path of the subscription collection.
   */
  const string COLLECTION = '/api/lettermint_subscription/lettermint_subscription';

  /**
   * The broadcast route of the topic.
   */
  protected LettermintRoute $broadcastRoute;

  /**
   * The topic.
   */
  protected TopicInterface $topic;

  /**
   * The owner of the first subscription.
   */
  protected UserInterface $userA;

  /**
   * The owner of the second subscription.
   */
  protected UserInterface $userB;

  /**
   * A staff member who administers subscriptions.
   */
  protected UserInterface $staff;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {

    parent::setUp();
    $this->interceptMails();

    $suffix = strtolower($this->randomMachineName(8));
    $this->broadcastRoute = LettermintRoute::create([
      'id' => 'test-subscription-bc-' . $suffix,
      'label' => 'Test subscription broadcast',
      'route_type' => LettermintRoute::ROUTE_TYPE_BROADCAST,
    ]);
    $this->broadcastRoute->save();
    $this->topic = Topic::create([
      'id' => 'test_subscription_' . $suffix,
      'label' => 'Test subscription topic',
      'route' => $this->broadcastRoute->id(),
      'from_name' => 'Test',
      'from_address' => 'test@example.org',
      'double_opt_in' => FALSE,
    ]);
    $this->topic->save();

    $this->userA = $this->createAwkwardUser();
    $this->userB = $this->createAwkwardUser();
    $this->staff = $this->createAwkwardUser(['administer lettermint subscriptions']);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {

    // A topic with subscriptions can't be deleted, so the rows go first.
    $topic_ids = [$this->topic->id()];
    $subscription_storage = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_subscription');
    $subscription_ids = $subscription_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('topic', $topic_ids, 'IN')
      ->execute();
    $subscriptions = $subscription_storage->loadMultiple($subscription_ids);
    $subscription_storage->delete($subscriptions);

    $this->topic->delete();
    $this->broadcastRoute->delete();
    parent::tearDown();
  }

  /**
   * Tests that users reach only their own subscriptions.
   */
  public function testOwnSubscriptionsOnly(): void {

    $subscription_a = $this->createSubscription($this->userA);
    $subscription_b = $this->createSubscription($this->userB);

    $this->assertTrue($subscription_a->access('view', $this->userA));
    $this->assertTrue($subscription_a->access('update', $this->userA));
    $this->assertFalse($subscription_b->access('view', $this->userA));
    $this->assertFalse($subscription_b->access('update', $this->userA));
    foreach ([$subscription_a, $subscription_b] as $subscription) {
      $this->assertTrue($subscription->access('view', $this->staff));
      $this->assertTrue($subscription->access('update', $this->staff));
      $this->assertTrue($subscription->access('delete', $this->staff));
      $this->assertFalse($subscription->access('delete', $this->userA));
      $this->assertFalse($subscription->access('delete', $this->userB));
    }

    // The collection lists the own row, and neither lists nor counts the
    // other user's row.
    $response = $this->request('GET', static::COLLECTION, $this->userA);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $document = Json::decode((string) $response->getContent());
    $uuids = array_column($document['data'], 'id');
    $this->assertContains($subscription_a->uuid(), $uuids);
    $this->assertNotContains($subscription_b->uuid(), $uuids);
    $this->assertStringNotContainsString($subscription_b->uuid(), (string) $response->getContent());

    // Lists are limited in the query, so other rows can't push the own row
    // off the first page.
    $account_switcher = $this->container->get('account_switcher');
    $account_switcher->switchTo($this->userA);
    $ids = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_subscription')
      ->getQuery()
      ->accessCheck(TRUE)
      ->condition('topic', $this->topic->id())
      ->execute();
    $this->assertEquals([$subscription_a->id()], array_values($ids));
    // Also when the query's own conditions are OR'ed.
    $ids = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_subscription')
      ->getQuery('OR')
      ->accessCheck(TRUE)
      ->condition('topic', $this->topic->id())
      ->condition('user', $this->userB->id())
      ->execute();
    $this->assertEquals([$subscription_a->id()], array_values($ids));
    // Also a query of all revisions, which starts from the revision table.
    $ids = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_subscription')
      ->getQuery()
      ->accessCheck(TRUE)
      ->allRevisions()
      ->condition('status', $subscription_a->getStatus())
      ->execute();
    $account_switcher->switchBack();
    $this->assertEquals([$subscription_a->getRevisionId() => $subscription_a->id()], $ids);

    // An empty list varies by user too, or the page cache would show it to
    // other users with the same permissions.
    $response = $this->request('GET', static::COLLECTION, $this->createAwkwardUser());
    $this->assertInstanceOf(CacheableResponseInterface::class, $response);
    $cache_contexts = $response->getCacheableMetadata()->getCacheContexts();
    $this->assertContains('user', $cache_contexts);

    $path = static::COLLECTION . '/' . $subscription_b->uuid();
    $status = $this->request('GET', $path, $this->userA)->getStatusCode();
    $this->assertContains($status, [403, 404]);
    $response = $this->request('GET', $path . '/user', $this->userA);
    $this->assertSame(403, $response->getStatusCode());
    $response = $this->request('GET', $path, $this->staff);
    $this->assertSame(200, $response->getStatusCode());

    // Staff list every row.
    $path = static::COLLECTION . '?' . $this->topicFilter();
    $response = $this->request('GET', $path, $this->staff);
    $uuids = array_column(Json::decode((string) $response->getContent())['data'], 'id');
    $this->assertContains($subscription_a->uuid(), $uuids);
    $this->assertContains($subscription_b->uuid(), $uuids);
  }

  /**
   * Tests that users write only the topic of a new row and the status.
   */
  public function testUserCannotWriteConsentFields(): void {

    $subscription = $this->createSubscription($this->userA);
    $new_subscription = Subscription::create([
      'user' => $this->userA->id(),
      'topic' => $this->topic->id(),
    ]);
    $consent_fields = [
      'subscribed_at',
      'confirmed_at',
      'unsubscribed_at',
      'reminded_at',
      'consent_version',
      'source',
    ];

    // Only the subscription manager writes the consent fields, with access
    // checks off; nobody writes them through field access, staff included.
    $owner = $this->userA;
    $staff = $this->staff;
    foreach ($consent_fields as $field_name) {
      $items = $subscription->get($field_name);
      $new_items = $new_subscription->get($field_name);
      $this->assertFalse($items->access('edit', $owner), $field_name);
      $this->assertFalse($new_items->access('edit', $owner), $field_name);
      $this->assertFalse($items->access('edit', $staff), $field_name);
      $this->assertFalse($new_items->access('edit', $staff), $field_name);
      $this->assertTrue($items->access('view', $owner), $field_name);
    }

    // The owner sets the topic of a new row and the status. Staff also set
    // the user of a new row.
    $status_items = $subscription->get('status');
    $this->assertTrue($status_items->access('edit', $owner));
    $this->assertTrue($status_items->access('edit', $staff));
    foreach (['user', 'topic'] as $field_name) {
      $items = $subscription->get($field_name);
      $new_items = $new_subscription->get($field_name);
      $this->assertFalse($items->access('edit', $owner), $field_name);
      $this->assertFalse($items->access('edit', $staff), $field_name);
      $this->assertTrue($new_items->access('edit', $staff), $field_name);
    }
    $this->assertFalse($new_subscription->get('user')->access('edit', $owner));
    $this->assertTrue($new_subscription->get('topic')->access('edit', $owner));

    // A PATCH of the source is refused and leaves it unchanged.
    $body = [
      'data' => [
        'type' => 'lettermint_subscription--lettermint_subscription',
        'id' => $subscription->uuid(),
        'attributes' => ['source' => SubscriptionInterface::SOURCE_STAFF],
      ],
    ];
    $path = static::COLLECTION . '/' . $subscription->uuid();
    $response = $this->request('PATCH', $path, $this->userA, $body);
    $this->assertSame(403, $response->getStatusCode());
    $stored = Subscription::load($subscription->id());
    $this->assertSame(SubscriptionInterface::SOURCE_PROFILE, $stored->getSource());

    // A backdated confirmation by staff is refused as well.
    $body['data']['attributes'] = ['confirmed_at' => '2020-01-01T00:00:00+00:00'];
    $response = $this->request('PATCH', $path, $this->staff, $body);
    $this->assertSame(403, $response->getStatusCode());
    $stored = Subscription::load($subscription->id());
    $this->assertSame($subscription->getConfirmedAt(), $stored->getConfirmedAt());
  }

  /**
   * Tests that a POST creates a row for the current user only.
   */
  public function testApiCreateForOwnUserOnly(): void {

    $uid_a = (int) $this->userA->id();
    $uid_b = (int) $this->userB->id();
    $topic_id = $this->topic->id();
    $topic_relationship = [
      'data' => [
        'type' => 'lettermint_topic--lettermint_topic',
        'id' => $this->topic->uuid(),
      ],
    ];
    $body = [
      'data' => [
        'type' => 'lettermint_subscription--lettermint_subscription',
        'attributes' => ['status' => SubscriptionInterface::STATUS_SUBSCRIBED],
        'relationships' => ['topic' => $topic_relationship],
      ],
    ];

    // Naming another user is refused.
    $body_for_b = $body;
    $body_for_b['data']['relationships']['user'] = [
      'data' => ['type' => 'user--user', 'id' => $this->userB->uuid()],
    ];
    $response = $this->request('POST', static::COLLECTION, $this->userA, $body_for_b);
    $this->assertSame(403, $response->getStatusCode());
    $this->assertNull(Subscription::loadByUserAndTopic($uid_b, $topic_id));

    $response = $this->request('POST', static::COLLECTION, $this->userA, $body);
    $created = Subscription::loadByUserAndTopic($uid_a, $topic_id);
    if ($created) {
      $this->markEntityForCleanup($created);
    }
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    $this->assertNotNull($created);
    $this->assertSame($uid_a, $created->getUserId());

    // A second row for the same pair is a validation error, not a 500.
    $response = $this->request('POST', static::COLLECTION, $this->userA, $body);
    $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
  }

  /**
   * Tests that a user and topic have at most one row.
   */
  public function testUniquePair(): void {

    $this->createSubscription($this->userA);
    $duplicate = Subscription::create([
      'user' => $this->userA->id(),
      'topic' => $this->topic->id(),
      'status' => SubscriptionInterface::STATUS_UNSUBSCRIBED,
    ]);

    $violations = $duplicate->validate();
    $this->assertCount(1, $violations);

    $this->expectException(\Exception::class);
    $duplicate->save();
  }

  /**
   * Tests that filters don't reveal the rows of other users.
   */
  public function testFiltersRevealNoOtherRows(): void {

    $subscription_a = $this->createSubscription($this->userA);
    $subscription_b = $this->createSubscription($this->userB);
    $filters = [
      'filter[user.id]=' . $this->userB->uuid(),
      'filter[user.meta.drupal_internal__target_id]=' . $this->userB->id(),
      'filter[user.mail]=' . rawurlencode($this->userB->getEmail()),
      $this->topicFilter(),
      'filter[status]=' . SubscriptionInterface::STATUS_SUBSCRIBED,
    ];

    foreach ($filters as $filter) {
      $response = $this->request('GET', static::COLLECTION . '?' . $filter, $this->userA);
      $this->assertContains($response->getStatusCode(), [200, 403], $filter);
      $this->assertStringNotContainsString($subscription_b->uuid(), (string) $response->getContent(), $filter);
    }

    // The own rows stay filterable.
    $path = static::COLLECTION . '?' . $this->topicFilter();
    $response = $this->request('GET', $path, $this->userA);
    $uuids = array_column(Json::decode((string) $response->getContent())['data'], 'id');
    $this->assertSame([$subscription_a->uuid()], $uuids);
  }

  /**
   * Tests that deleting a user deletes their subscriptions.
   */
  public function testUserDeletionDeletesSubscriptions(): void {

    $user = $this->createAwkwardUser();
    $subscription = $this->createSubscription($user);
    $other_subscription = $this->createSubscription($this->userA);

    $user->delete();

    $this->assertNull(Subscription::load($subscription->id()));
    $this->assertNotNull(Subscription::load($other_subscription->id()));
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
   * Creates a subscribed row of the user to the topic.
   *
   * Only the subscription manager writes the consent fields; a direct save
   * would be routed through it with the source "api".
   */
  protected function createSubscription(UserInterface $user): SubscriptionInterface {
    $subscription = $this->container
      ->get('lettermint_campaign.subscription_manager')
      ->subscribe($user, $this->topic, SubscriptionInterface::SOURCE_PROFILE);
    $this->markEntityForCleanup($subscription);
    return $subscription;
  }

  /**
   * Gets the query string that filters by the topic.
   *
   * JSON:API can't filter on the fields of a config entity, so this filters
   * on the ID in the reference.
   */
  protected function topicFilter(): string {
    $topic_id = $this->topic->id();
    return 'filter[topic.meta.drupal_internal__target_id]=' . $topic_id;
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

}
