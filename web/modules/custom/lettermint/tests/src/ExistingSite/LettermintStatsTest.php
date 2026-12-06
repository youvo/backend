<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintMessageLink;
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
   * Tests the link counts by target, position and reason.
   *
   * Link rows of test, failed and queued messages don't count.
   */
  public function testLinkCounts(): void {

    $campaign = $this->randomMachineName();
    $time = time();
    $accepted = ['status' => LettermintMessageInterface::STATUS_ACCEPTED];
    $delivered = $accepted + [
      'delivery_status' => 'delivered',
      'delivered_at' => $time,
    ];
    $clicked = ['clicked_at' => $time, 'click_count' => 3];

    $first = $this->createMessage($campaign, $delivered + [
      'track_opens' => TRUE,
      'track_clicks' => TRUE,
    ]);
    $this->createLink($first, 'node:1', 1, 'skills', $clicked);
    $this->createLink($first, 'node:2', 2, 'editorial');
    $second = $this->createMessage($campaign, $delivered + [
      'track_clicks' => TRUE,
    ]);
    $this->createLink($second, 'node:1', 1, 'editorial', $clicked);
    $this->createLink($second, 'node:3', 2, 'editorial', ['click_count' => 0]);
    $third = $this->createMessage($campaign, $accepted + [
      'track_opens' => TRUE,
      'track_clicks' => TRUE,
    ]);
    $this->createLink($third, 'node:1', 1, 'skills');

    $ignored = [
      $accepted + ['test' => TRUE],
      ['status' => LettermintMessageInterface::STATUS_FAILED_TO_SEND],
      ['status' => LettermintMessageInterface::STATUS_QUEUED],
      ['status' => LettermintMessageInterface::STATUS_CANCELED],
    ];
    foreach ($ignored as $values) {
      $message = $this->createMessage($campaign, $values + $delivered + [
        'track_clicks' => TRUE,
      ]);
      $this->createLink($message, 'node:1', 1, 'skills', $clicked);
    }
    $other = $this->createMessage($this->randomMachineName(), $delivered);
    $this->createLink($other, 'node:1', 1, 'skills', $clicked);

    $stats = \Drupal::service('lettermint.stats');
    $filter = ['tags' => ['campaign' => $campaign]];
    $by_target = $stats->linkCounts($filter, 'target');
    ksort($by_target);
    $this->assertSame([
      'node:1' => [
        'impressions' => 3,
        'open_tracked_impressions' => 1,
        'click_tracked_impressions' => 2,
        'clicks' => 2,
        'total_clicks' => 6,
      ],
      'node:2' => [
        'impressions' => 1,
        'open_tracked_impressions' => 1,
        'click_tracked_impressions' => 1,
        'clicks' => 0,
        'total_clicks' => 0,
      ],
      'node:3' => [
        'impressions' => 1,
        'open_tracked_impressions' => 0,
        'click_tracked_impressions' => 1,
        'clicks' => 0,
        'total_clicks' => 0,
      ],
    ], $by_target);

    $by_position = $stats->linkCounts($filter, 'position');
    $this->assertSame([1, 2], $this->sortedKeys($by_position));
    $this->assertSame(3, $by_position[1]['impressions']);
    $this->assertSame(2, $by_position[1]['clicks']);
    $this->assertSame(2, $by_position[2]['impressions']);
    $this->assertSame(0, $by_position[2]['clicks']);

    $by_reason = $stats->linkCounts($filter, 'reason');
    $this->assertSame(['editorial', 'skills'], $this->sortedKeys($by_reason));
    $this->assertSame(3, $by_reason['editorial']['impressions']);
    $this->assertSame(1, $by_reason['editorial']['clicks']);
    $this->assertSame(2, $by_reason['skills']['impressions']);
    $this->assertSame(1, $by_reason['skills']['clicks']);

    $this->assertSame([], $stats->linkCounts([
      'tags' => ['campaign' => $campaign],
      'from' => $time + 100,
    ], 'target'));
  }

  /**
   * Tests that link counts group only by target, position or reason.
   */
  public function testInvalidLinkGroup(): void {
    $this->expectException(\InvalidArgumentException::class);
    \Drupal::service('lettermint.stats')->linkCounts([], 'plugin');
  }

  /**
   * Creates an accepted message tagged with the campaign.
   *
   * @param string $campaign
   *   The value of the campaign tag.
   * @param array<string, mixed> $values
   *   The values overriding the defaults.
   */
  protected function createMessage(string $campaign, array $values = []): LettermintMessageInterface {
    $message = LettermintMessage::create($values + [
      'message_type' => 'broadcast',
      'email' => "O'Neil+Stats@Example.com",
      'accepted_at' => time(),
    ]);
    $message->addTag('campaign', $campaign);
    $message->save();
    $this->markEntityForCleanup($message);
    return $message;
  }

  /**
   * Creates a link row of a message; deleting the message deletes it.
   *
   * @param \Drupal\lettermint\Entity\LettermintMessageInterface $message
   *   The message.
   * @param string $target
   *   The target as "type:id".
   * @param int $position
   *   The position in the message.
   * @param string $reason
   *   The reason it was picked.
   * @param array<string, mixed> $values
   *   Further values, such as the click.
   */
  protected function createLink(LettermintMessageInterface $message, string $target, int $position, string $reason, array $values = []): void {
    [$target_type, $target_id] = explode(':', $target);
    LettermintMessageLink::create($values + [
      'message' => $message->id(),
      'destination_url' => 'https://example.org/' . $target_id,
      'target_type' => $target_type,
      'target_id' => $target_id,
      'position' => $position,
      'reason' => $reason,
      'plugin' => 'test',
    ])->save();
  }

  /**
   * Gets the sorted keys of grouped rows; GROUP BY gives no order.
   *
   * @param array<string|int, mixed> $rows
   *   The grouped rows.
   *
   * @return array<int, string|int>
   *   The keys, sorted.
   */
  protected function sortedKeys(array $rows): array {
    $keys = array_keys($rows);
    sort($keys);
    return $keys;
  }

}
