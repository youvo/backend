<?php

namespace Drupal\Tests\lettermint_campaign\ExistingSite;

use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\lettermint_campaign\Entity\Subscription;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Service\SubscriptionManager;
use Drupal\Tests\lettermint_campaign\Traits\CampaignTestTrait;
use Drupal\Tests\youvo\Traits\MailInterceptTrait;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the consent history in the revisions of subscriptions.
 */
#[Group('lettermint_campaign')]
class ConsentHistoryTest extends ExistingSiteBase {

  use CampaignTestTrait;
  use MailInterceptTrait;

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->interceptMails();
    $this->doubleOptInTopic = $this->createCampaignTopic(['double_opt_in' => TRUE]);
    $this->directTopic = $this->createCampaignTopic();
    $this->manager = $this->container
      ->get('lettermint_campaign.subscription_manager');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->deleteCampaignTopics();
    parent::tearDown();
  }

  /**
   * Tests that a subscribe again keeps the earlier confirmation.
   *
   * Staff subscribe the user, the user confirms, unsubscribes on the
   * preference page and subscribes again there.
   */
  public function testResubscribeKeepsConfirmedRevision(): void {

    $manager = $this->manager;
    $topic = $this->doubleOptInTopic;
    $user = $this->createAwkwardUser();
    $subscription = $manager->subscribe($user, $topic, SubscriptionInterface::SOURCE_STAFF);
    $manager->confirm($subscription);
    $preferences = SubscriptionInterface::SOURCE_PREFERENCES;
    $topic_ids = [(string) $topic->id()];
    $manager->saveChoices($user, $topic_ids, [], $preferences);
    $manager->saveChoices($user, [], $topic_ids, $preferences);

    $revisions = $this->revisions($subscription);
    $statuses = [];
    $sources = [];
    foreach ($revisions as $revision) {
      $statuses[] = $revision->getStatus();
      $sources[] = $revision->getSource();
    }
    $this->assertSame([
      SubscriptionInterface::STATUS_PENDING,
      SubscriptionInterface::STATUS_SUBSCRIBED,
      SubscriptionInterface::STATUS_UNSUBSCRIBED,
      SubscriptionInterface::STATUS_PENDING,
    ], $statuses);
    $this->assertSame([
      SubscriptionInterface::SOURCE_STAFF,
      SubscriptionInterface::SOURCE_STAFF,
      $preferences,
      $preferences,
    ], $sources);

    // The confirmed revision keeps its proof; the current one needs a new
    // confirmation.
    $confirmed = $revisions[1];
    $this->assertNotNull($confirmed->getConfirmedAt());
    $this->assertSame($topic->getConsentVersion(), $confirmed->getConsentVersion());
    $this->assertGreaterThan(0, $confirmed->getRevisionCreationTime());
    $current = $this->reload($subscription);
    $this->assertSame($revisions[3]->getRevisionId(), $current->getRevisionId());
    $this->assertNull($current->getConfirmedAt());
  }

  /**
   * Tests that each consent change adds one revision, and nothing else does.
   */
  public function testConsentChangesAreRevisions(): void {

    $manager = $this->manager;
    $doi_topic = $this->doubleOptInTopic;
    $direct_topic = $this->directTopic;
    $profile = SubscriptionInterface::SOURCE_PROFILE;

    // Subscribe, subscribe again while pending, confirm, unsubscribe.
    $user = $this->createAwkwardUser();
    $subscription = $manager->subscribe($user, $doi_topic, $profile);
    $this->assertCount(1, $this->revisions($subscription));
    $this->backdate($subscription, 60);
    $manager->subscribe($user, $doi_topic, SubscriptionInterface::SOURCE_API);
    $this->assertCount(2, $this->revisions($subscription));
    $manager->confirm($this->reload($subscription));
    $this->assertCount(3, $this->revisions($subscription));
    $manager->unsubscribe($user, $doi_topic, $profile);
    $this->assertCount(4, $this->revisions($subscription));

    // An unsubscribe without a change adds none; a complaint replaces the
    // source in a new one.
    $manager->unsubscribe($user, $doi_topic, $profile);
    $this->assertCount(4, $this->revisions($subscription));
    $manager->unsubscribe($user, $doi_topic, SubscriptionInterface::SOURCE_SPAM_COMPLAINT);
    $this->assertCount(5, $this->revisions($subscription));

    // A status write from outside the manager, such as JSON:API.
    $routed = $this->reload($subscription);
    $routed->setStatus(SubscriptionInterface::STATUS_SUBSCRIBED)->save();
    $pending_again = $this->reload($subscription);
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $pending_again->getStatus());
    $this->assertCount(6, $this->revisions($subscription));
    $pending_again->setStatus(SubscriptionInterface::STATUS_SUBSCRIBED)->save();
    $this->assertCount(6, $this->revisions($subscription));

    // The reminder changes the current revision. The expiry of the subscribe
    // again is a revision of its own, which leaves the pending one as it was.
    $request_time = $this->container->get('datetime.time')->getRequestTime();
    $now = $request_time - 10 * 365 * 86400;
    $this->backdate($subscription, SubscriptionManager::REMIND_AFTER + 60, $now);
    $this->assertSame(1, $manager->remindPending($now));
    $this->assertSame($now, $this->reload($subscription)->getRemindedAt());
    $this->assertCount(6, $this->revisions($subscription));
    $this->backdate($subscription, SubscriptionManager::END_AFTER + 60, $now);
    $this->assertSame(1, $manager->endPending($now));
    $expired = $this->reload($subscription);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $expired->getStatus());
    $revisions = $this->revisions($subscription);
    $this->assertCount(7, $revisions);
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $revisions[5]->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_API, $revisions[5]->getSource());
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $revisions[6]->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_EXPIRED, $revisions[6]->getSource());

    // Import, unsubscribe from all, subscribe to all, saved choices.
    $other = $this->createAwkwardUser();
    $imported = $manager->import($other, $direct_topic, SubscriptionInterface::SOURCE_MIGRATION, 1500000000, NULL);
    $this->assertNotNull($imported);
    $this->assertCount(1, $this->revisions($imported));
    $manager->unsubscribeAll($other, $profile);
    $this->assertCount(2, $this->revisions($imported));
    $manager->subscribeAll($other, $profile);
    $this->assertCount(3, $this->revisions($imported));
    $shown_ids = array_map('strval', array_keys($manager->offeredTopics($other, $profile)));
    $manager->saveChoices($other, $shown_ids, [], $profile);
    $this->assertCount(4, $this->revisions($imported));

    // Registration and its confirmation.
    $registered = $this->createAwkwardUser();
    $registration = $manager->subscribe($registered, $direct_topic, SubscriptionInterface::SOURCE_REGISTRATION);
    $this->assertCount(1, $this->revisions($registration));
    $this->assertSame(1, $manager->confirmRegistration($registered));
    $this->assertCount(2, $this->revisions($registration));
  }

  /**
   * Tests that deleting the user removes every revision of the rows.
   */
  public function testUserDeletionRemovesRevisions(): void {

    $user = $this->createAwkwardUser();
    $subscription = $this->manager
      ->subscribe($user, $this->directTopic, SubscriptionInterface::SOURCE_PROFILE);
    $this->manager
      ->unsubscribe($user, $this->directTopic, SubscriptionInterface::SOURCE_PROFILE);
    $subscription_id = (int) $subscription->id();
    $this->assertSame(2, $this->revisionCount($subscription_id));

    $user->delete();

    $this->assertNull(Subscription::load($subscription_id));
    $this->assertSame(0, $this->revisionCount($subscription_id));
  }

  /**
   * Loads every revision of a subscription, oldest first.
   *
   * @return \Drupal\lettermint_campaign\Entity\SubscriptionInterface[]
   *   The revisions.
   */
  protected function revisions(SubscriptionInterface $subscription): array {

    $revision_ids = $this->container
      ->get('database')
      ->select('lettermint_subscription_revision', 'r')
      ->fields('r', ['revision_id'])
      ->condition('id', $subscription->id())
      ->orderBy('revision_id')
      ->execute()
      ->fetchCol();

    $storage = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_subscription');
    $this->assertInstanceOf(RevisionableStorageInterface::class, $storage);
    $revisions = [];
    foreach ($storage->loadMultipleRevisions($revision_ids) as $revision) {
      $this->assertInstanceOf(SubscriptionInterface::class, $revision);
      $revisions[] = $revision;
    }
    return $revisions;
  }

  /**
   * Counts the revisions of a subscription in the revision table.
   */
  protected function revisionCount(int $subscription_id): int {
    $count = $this->container
      ->get('database')
      ->select('lettermint_subscription_revision', 'r')
      ->condition('id', $subscription_id)
      ->countQuery()
      ->execute()
      ->fetchField();
    return (int) $count;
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
   * Moves the subscribe time of a row into the past, in place.
   */
  protected function backdate(SubscriptionInterface $subscription, int $seconds, ?int $now = NULL): void {
    $now ??= $this->container->get('datetime.time')->getCurrentTime();
    $this->reload($subscription)
      ->setSubscribedAt($now - $seconds)
      ->setRemindedAt(NULL)
      ->markSavedByManager()
      ->save();
  }

}
