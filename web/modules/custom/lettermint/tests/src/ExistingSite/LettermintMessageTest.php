<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageLink;
use Drupal\lettermint\Entity\LettermintRoute;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the Lettermint message and link entities.
 */
#[Group('lettermint')]
class LettermintMessageTest extends ExistingSiteBase {

  /**
   * Tests that tags keep their order and are stored in the tags table.
   */
  public function testTagsRoundTrip(): void {

    $message = LettermintMessage::create([
      'message_type' => 'broadcast',
      'email' => 'tags@example.com',
    ]);
    $message->addTag('campaign', '42');
    $message->addTag('topic', 'newsletter');
    $message->addTag('campaign', '43');
    $message->save();
    $this->markEntityForCleanup($message);

    $reloaded = LettermintMessage::load($message->id());
    $this->assertSame([
      ['name' => 'campaign', 'value' => '43'],
      ['name' => 'topic', 'value' => 'newsletter'],
    ], $reloaded->getTags());
    $this->assertSame('newsletter', $reloaded->getTag('topic'));
    $this->assertNull($reloaded->getTag('missing'));

    $ids = \Drupal::database()->select('lettermint_message__tags', 't')
      ->fields('t', ['entity_id'])
      ->condition('t.entity_id', $message->id())
      ->condition('t.tags_name', 'campaign')
      ->execute()
      ->fetchCol();
    $this->assertSame([(string) $message->id()], array_map('strval', $ids));
  }

  /**
   * Tests that tag names and values are case-sensitive.
   */
  public function testTagsAreCaseSensitive(): void {

    $name = 'case' . $this->randomMachineName(4);
    $upper = LettermintMessage::create(['message_type' => 'broadcast', 'email' => 'upper@example.com']);
    $upper->addTag($name, 'Foo');
    $upper->save();
    $lower = LettermintMessage::create(['message_type' => 'broadcast', 'email' => 'lower@example.com']);
    $lower->addTag($name, 'foo');
    $lower->save();
    $this->markEntityForCleanup($upper);
    $this->markEntityForCleanup($lower);

    $stats = \Drupal::service('lettermint.stats');
    $counts = [];
    foreach (['Foo', 'foo', 'FOO'] as $value) {
      $counts[$value] = $stats->counts(['tags' => [$name => $value]])['recipients'];
    }
    $this->assertSame(['Foo' => 1, 'foo' => 1, 'FOO' => 0], $counts);
    $other_name = strtoupper($name);
    $this->assertSame(0, $stats->counts(['tags' => [$other_name => 'foo']])['recipients']);
  }

  /**
   * Tests that a tag outside Lettermint's rules is refused.
   */
  public function testInvalidTagsRefused(): void {

    $message = LettermintMessage::create(['message_type' => 'broadcast']);
    $invalid_tags = [
      ['bad name', 'x'],
      ['__LetterMint_x', 'x'],
      [str_repeat('n', 33), 'x'],
      ['name', ''],
      ['name', 'not valid!'],
      ['name', str_repeat('v', 65)],
      ['name', "ok\n"],
    ];
    foreach ($invalid_tags as [$name, $value]) {
      try {
        $message->addTag($name, $value);
        $this->fail('The tag ' . $name . ' was added.');
      }
      catch (\InvalidArgumentException) {
      }
    }
    $this->assertSame([], $message->getTags());

    // The 21st tag is refused, but an existing one can still change.
    foreach (range(1, 20) as $number) {
      $message->addTag('t' . $number, 'v');
    }
    $message->addTag('t20', str_repeat('v', 64));
    $this->expectException(\InvalidArgumentException::class);
    $message->addTag('t21', 'v');
  }

  /**
   * Tests that a repeated acceptance keeps the first acceptance time.
   */
  public function testMarkAccepted(): void {

    $message = LettermintMessage::create([
      'message_type' => 'transactional',
      'email' => 'accepted@example.com',
    ]);
    $this->assertSame('queued', $message->getStatus());
    $message->markAccepted('lm-1', 100);
    $message->markAccepted('lm-1', 200);
    $message->save();
    $this->markEntityForCleanup($message);

    $reloaded = LettermintMessage::load($message->id());
    $this->assertSame('accepted', $reloaded->getStatus());
    $this->assertSame('lm-1', $reloaded->getMessageId());
    $this->assertSame(100, (int) $reloaded->get('accepted_at')->value);
  }

  /**
   * Tests the access to messages and links.
   */
  public function testAccess(): void {

    $message = LettermintMessage::create([
      'message_type' => 'transactional',
      'email' => 'access@example.com',
    ]);
    $message->save();
    $this->markEntityForCleanup($message);

    $link = LettermintMessageLink::create([
      'message' => $message->id(),
      'destination_url' => 'https://example.com/projects/1',
    ]);
    $link->save();
    $this->markEntityForCleanup($link);

    $viewer = $this->createUser(['view lettermint messages']);
    $this->assertTrue($message->access('view', $viewer));
    $this->assertFalse($message->access('update', $viewer));
    $this->assertFalse($message->access('delete', $viewer));
    $this->assertTrue($link->access('view', $viewer));
    $this->assertFalse($link->access('update', $viewer));

    $other = $this->createUser();
    $this->assertFalse($message->access('view', $other));
    $this->assertFalse($link->access('view', $other));
  }

  /**
   * Tests the tracking decision at send time.
   */
  public function testTrackingPolicy(): void {

    $tracked = LettermintRoute::create([
      'id' => 'test-msg-tracked',
      'label' => 'Test tracked',
      'route_type' => LettermintRoute::ROUTE_TYPE_BROADCAST,
      'track_opens' => TRUE,
      'track_clicks' => FALSE,
    ]);
    $tracked->save();
    $this->markEntityForCleanup($tracked);

    $untracked = LettermintRoute::create([
      'id' => 'test-msg-untracked',
      'label' => 'Test untracked',
      'route_type' => LettermintRoute::ROUTE_TYPE_BROADCAST,
      'track_opens' => FALSE,
      'track_clicks' => FALSE,
    ]);
    $untracked->save();
    $this->markEntityForCleanup($untracked);

    /** @var \Drupal\lettermint\Service\TrackingPolicy $policy */
    $policy = \Drupal::service('lettermint.tracking_policy');

    $message = LettermintMessage::create([
      'message_type' => 'broadcast',
      'route' => 'test-msg-tracked',
    ]);
    $this->assertSame('test-msg-tracked', $message->getRoute()?->id());
    $tracking = $policy->decide($message);
    $this->assertSame(['opens' => TRUE, 'clicks' => FALSE], $tracking);
    $message->setTracking($tracking);
    $this->assertTrue($message->tracksOpens());
    $this->assertFalse($message->tracksClicks());

    $message = LettermintMessage::create([
      'message_type' => 'broadcast',
      'route' => 'test-msg-untracked',
    ]);
    $this->assertSame(['opens' => FALSE, 'clicks' => FALSE], $policy->decide($message));
  }

}
