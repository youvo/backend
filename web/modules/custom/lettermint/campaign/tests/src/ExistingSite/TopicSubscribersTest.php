<?php

namespace Drupal\Tests\lettermint_campaign\ExistingSite;

use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Plugin\CampaignAudience\CampaignAudienceInterface;
use Drupal\Tests\lettermint_campaign\Traits\CampaignTestTrait;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the audience of a topic's subscribers.
 */
#[Group('lettermint_campaign')]
class TopicSubscribersTest extends ExistingSiteBase {

  use CampaignTestTrait;

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->deleteCampaignTopics();
    parent::tearDown();
  }

  /**
   * Tests that only subscribed, active users with an email are recipients.
   */
  public function testRecipients(): void {

    $topic = $this->createCampaignTopic();
    $other_topic = $this->createCampaignTopic();

    $subscribed = $this->createAwkwardUser();
    $this->createSubscriptionRow($subscribed, $topic, SubscriptionInterface::STATUS_SUBSCRIBED);
    $mixed_case_mail = 'MIXED.Case+' . $this->randomMachineName() . '@Example.ORG';
    $second = $this->createAwkwardUser([], ['mail' => $mixed_case_mail]);
    $this->createSubscriptionRow($second, $topic, SubscriptionInterface::STATUS_SUBSCRIBED);

    $pending = $this->createAwkwardUser();
    $this->createSubscriptionRow($pending, $topic, SubscriptionInterface::STATUS_PENDING);
    $unsubscribed = $this->createAwkwardUser();
    $this->createSubscriptionRow($unsubscribed, $topic, SubscriptionInterface::STATUS_UNSUBSCRIBED);
    $blocked = $this->createAwkwardUser([], ['status' => 0]);
    $this->createSubscriptionRow($blocked, $topic, SubscriptionInterface::STATUS_SUBSCRIBED);
    $without_mail = $this->createAwkwardUser([], ['mail' => NULL]);
    $this->createSubscriptionRow($without_mail, $topic, SubscriptionInterface::STATUS_SUBSCRIBED);
    $other = $this->createAwkwardUser();
    $this->createSubscriptionRow($other, $other_topic, SubscriptionInterface::STATUS_SUBSCRIBED);

    $campaign = $this->createCampaign(['topic' => $topic->id()]);
    $this->assertSame('topic_subscribers', $campaign->getAudienceId());
    $audience = $this->container
      ->get('plugin.manager.lettermint_campaign_audience')
      ->createInstance($campaign->getAudienceId(), $campaign->getAudienceSettings());
    $this->assertInstanceOf(CampaignAudienceInterface::class, $audience);

    $expected = [(int) $subscribed->id(), (int) $second->id()];
    sort($expected);
    $recipients = [];
    foreach ($audience->recipients($campaign) as $uid) {
      $recipients[] = $uid;
    }
    $this->assertSame($expected, $recipients);
  }

}
