<?php

namespace Drupal\Tests\lettermint_campaign\ExistingSite;

use Drupal\Component\Plugin\Exception\PluginNotFoundException;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintMessageLink;
use Drupal\lettermint_campaign\CampaignPromotionManager;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Hook\CampaignCronHooks;
use Drupal\lettermint_campaign\Service\CampaignStats;
use Drupal\Tests\lettermint_campaign\Traits\CampaignTestTrait;
use Drupal\Tests\lettermint_campaign\Traits\TestCampaignPromotion;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the stats of a campaign, its day-30 snapshot and its page.
 *
 * The stats service and the cron hooks are constructed with the site's
 * services and a stub promotion manager that knows only the test promotion.
 * No container service is replaced. The page runs in the site's process,
 * where the test promotion doesn't exist.
 */
#[Group('lettermint_campaign')]
class CampaignStatsTest extends ExistingSiteBase {

  use CampaignTestTrait;
  use StringTranslationTrait;

  /**
   * The seconds of a day.
   */
  const int DAY = 86400;

  /**
   * The topic of the campaigns.
   */
  protected TopicInterface $topic;

  /**
   * The test promotion, plugin ID "test_first".
   */
  protected TestCampaignPromotion $promotion;

  /**
   * The stats service with the stub promotion manager.
   */
  protected CampaignStats $campaignStats;

  /**
   * The last run of the close cron in State before the test.
   */
  protected ?int $closeSentLastRun;

  /**
   * Creates the topic and the stats service with the stub manager.
   */
  protected function setUp(): void {

    parent::setUp();

    $this->topic = $this->createCampaignTopic();
    $this->promotion = new TestCampaignPromotion([], 'test_first', []);
    $promotion = $this->promotion;
    $create = static fn (string $plugin_id) => $plugin_id === 'test_first'
      ? $promotion
      : throw new PluginNotFoundException($plugin_id);
    $promotion_manager = $this->createMock(CampaignPromotionManager::class);
    $promotion_manager->method('createInstance')->willReturnCallback($create);

    $this->campaignStats = new CampaignStats(
      $this->container->get('database'),
      $this->container->get('entity_type.manager'),
      $this->container->get('lettermint.stats'),
      $promotion_manager,
      $this->container->get('datetime.time'),
    );

    $state = $this->container->get('state');
    $this->closeSentLastRun = $state->get(CampaignCronHooks::CLOSE_SENT_STATE);
    $state->delete(CampaignCronHooks::CLOSE_SENT_STATE);
  }

  /**
   * Restores State and deletes the topic after its campaigns.
   */
  protected function tearDown(): void {

    $state = $this->container->get('state');
    if ($this->closeSentLastRun === NULL) {
      $state->delete(CampaignCronHooks::CLOSE_SENT_STATE);
    }
    else {
      $state->set(CampaignCronHooks::CLOSE_SENT_STATE, $this->closeSentLastRun);
    }

    $this->deleteCampaignTopics();
    parent::tearDown();
  }

  /**
   * Tests the counts, link counts and outcomes of a campaign.
   */
  public function testForCampaign(): void {

    $campaign = $this->createSendingCampaign();
    [$first, $second, $gone_id] = $this->createCampaignMessages($campaign);

    $stats = $this->campaignStats->forCampaign($campaign);

    $this->assertSame(5, $stats['counts']['recipients']);
    $this->assertSame(3, $stats['counts']['sent']);
    $this->assertSame(2, $stats['counts']['delivered']);
    $this->assertSame(2, $stats['counts']['open_tracked_delivered']);
    $this->assertSame(1, $stats['counts']['opened']);
    $this->assertSame(1, $stats['counts']['click_tracked_delivered']);
    $this->assertSame(1, $stats['counts']['clicked']);
    $this->assertSame(0.5, $stats['rates']['open_rate']);
    $this->assertSame(1.0, $stats['rates']['click_rate']);
    $this->assertNull($stats['outcomes_from']);
    $this->assertNull($stats['outcomes_to']);
    $this->assertFalse($stats['outcomes_available']);

    $first_key = 'user:' . $first->id();
    $second_key = 'user:' . $second->id();
    $this->assertSame([$first_key, $second_key, 'user:' . $gone_id], array_keys($stats['targets']));
    $this->assertSame([
      'target_type' => 'user',
      'target_id' => (string) $first->id(),
      'impressions' => 3,
      'open_tracked_impressions' => 2,
      'click_tracked_impressions' => 1,
      'clicks' => 1,
      'total_clicks' => 2,
      'click_rate' => 1.0,
      'outcomes' => NULL,
    ], $stats['targets'][$first_key]);
    $this->assertSame(2, $stats['targets'][$second_key]['impressions']);
    $this->assertSame(0, $stats['targets'][$second_key]['clicks']);
    $this->assertSame(0.0, $stats['targets'][$second_key]['click_rate']);
    $gone = $stats['targets']['user:' . $gone_id];
    $this->assertSame(1, $gone['impressions']);
    $this->assertNull($gone['click_rate']);
    $this->assertSame([], $this->promotion->outcomePeriods);

    // Sent 10 days ago, the outcome window is still open.
    $sent_at = time() - 10 * static::DAY;
    $this->markCampaignSent($campaign, $sent_at);
    $stats = $this->campaignStats->forCampaign($campaign);
    $this->assertSame($sent_at - 14 * static::DAY, $stats['outcomes_from']);
    $this->assertSame($sent_at + 14 * static::DAY, $stats['outcomes_to']);
    $this->assertFalse($stats['outcomes_available']);
    $this->assertNull($stats['targets'][$first_key]['outcomes']);
    $this->assertSame([], $this->promotion->outcomePeriods);

    // Sent 20 days ago, the window has closed.
    $sent_at = time() - 20 * static::DAY;
    $from = $sent_at - 14 * static::DAY;
    $to = $sent_at + 14 * static::DAY;
    $this->markCampaignSent($campaign, $sent_at);
    $this->promotion->outcomeCounts[$first->id()] = [
      $from => 3,
      $sent_at => 11,
    ];
    $stats = $this->campaignStats->forCampaign($campaign);
    $this->assertTrue($stats['outcomes_available']);
    $this->assertSame(['before' => 3, 'after' => 11], $stats['targets'][$first_key]['outcomes']);
    $this->assertSame(['before' => 0, 'after' => 0], $stats['targets'][$second_key]['outcomes']);
    $this->assertNull($stats['targets']['user:' . $gone_id]['outcomes']);
    $this->assertContains([$first->id(), $from, $sent_at], $this->promotion->outcomePeriods);
    $this->assertContains([$first->id(), $sent_at, $to], $this->promotion->outcomePeriods);
  }

  /**
   * Tests that a target picked by a missing plugin has no outcomes.
   */
  public function testMissingPluginHasNoOutcomes(): void {

    $campaign = $this->createSendingCampaign();
    $target = $this->createAwkwardUser();
    $message = $this->createCampaignMessage($campaign, [
      'status' => LettermintMessageInterface::STATUS_ACCEPTED,
      'accepted_at' => time(),
    ]);
    $this->createLink($message, $target, 1, ['plugin' => 'test_gone']);
    $this->markCampaignSent($campaign, time() - 20 * static::DAY);

    $stats = $this->campaignStats->forCampaign($campaign);

    $this->assertTrue($stats['outcomes_available']);
    $row = $stats['targets']['user:' . $target->id()];
    $this->assertSame(1, $row['impressions']);
    $this->assertNull($row['outcomes']);
  }

  /**
   * Tests that the close cron stores the snapshot, which stays unchanged.
   */
  public function testCloseCronStoresSnapshot(): void {

    // The cron closes every due campaign of the site, so it runs only when
    // the shared site has none of its own.
    $site_due = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_campaign')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('status', CampaignInterface::STATUS_SENT)
      ->condition('sent_at', time() - 30 * static::DAY, '<=')
      ->count()
      ->execute();
    if ($site_due > 0) {
      $this->markTestSkipped('The site has sent campaigns due for closing.');
    }

    $due = $this->createSendingCampaign();
    [$first] = $this->createCampaignMessages($due);
    $this->markCampaignSent($due, time() - 31 * static::DAY);
    $this->promotion->outcomeCounts[$first->id()] = [
      $due->getSentAt() - 14 * static::DAY => 2,
      $due->getSentAt() => 5,
    ];
    $recent = $this->createSendingCampaign();
    $this->markCampaignSent($recent, time() - 29 * static::DAY);

    $expected = $this->campaignStats->forCampaign($due);
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->never())->method('error');
    $hooks = new CampaignCronHooks(
      $this->container->get('lettermint_campaign.sender'),
      $this->campaignStats,
      $this->container->get('entity_type.manager'),
      $logger,
      $this->container->get('state'),
      $this->container->get('datetime.time'),
    );
    $hooks->cronCloseSent();

    $storage = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_campaign');
    $closed = $storage->loadUnchanged($due->id());
    $this->assertInstanceOf(CampaignInterface::class, $closed);
    $this->assertSame(CampaignInterface::STATUS_CLOSED, $closed->getStatus());
    $this->assertNotNull($closed->getClosedAt());
    $this->assertSame($expected, $closed->getStats());
    $this->assertSame(['before' => 2, 'after' => 5], $closed->getStats()['targets']['user:' . $first->id()]['outcomes']);
    $still_sent = $storage->loadUnchanged($recent->id());
    $this->assertInstanceOf(CampaignInterface::class, $still_sent);
    $this->assertSame(CampaignInterface::STATUS_SENT, $still_sent->getStatus());
    $last_run = $this->container
      ->get('state')
      ->get(CampaignCronHooks::CLOSE_SENT_STATE);
    $this->assertIsInt($last_run);

    // A message that changes later doesn't change the snapshot.
    $message_ids = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_message')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('tags.name', 'campaign')
      ->condition('tags.value', (string) $due->id())
      ->condition('status', LettermintMessageInterface::STATUS_ACCEPTED)
      ->condition('test', 0)
      ->condition('track_opens', 1)
      ->condition('opened_at', NULL, 'IS NULL')
      ->range(0, 1)
      ->execute();
    $message = LettermintMessage::load(reset($message_ids));
    $this->assertInstanceOf(LettermintMessageInterface::class, $message);
    $message->set('opened_at', time())->save();
    $live = $this->container
      ->get('lettermint.stats')
      ->counts(['tags' => ['campaign' => (string) $due->id()]]);
    $this->assertSame(2, $live['opened']);
    $this->assertSame($expected, $this->campaignStats->forCampaign($closed));
  }

  /**
   * Tests that staff with the permission see the page and others don't.
   *
   * The page looks up the labels of the promoted entities, also for the
   * snapshot, which keeps none. Staff with only the stats permission reach
   * the page from the campaign list, which offers them nothing else.
   */
  public function testStatsPage(): void {

    $campaign = $this->createSendingCampaign();
    [$first, , $gone_id] = $this->createCampaignMessages($campaign);
    // The page's promotion manager doesn't know the test promotion.
    $this->markCampaignSent($campaign, time() - 20 * static::DAY);
    $campaign_path = '/admin/content/lettermint/campaigns/' . $campaign->id();
    $path = 'admin/content/lettermint/campaigns/' . $campaign->id() . '/stats';

    $this->drupalLogin($this->createAwkwardUser(['view lettermint stats']));
    $this->drupalGet('admin/content/lettermint/campaigns');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->linkByHrefExists($campaign_path . '/stats');
    $this->assertSession()->linkByHrefNotExists($campaign_path . '/edit');
    $this->assertSession()->linkByHrefNotExists($campaign_path . '/delete');
    $this->assertSession()->linkByHrefNotExists($campaign_path . '/cancel');

    $this->drupalGet($path);
    $this->assertSession()->statusCodeEquals(200);
    foreach ([2, 1] as $count) {
      $tracked = $this->formatPlural($count, 'based on 1 tracked message', 'based on @count tracked messages');
      $this->assertSession()->pageTextContains((string) $tracked);
    }
    $this->assertSession()->pageTextContains((string) $first->label());
    $open_note = (string) $this->t('The numbers change until the campaign is closed, 30 days after sending. Test messages never count.');
    $this->assertSession()->pageTextContains($open_note);
    $this->assertSession()->pageTextContains((string) $this->t('Outcomes'));

    $snapshot = $this->campaignStats->forCampaign($campaign);
    $campaign->close(time(), $snapshot)->save();
    $this->assertStringNotContainsString((string) $first->label(), serialize($campaign->getStats()));
    $this->drupalGet($path);
    $this->assertSession()->statusCodeEquals(200);
    $closed_note = $this->t('The numbers are final: the campaign was closed on @date.', [
      '@date' => $this->container
        ->get('date.formatter')
        ->format((int) $campaign->getClosedAt(), 'short'),
    ]);
    $this->assertSession()->pageTextContains((string) $closed_note);
    $this->assertSession()->pageTextNotContains($open_note);
    $this->assertSession()->pageTextContains((string) $first->label());
    // A target that is gone falls back to its type and ID.
    $this->assertSession()->pageTextContains('user:' . $gone_id);

    $this->drupalLogin($this->createAwkwardUser([
      'edit lettermint campaigns',
      'send lettermint campaigns',
    ]));
    $this->drupalGet($path, [], ['Accept' => 'text/html']);
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Creates a campaign of the topic that is sending, without sent time.
   */
  protected function createSendingCampaign(): CampaignInterface {
    $campaign = $this->createCampaign(['topic' => $this->topic->id()]);
    $campaign->setPromotions([
      ['plugin_id' => 'test_first', 'settings' => ['picks' => '']],
    ]);
    $campaign->set('status', CampaignInterface::STATUS_SENDING);
    $campaign->set('sending_started_at', time() - 40 * static::DAY);
    $campaign->save();
    return $campaign;
  }

  /**
   * Sets a campaign to sent at a time.
   */
  protected function markCampaignSent(CampaignInterface $campaign, int $sent_at): void {
    $campaign->set('status', CampaignInterface::STATUS_SENT);
    $campaign->set('sent_at', $sent_at);
    $campaign->save();
  }

  /**
   * Creates the messages of a campaign with their links.
   *
   * Three accepted messages count: one delivered, opened and clicked, one
   * delivered and unopened, one only accepted. A test message, a queued and
   * a failed one don't count, nor do their links.
   *
   * @return array{\Drupal\user\UserInterface, \Drupal\user\UserInterface, string}
   *   The first and second promoted users, and the ID of a promoted user
   *   that doesn't exist.
   */
  protected function createCampaignMessages(CampaignInterface $campaign): array {

    $time = time();
    $first = $this->createAwkwardUser();
    $second = $this->createAwkwardUser();
    $accepted = [
      'status' => LettermintMessageInterface::STATUS_ACCEPTED,
      'accepted_at' => $time,
    ];
    $delivered = $accepted + [
      'delivery_status' => 'delivered',
      'delivered_at' => $time,
      'track_opens' => TRUE,
      'track_clicks' => TRUE,
    ];

    $engaged = $this->createCampaignMessage($campaign, $delivered + [
      'opened_at' => $time,
      'clicked_at' => $time,
    ]);
    $this->createLink($engaged, $first, 1, [
      'clicked_at' => $time,
      'click_count' => 2,
    ]);
    $this->createLink($engaged, $second, 2);

    $unopened = $this->createCampaignMessage($campaign, [
      'track_clicks' => FALSE,
    ] + $delivered);
    $this->createLink($unopened, $first, 1);
    $this->createLink($unopened, $second, 2);

    $only_accepted = $this->createCampaignMessage($campaign, $accepted + [
      'track_clicks' => TRUE,
    ]);
    $this->createLink($only_accepted, $first, 1);
    $gone_id = (string) random_int(900000000, 990000000);
    $this->createLink($only_accepted, NULL, 2, ['target_id' => $gone_id]);

    // A queued or failed message has no events, but its links exist.
    $ignored = [
      ['test' => TRUE, 'clicked_at' => $time] + $delivered,
      ['status' => LettermintMessageInterface::STATUS_QUEUED],
      ['status' => LettermintMessageInterface::STATUS_FAILED_TO_SEND],
    ];
    foreach ($ignored as $values) {
      $message = $this->createCampaignMessage($campaign, $values + [
        'track_clicks' => TRUE,
      ]);
      $this->createLink($message, $first, 1, ['clicked_at' => $time]);
    }

    return [$first, $second, $gone_id];
  }

  /**
   * Creates a message tagged with the campaign; cleanup deletes its links.
   *
   * @param \Drupal\lettermint_campaign\Entity\CampaignInterface $campaign
   *   The campaign.
   * @param array<string, mixed> $values
   *   Values that replace the defaults.
   */
  protected function createCampaignMessage(CampaignInterface $campaign, array $values): LettermintMessageInterface {
    $message = LettermintMessage::create($values + [
      'message_type' => 'broadcast',
      'route' => $this->topic->getRouteSlug(),
      'email' => "O'Neil+Stats" . $this->randomMachineName(6) . '@Example.com',
      'idempotency_key' => 'test-campaign-stats-' . $this->randomMachineName(16),
    ]);
    $message->addTag('campaign', (string) $campaign->id());
    $message->addTag('topic', (string) $this->topic->id());
    $message->save();
    $this->markEntityForCleanup($message);
    return $message;
  }

  /**
   * Creates a link row of a message to a user.
   *
   * @param \Drupal\lettermint\Entity\LettermintMessageInterface $message
   *   The message.
   * @param \Drupal\user\UserInterface|null $target
   *   The promoted user, or NULL to give the target ID in the values.
   * @param int $position
   *   The position in the message.
   * @param array<string, mixed> $values
   *   Values that replace the defaults.
   */
  protected function createLink(LettermintMessageInterface $message, ?UserInterface $target, int $position, array $values = []): void {
    $target_id = $values['target_id'] ?? (string) $target?->id();
    LettermintMessageLink::create($values + [
      'message' => $message->id(),
      'destination_url' => 'https://example.org/user/' . $target_id,
      'target_type' => 'user',
      'target_id' => $target_id,
      'position' => $position,
      'reason' => 'editorial',
      'plugin' => 'test_first',
    ])->save();
  }

}
