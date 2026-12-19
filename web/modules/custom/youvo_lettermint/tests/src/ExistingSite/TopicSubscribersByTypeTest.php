<?php

namespace Drupal\Tests\youvo_lettermint\ExistingSite;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\creatives\Entity\Creative;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\organizations\Entity\Organization;
use Drupal\Tests\lettermint_campaign\Traits\CampaignTestTrait;
use Drupal\user\UserInterface;
use Drupal\youvo_lettermint\Plugin\CampaignAudience\TopicSubscribersByType;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the audience of a topic's subscribers of one user type.
 */
#[Group('youvo_lettermint')]
class TopicSubscribersByTypeTest extends ExistingSiteBase {

  use CampaignTestTrait;
  use StringTranslationTrait;

  /**
   * Deletes the topics after their campaigns and subscriptions.
   */
  protected function tearDown(): void {
    $this->deleteCampaignTopics();
    parent::tearDown();
  }

  /**
   * Each user type yields its subscribers; others and blocked users never.
   */
  public function testRecipientsByType(): void {

    $topic = $this->createCampaignTopic();
    $subscribed = SubscriptionInterface::STATUS_SUBSCRIBED;

    $creative = $this->createTypedUser(Creative::class, ['creative']);
    $manager = $this->createTypedUser(Creative::class, ['creative', 'manager']);
    $organization = $this->createTypedUser(Organization::class, ['organization']);
    $prospect = $this->createTypedUser(Organization::class, ['prospect']);
    $staff = $this->createTypedUser(Creative::class, ['supervisor']);
    foreach ([$creative, $manager, $organization, $prospect, $staff] as $user) {
      $this->createSubscriptionRow($user, $topic, $subscribed);
    }

    $unsubscribed = $this->createTypedUser(Creative::class, ['creative']);
    $this->createSubscriptionRow($unsubscribed, $topic, SubscriptionInterface::STATUS_UNSUBSCRIBED);
    $blocked_creative = $this->createTypedUser(Creative::class, ['creative'], 0);
    $this->createSubscriptionRow($blocked_creative, $topic, $subscribed);
    $blocked_organization = $this->createTypedUser(Organization::class, ['organization'], 0);
    $this->createSubscriptionRow($blocked_organization, $topic, $subscribed);
    $other_topic_creative = $this->createTypedUser(Creative::class, ['creative']);
    $this->createSubscriptionRow($other_topic_creative, $this->createCampaignTopic(), $subscribed);

    $own_ids = [];
    foreach ([
      $creative,
      $manager,
      $organization,
      $prospect,
      $staff,
      $unsubscribed,
      $blocked_creative,
      $blocked_organization,
      $other_topic_creative,
    ] as $user) {
      $own_ids[] = (int) $user->id();
    }

    $expected = [
      'all' => [$creative, $manager, $organization, $prospect, $staff],
      'creative' => [$creative, $manager],
      'organization' => [$organization],
      'prospect' => [$prospect],
    ];
    $campaign = $this->createCampaign(['topic' => $topic->id()]);
    foreach ($expected as $user_type => $users) {
      $expected_ids = [];
      foreach ($users as $user) {
        $expected_ids[] = (int) $user->id();
      }
      sort($expected_ids);
      $recipients = $this->recipients($campaign, ['user_type' => $user_type]);
      $own_recipients = array_values(array_intersect($recipients, $own_ids));
      $this->assertSame($expected_ids, $own_recipients, $user_type);
      $this->assertSame(array_unique($recipients), $recipients);
    }

    // Without settings, the audience takes all subscribers.
    $all_ids = array_values(array_intersect($this->recipients($campaign, []), $own_ids));
    $this->assertCount(5, $all_ids);
  }

  /**
   * The campaign form stores the audience with its user type.
   */
  public function testAudienceThroughForm(): void {

    $topic = $this->createCampaignTopic();
    $this->drupalLogin($this->createAwkwardUser([
      'create lettermint campaigns',
    ]));
    $label = "O'Neil's audience " . $this->randomMachineName();
    $this->drupalGet('admin/content/lettermint/campaigns/add');
    $this->submitForm([
      'label[0][value]' => $label,
      'subject[0][value]' => 'Creatives only',
      'topic' => $topic->id(),
      'audience[plugin_id]' => 'topic_subscribers_by_type',
      'audience[settings][topic_subscribers_by_type][user_type]' => 'creative',
    ], (string) $this->t('Save'));

    $campaigns = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_campaign')
      ->loadByProperties(['label' => $label]);
    $this->assertCount(1, $campaigns);
    $campaign = reset($campaigns);
    $this->assertInstanceOf(CampaignInterface::class, $campaign);
    $this->markEntityForCleanup($campaign);
    $audience_id = $campaign->getAudienceId();
    $this->assertSame('topic_subscribers_by_type', $audience_id);
    $audience_settings = $campaign->getAudienceSettings();
    $this->assertSame(['user_type' => 'creative'], $audience_settings);
  }

  /**
   * Gets the recipients of the audience with settings.
   *
   * @param \Drupal\lettermint_campaign\Entity\CampaignInterface $campaign
   *   The campaign.
   * @param array<string, mixed> $settings
   *   The settings of the audience.
   *
   * @return int[]
   *   The user IDs.
   */
  protected function recipients(CampaignInterface $campaign, array $settings): array {
    $audience = $this->container
      ->get('plugin.manager.lettermint_campaign_audience')
      ->createInstance('topic_subscribers_by_type', $settings);
    $this->assertInstanceOf(TopicSubscribersByType::class, $audience);
    $recipients = [];
    foreach ($audience->recipients($campaign) as $uid) {
      $recipients[] = $uid;
    }
    return $recipients;
  }

  /**
   * Creates a user of a class with roles and an awkward address.
   *
   * @param class-string<\Drupal\user\UserInterface> $class
   *   The user class, Creative or Organization.
   * @param string[] $roles
   *   The roles of the user.
   * @param int $status
   *   The status, 1 for active and 0 for blocked.
   */
  protected function createTypedUser(string $class, array $roles, int $status = 1): UserInterface {
    $user = $class::create([
      'name' => $this->randomMachineName(),
      'mail' => "O'Neil+Test" . $this->randomMachineName(8) . '@Example.com',
      'status' => $status,
    ]);
    foreach ($roles as $role) {
      $user->addRole($role);
    }
    $user->save();
    $this->markEntityForCleanup($user);
    return $user;
  }

}
