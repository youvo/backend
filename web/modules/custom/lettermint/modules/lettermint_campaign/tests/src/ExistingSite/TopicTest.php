<?php

namespace Drupal\Tests\lettermint_campaign\ExistingSite;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint_campaign\Entity\Campaign;
use Drupal\lettermint_campaign\Entity\Subscription;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\Topic;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the topic config entity.
 */
#[Group('lettermint_campaign')]
class TopicTest extends ExistingSiteBase {

  use StringTranslationTrait;

  /**
   * The suffix that makes the IDs of this test unique.
   */
  protected string $suffix;

  /**
   * The broadcast route.
   */
  protected LettermintRoute $broadcastRoute;

  /**
   * The transactional route.
   */
  protected LettermintRoute $transactionalRoute;

  /**
   * The topics created by the test.
   *
   * @var \Drupal\lettermint_campaign\Entity\TopicInterface[]
   */
  protected array $topics = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->suffix = strtolower($this->randomMachineName(8));
    $this->broadcastRoute = LettermintRoute::create([
      'id' => 'test-topic-bc-' . $this->suffix,
      'label' => 'Test topic broadcast',
      'route_type' => LettermintRoute::ROUTE_TYPE_BROADCAST,
    ]);
    $this->broadcastRoute->save();
    $this->transactionalRoute = LettermintRoute::create([
      'id' => 'test-topic-tx-' . $this->suffix,
      'label' => 'Test topic transactional',
      'route_type' => LettermintRoute::ROUTE_TYPE_TRANSACTIONAL,
    ]);
    $this->transactionalRoute->save();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {

    // A topic with campaigns or subscriptions can't be deleted, so those go
    // first.
    $topic_ids = [];
    foreach ($this->topics as $topic) {
      $topic_ids[] = $topic->id();
    }
    if ($topic_ids !== []) {
      $entity_type_manager = $this->container->get('entity_type.manager');
      foreach (['lettermint_campaign', 'lettermint_subscription'] as $entity_type_id) {
        $storage = $entity_type_manager->getStorage($entity_type_id);
        $ids = $storage->getQuery()
          ->accessCheck(FALSE)
          ->condition('topic', $topic_ids, 'IN')
          ->execute();
        $storage->delete($storage->loadMultiple($ids));
      }
    }
    foreach ($this->topics as $topic) {
      if (Topic::load($topic->id()) !== NULL) {
        $topic->delete();
      }
    }
    if (LettermintRoute::load($this->broadcastRoute->id()) !== NULL) {
      $this->broadcastRoute->delete();
    }
    $this->transactionalRoute->delete();

    parent::tearDown();
  }

  /**
   * Tests the consent version.
   */
  public function testConsentVersion(): void {

    $topic = $this->createTopic(['consent_text' => 'I agree.']);
    $this->assertSame(1, $topic->getConsentVersion());
    $this->assertTrue($topic->needsDoubleOptIn());

    $topic->set('label', 'Renamed')->save();
    $topic = Topic::load($topic->id());
    $this->assertSame(1, $topic->getConsentVersion());

    $topic->set('consent_text', 'I agree to more.')->save();
    $this->assertSame(2, Topic::load($topic->id())->getConsentVersion());

    // A config import brings the version of its text along.
    $topic = Topic::load($topic->id());
    $topic->setSyncing(TRUE)
      ->set('consent_text', 'I agree to everything.')
      ->set('consent_version', 5)
      ->save();
    $this->assertSame(5, Topic::load($topic->id())->getConsentVersion());

    // A lower or equal version may already stand for another text.
    $topic = Topic::load($topic->id());
    $topic->setSyncing(TRUE)
      ->set('consent_text', 'I agree to something else.')
      ->set('consent_version', 2)
      ->save();
    $this->assertSame(6, Topic::load($topic->id())->getConsentVersion());
    $topic = Topic::load($topic->id());
    $topic->setSyncing(TRUE)->set('consent_version', 2)->save();
    $this->assertSame(6, Topic::load($topic->id())->getConsentVersion());
  }

  /**
   * Tests that a topic needs an existing broadcast route and a valid ID.
   */
  public function testInvalidTopicsThrow(): void {
    $transactional = ['route' => $this->transactionalRoute->id()];
    $missing = ['route' => 'test-topic-missing-' . $this->suffix];
    $invalid_id = ['id' => 'Not Valid-' . $this->suffix];
    foreach ([$transactional, $missing, $invalid_id] as $values) {
      try {
        $this->createTopic($values);
        $this->fail('The topic was saved.');
      }
      catch (\InvalidArgumentException) {
        $this->addToAssertionCount(1);
      }
    }
  }

  /**
   * Tests the sender string.
   */
  public function testGetFrom(): void {

    $topic = $this->createTopic([
      'from_name' => 'O\'Neil "News"',
      'from_address' => 'news@example.org',
    ]);
    $this->assertSame('"O\'Neil \\"News\\"" <news@example.org>', $topic->getFrom());

    $topic = $this->createTopic(['from_name' => '', 'from_address' => 'news@example.org']);
    $this->assertSame('news@example.org', $topic->getFrom());
  }

  /**
   * Tests who may view, subscribe to and edit a topic.
   */
  public function testAccess(): void {

    $topic = $this->createTopic();
    $user = $this->createUser();
    $admin = $this->createUser(['administer lettermint topics']);
    $anonymous = new AnonymousUserSession();

    foreach (['view', 'subscribe'] as $operation) {
      $this->assertTrue($topic->access($operation, $user), $operation);
      $this->assertFalse($topic->access($operation, $anonymous), $operation);
    }
    $this->assertFalse($topic->access('update', $user));
    $this->assertFalse($topic->access('delete', $user));
    $this->assertTrue($topic->access('update', $admin));
    $this->assertTrue($topic->access('delete', $admin));
  }

  /**
   * Tests that a topic with subscriptions can't be deleted.
   *
   * The rows stay as proof of consent, also an unsubscribed one.
   */
  public function testTopicWithSubscriptionsNotDeleted(): void {

    $topic = $this->createTopic();
    $this->createUnsubscribedRow($topic);
    $this->assertTrue($topic->hasSubscriptions());

    try {
      $topic->delete();
      $this->fail('The topic was deleted.');
    }
    catch (EntityStorageException) {
      $this->addToAssertionCount(1);
    }
    $this->assertNotNull(Topic::load($topic->id()));

    // The delete form explains it and has no delete button.
    // A site's form alter may still add attributes to the missing button.
    $form = $this->deleteForm($topic);
    $this->assertNotSame('submit', $form['actions']['submit']['#type'] ?? NULL);
    $html = (string) $this->container
      ->get('renderer')
      ->renderInIsolation($form);
    $explanation = $this->t('%topic has subscriptions, which stay as proof of consent. A topic with subscriptions cannot be deleted.', [
      '%topic' => $topic->label(),
    ]);
    $this->assertStringContainsString((string) $explanation, $html);
  }

  /**
   * Tests that a topic with campaigns can't be deleted.
   *
   * A campaign is a record, and its route and sender come from the topic.
   */
  public function testTopicWithCampaignsNotDeleted(): void {

    $topic = $this->createTopic();
    $campaign = Campaign::create([
      'label' => 'Test campaign',
      'topic' => $topic->id(),
    ]);
    $campaign->cancel()->save();
    $this->markEntityForCleanup($campaign);
    $this->assertFalse($topic->hasSubscriptions());
    $this->assertTrue($topic->hasCampaigns());

    try {
      $topic->delete();
      $this->fail('The topic was deleted.');
    }
    catch (EntityStorageException) {
      $this->addToAssertionCount(1);
    }
    $this->assertNotNull(Topic::load($topic->id()));

    $form = $this->deleteForm($topic);
    $this->assertNotSame('submit', $form['actions']['submit']['#type'] ?? NULL);
    $html = (string) $this->container
      ->get('renderer')
      ->renderInIsolation($form);
    $explanation = $this->t('%topic has campaigns, which stay as records. A topic with campaigns cannot be deleted.', [
      '%topic' => $topic->label(),
    ]);
    $this->assertStringContainsString((string) $explanation, $html);
  }

  /**
   * Tests that a topic without subscriptions can be deleted.
   */
  public function testTopicWithoutSubscriptionsDeleted(): void {

    $topic = $this->createTopic();
    $this->assertFalse($topic->hasSubscriptions());
    $this->assertFalse($topic->hasCampaigns());
    $form = $this->deleteForm($topic);
    $this->assertSame('submit', $form['actions']['submit']['#type'] ?? NULL);

    $topic->delete();
    $this->assertNull(Topic::load($topic->id()));
  }

  /**
   * Tests that deleting a route never removes a topic with subscriptions.
   *
   * Core deletes the topics of a route as its dependents, so the topic's
   * refusal stops the route's deletion.
   */
  public function testRouteOfTopicWithSubscriptionsNotDeleted(): void {

    $topic = $this->createTopic();
    $this->createUnsubscribedRow($topic);

    try {
      $this->broadcastRoute->delete();
      $this->fail('The route was deleted.');
    }
    catch (EntityStorageException) {
      $this->addToAssertionCount(1);
    }
    $this->assertNotNull(LettermintRoute::load($this->broadcastRoute->id()));
    $this->assertNotNull(Topic::load($topic->id()));
  }

  /**
   * Creates an unsubscribed row of a new user for a topic.
   */
  protected function createUnsubscribedRow(TopicInterface $topic): SubscriptionInterface {
    $subscription = Subscription::create([
      'user' => $this->createUser()->id(),
      'topic' => $topic->id(),
    ]);
    $subscription->setStatus(SubscriptionInterface::STATUS_UNSUBSCRIBED)
      ->setUnsubscribedAt(time())
      ->setSource(SubscriptionInterface::SOURCE_STAFF)
      ->markSavedByManager()
      ->save();
    $this->markEntityForCleanup($subscription);
    return $subscription;
  }

  /**
   * Builds the delete form of a topic as a topic administrator.
   *
   * @return array<string, mixed>
   *   The form.
   */
  protected function deleteForm(TopicInterface $topic): array {
    $admin = $this->createUser(['administer lettermint topics']);
    $account_switcher = $this->container->get('account_switcher');
    $account_switcher->switchTo($admin);
    try {
      return $this->container
        ->get('entity.form_builder')
        ->getForm($topic, 'delete');
    }
    finally {
      $account_switcher->switchBack();
    }
  }

  /**
   * Creates and saves a topic on the broadcast route.
   *
   * @param array<string, mixed> $values
   *   Values that override the defaults.
   */
  protected function createTopic(array $values = []): TopicInterface {
    $topic = Topic::create($values + [
      'id' => 'test_topic_' . strtolower($this->randomMachineName(8)),
      'label' => 'Test topic',
      'route' => $this->broadcastRoute->id(),
      'from_name' => 'Test',
      'from_address' => 'test@example.org',
    ]);
    $topic->save();
    $this->topics[] = $topic;
    return $topic;
  }

}
