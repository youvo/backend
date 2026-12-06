<?php

namespace Drupal\Tests\lettermint_campaign\Traits;

use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint_campaign\Entity\Campaign;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Entity\Subscription;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\Topic;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\user\UserInterface;

/**
 * Creates topics, campaigns and subscribers, and removes them again.
 *
 * A topic with campaigns or subscriptions can't be deleted, so
 * deleteCampaignTopics() deletes those first. Call it in tearDown() before
 * the parent's.
 */
trait CampaignTestTrait {

  /**
   * The topics created by the test.
   *
   * @var \Drupal\lettermint_campaign\Entity\TopicInterface[]
   */
  protected array $campaignTopics = [];

  /**
   * The broadcast routes created by the test.
   *
   * @var \Drupal\lettermint\Entity\LettermintRouteInterface[]
   */
  protected array $campaignRoutes = [];

  /**
   * Creates a topic on a new broadcast route.
   *
   * @param array<string, mixed> $values
   *   Values that override the defaults.
   */
  protected function createCampaignTopic(array $values = []): TopicInterface {

    $suffix = strtolower($this->randomMachineName(8));
    $route = LettermintRoute::create([
      'id' => 'test-campaign-bc-' . $suffix,
      'label' => 'Test campaign broadcast',
      'route_type' => LettermintRoute::ROUTE_TYPE_BROADCAST,
    ]);
    $route->save();
    $this->campaignRoutes[] = $route;

    $topic = Topic::create($values + [
      'id' => 'test_campaign_' . $suffix,
      'label' => 'Test campaign topic ' . $suffix,
      'route' => $route->id(),
      'from_name' => 'Test',
      'from_address' => 'test@example.org',
      'double_opt_in' => FALSE,
    ]);
    $topic->save();
    $this->campaignTopics[] = $topic;
    return $topic;
  }

  /**
   * Creates a draft campaign and marks it for cleanup.
   *
   * @param array<string, mixed> $values
   *   Values that override the defaults; "topic" is required.
   */
  protected function createCampaign(array $values): CampaignInterface {
    $campaign = Campaign::create($values + [
      'label' => 'Test campaign ' . $this->randomMachineName(),
      'subject' => 'Test subject',
    ]);
    $campaign->save();
    $this->markEntityForCleanup($campaign);
    return $campaign;
  }

  /**
   * Creates a user with an awkward address and marks it for cleanup.
   *
   * @param string[] $permissions
   *   The permissions of the user.
   * @param array<string, mixed> $values
   *   Values that override the defaults.
   */
  protected function createAwkwardUser(array $permissions = [], array $values = []): UserInterface {
    $user = $this->createUser($permissions, NULL, FALSE, $values + [
      'mail' => "O'Neil+Test" . $this->randomMachineName(8) . '@Example.com',
      'pass' => 'password',
    ]);
    $this->markEntityForCleanup($user);
    return $user;
  }

  /**
   * Gives a user a subscription row with a status, as the manager would.
   */
  protected function createSubscriptionRow(UserInterface $user, TopicInterface $topic, string $status): SubscriptionInterface {
    $subscription = Subscription::create([
      'user' => $user->id(),
      'topic' => $topic->id(),
    ]);
    $subscription->setStatus($status)
      ->setSubscribedAt(time())
      ->setSource(SubscriptionInterface::SOURCE_STAFF)
      ->markSavedByManager()
      ->save();
    $this->markEntityForCleanup($subscription);
    return $subscription;
  }

  /**
   * Deletes the test's topics and routes after their campaigns and rows.
   *
   * Also removes campaigns that a browser request created.
   */
  protected function deleteCampaignTopics(): void {
    $topic_ids = [];
    foreach ($this->campaignTopics as $topic) {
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
    foreach ($this->campaignTopics as $topic) {
      Topic::load($topic->id())?->delete();
    }
    foreach ($this->campaignRoutes as $route) {
      LettermintRoute::load($route->id())?->delete();
    }
    $this->campaignTopics = [];
    $this->campaignRoutes = [];
  }

}
