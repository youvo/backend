<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use Drupal\lettermint\Entity\LettermintMessage;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the counts of Lettermint messages.
 */
#[Group('lettermint')]
class LettermintStatsTest extends ExistingSiteBase {

  /**
   * Tests the counts of a campaign, a missing tag and a time range.
   */
  public function testCampaignCounts(): void {

    $campaign = $this->randomMachineName();
    $time = time();
    $delivered = ['delivery_status' => 'delivered', 'delivered_at' => $time];
    $this->createMessage($campaign, $delivered + [
      'track_opens' => TRUE,
      'opened_at' => $time,
    ]);
    $this->createMessage($campaign, $delivered + ['track_opens' => TRUE]);
    $this->createMessage($campaign, $delivered + [
      'track_clicks' => TRUE,
      'clicked_at' => $time,
    ]);
    $this->createMessage($campaign, [
      'delivery_status' => 'hard_bounced',
      'hard_bounced_at' => $time,
    ]);
    $this->createMessage($campaign, $delivered + ['test' => TRUE]);
    $this->createMessage($this->randomMachineName(), $delivered);

    $stats = \Drupal::service('lettermint.stats');
    $counts = $stats->counts(['tags' => ['campaign' => $campaign]]);
    $this->assertSame(4, $counts['recipients']);
    $this->assertSame(4, $counts['sent']);
    $this->assertSame(3, $counts['delivered']);
    $this->assertSame(1, $counts['hard_bounced']);
    $this->assertSame(2, $counts['open_tracked_delivered']);
    $this->assertSame(1, $counts['opened']);
    $this->assertSame(1, $counts['click_tracked_delivered']);
    $this->assertSame(1, $counts['clicked']);
    $this->assertSame(0, $counts['complaints']);

    $counts = $stats->counts([
      'tags' => ['campaign' => $campaign, 'missing' => 'tag'],
    ]);
    $this->assertSame(0, $counts['recipients']);
    $this->assertSame(0, $counts['delivered']);

    $counts = $stats->counts([
      'tags' => ['campaign' => $campaign],
      'from' => $time + 100,
    ]);
    $this->assertSame(0, $counts['recipients']);
  }

  /**
   * Tests the grouping by message type.
   */
  public function testGroupByMessageType(): void {

    $campaign = $this->randomMachineName();
    $this->createMessage($campaign, ['message_type' => 'transactional']);
    $this->createMessage($campaign, ['message_type' => 'broadcast']);
    $this->createMessage($campaign, ['message_type' => 'broadcast']);

    $rows = \Drupal::service('lettermint.stats')
      ->counts(['tags' => ['campaign' => $campaign]], 'message_type');

    // GROUP BY returns the groups in no particular order.
    $recipients = array_map(static fn (array $row) => $row['recipients'], $rows);
    ksort($recipients);
    $this->assertSame(['broadcast' => 2, 'transactional' => 1], $recipients);
  }

  /**
   * Tests that a tag stored twice counts its message once.
   */
  public function testDuplicateTag(): void {

    $campaign = $this->randomMachineName();
    $message = LettermintMessage::create(['email' => 'stats@example.com']);
    $message->set('tags', [
      ['name' => 'campaign', 'value' => $campaign],
      ['name' => 'campaign', 'value' => $campaign],
    ]);
    $message->save();
    $this->markEntityForCleanup($message);

    $counts = \Drupal::service('lettermint.stats')
      ->counts(['tags' => ['campaign' => $campaign]]);
    $this->assertSame(1, $counts['recipients']);
  }

  /**
   * Tests that only routes and message types group the counts.
   */
  public function testInvalidGroup(): void {
    $this->expectException(\InvalidArgumentException::class);
    \Drupal::service('lettermint.stats')->counts([], 'user');
  }

  /**
   * Creates an accepted message tagged with the campaign.
   *
   * @param string $campaign
   *   The value of the campaign tag.
   * @param array<string, mixed> $values
   *   The values overriding the defaults.
   */
  protected function createMessage(string $campaign, array $values = []): void {
    $message = LettermintMessage::create($values + [
      'message_type' => 'broadcast',
      'email' => 'stats@example.com',
      'accepted_at' => time(),
    ]);
    $message->addTag('campaign', $campaign);
    $message->save();
    $this->markEntityForCleanup($message);
  }

}
