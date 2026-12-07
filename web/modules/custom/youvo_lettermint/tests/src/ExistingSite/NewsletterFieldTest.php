<?php

namespace Drupal\Tests\youvo_lettermint\ExistingSite;

use Drupal\Component\Serialization\Json;
use Drupal\creatives\Entity\Creative;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\Topic;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\Tests\lettermint_campaign\Traits\CampaignTestTrait;
use Drupal\Tests\youvo\Traits\MailInterceptTrait;
use Drupal\Tests\youvo\Traits\RequestTrait;
use Drupal\user\UserInterface;
use Drupal\youvo_lettermint\Service\NewsletterMigration;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the newsletter choice in JSON:API and its migration.
 */
#[Group('youvo_lettermint')]
class NewsletterFieldTest extends ExistingSiteBase {

  use CampaignTestTrait;
  use MailInterceptTrait;
  use RequestTrait;

  /**
   * Starts intercepting the mails.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->interceptMails();
  }

  /**
   * A subscribed or pending subscription reads as TRUE.
   */
  public function testRead(): void {

    $creative = $this->createCreative();
    $this->assertFalse($this->getNewsletter($creative));

    $subscription = $this->createSubscriptionRow($creative, $this->newsletterTopic(), SubscriptionInterface::STATUS_SUBSCRIBED);
    $this->assertTrue($this->getNewsletter($creative));

    $subscription->setStatus(SubscriptionInterface::STATUS_PENDING)
      ->markSavedByManager()
      ->save();
    $this->assertTrue($this->getNewsletter($creative));

    $subscription->setStatus(SubscriptionInterface::STATUS_UNSUBSCRIBED)
      ->markSavedByManager()
      ->save();
    $this->assertFalse($this->getNewsletter($creative));
  }

  /**
   * The creative subscribes to the offered topics and leaves them again.
   */
  public function testWrite(): void {

    $creative = $this->createCreative();

    $response = $this->patchNewsletter($creative, $creative, TRUE);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $subscriptions = $this->loadSubscriptions($creative);
    $this->assertArrayHasKey('newsletter', $subscriptions);
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $subscriptions['newsletter']->getStatus());
    foreach ($subscriptions as $subscription) {
      $this->assertSame(SubscriptionInterface::SOURCE_PROFILE, $subscription->getSource());
    }
    $this->assertCount(1, $this->mailsTo($creative));
    $this->assertTrue($this->getNewsletter($creative));

    // Sending the same value back changes nothing and sends no mail.
    $this->patchNewsletter($creative, $creative, TRUE);
    $this->assertCount(1, $this->mailsTo($creative));

    $response = $this->patchNewsletter($creative, $creative, FALSE);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    foreach ($this->loadSubscriptions($creative) as $subscription) {
      $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $subscription->getStatus());
      $this->assertSame(SubscriptionInterface::SOURCE_PROFILE, $subscription->getSource());
    }
    $this->assertFalse($this->getNewsletter($creative));
  }

  /**
   * Another creative can't change the choice.
   */
  public function testOtherCreativeCannotWrite(): void {

    $creative = $this->createCreative();
    $other = $this->createCreative();

    $response = $this->patchNewsletter($creative, $other, TRUE);
    $this->assertSame(403, $response->getStatusCode());
    $this->assertSame([], $this->loadSubscriptions($creative));
    $this->assertSame([], $this->interceptedMails);
  }

  /**
   * The migration imports checked users once and skips existing rows.
   */
  public function testMigration(): void {

    $topic = $this->newsletterTopic();
    $checked = $this->createCreative(['field_newsletter' => TRUE]);
    $existing = $this->createCreative(['field_newsletter' => TRUE]);
    $this->createSubscriptionRow($existing, $topic, SubscriptionInterface::STATUS_UNSUBSCRIBED);
    $unchecked = $this->createCreative(['field_newsletter' => FALSE]);
    $uids = [(int) $checked->id(), (int) $existing->id(), (int) $unchecked->id()];

    $migration = $this->container->get('youvo_lettermint.newsletter_migration');
    $this->assertInstanceOf(NewsletterMigration::class, $migration);
    $this->assertSame(['imported' => 1, 'skipped' => 1], $migration->migrate($uids));

    $imported = $this->loadSubscriptions($checked)['newsletter'] ?? NULL;
    $this->assertInstanceOf(SubscriptionInterface::class, $imported);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $imported->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_MIGRATION, $imported->getSource());
    $this->assertNull($imported->getConfirmedAt());
    // An unsubscribed user stays unsubscribed.
    $kept = $this->loadSubscriptions($existing)['newsletter'];
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $kept->getStatus());
    $this->assertSame([], $this->loadSubscriptions($unchecked));
    $this->assertSame([], $this->interceptedMails);

    $this->assertSame(['imported' => 0, 'skipped' => 2], $migration->migrate($uids));
  }

  /**
   * Creates a creative who signs in with basic auth.
   *
   * @param array<string, mixed> $values
   *   Values that override the defaults.
   */
  protected function createCreative(array $values = []): Creative {
    $creative = Creative::create($values + [
      'name' => $this->randomMachineName(),
      'mail' => strtolower($this->randomMachineName()) . '@example.com',
      'pass' => 'password',
      'status' => 1,
    ]);
    $creative->addRole('creative');
    $creative->save();
    $this->markEntityForCleanup($creative);
    return $creative;
  }

  /**
   * Loads the site's newsletter topic.
   */
  protected function newsletterTopic(): TopicInterface {
    $topic = Topic::load('newsletter');
    $this->assertInstanceOf(TopicInterface::class, $topic);
    return $topic;
  }

  /**
   * Gets the newsletter attribute of a creative as the creative.
   */
  protected function getNewsletter(Creative $creative): bool {
    $this->resetCaches();
    $request = Request::create('/api/users/' . $creative->uuid());
    $request->headers->set('Accept', 'application/vnd.api+json');
    $this->authenticateRequest($request, $creative);
    $response = $this->doRequest($request);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $document = Json::decode((string) $response->getContent());
    return $document['data']['newsletter'];
  }

  /**
   * Sends a PATCH of the newsletter attribute of a creative.
   */
  protected function patchNewsletter(Creative $creative, UserInterface $account, bool $newsletter): Response {
    $this->resetCaches();
    $body = Json::encode([
      'data' => [
        'type' => 'user--user',
        'id' => $creative->uuid(),
        'attributes' => ['newsletter' => $newsletter],
      ],
    ]);
    $request = Request::create('/api/users/' . $creative->uuid(), 'PATCH', [], [], [], [], $body);
    $request->headers->set('Accept', 'application/vnd.api+json');
    $request->headers->set('Content-Type', 'application/vnd.api+json');
    $this->authenticateRequest($request, $account);
    return $this->doRequest($request);
  }

  /**
   * Loads the subscriptions of a user by topic.
   *
   * @return \Drupal\lettermint_campaign\Entity\SubscriptionInterface[]
   *   The subscriptions, keyed by topic ID.
   */
  protected function loadSubscriptions(UserInterface $user): array {
    $this->resetCaches();
    $storage = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_subscription');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('user', $user->id())
      ->execute();
    $subscriptions = [];
    foreach ($storage->loadMultiple($ids) as $subscription) {
      $this->assertInstanceOf(SubscriptionInterface::class, $subscription);
      $subscriptions[$subscription->getTopicId()] = $subscription;
    }
    return $subscriptions;
  }

  /**
   * Gets the intercepted mails to a user.
   */
  protected function mailsTo(UserInterface $user): array {
    $mails = [];
    foreach ($this->interceptedMails as $mail) {
      if (in_array($user->getEmail(), $mail['to'], TRUE)) {
        $mails[] = $mail;
      }
    }
    return $mails;
  }

  /**
   * Drops the users and subscriptions that earlier requests kept in memory.
   *
   * The requests run in this process, so a user loaded before still holds
   * its computed newsletter value.
   */
  protected function resetCaches(): void {
    $entity_type_manager = $this->container->get('entity_type.manager');
    $entity_type_manager->getStorage('user')->resetCache();
    $entity_type_manager->getStorage('lettermint_subscription')->resetCache();
  }

}
