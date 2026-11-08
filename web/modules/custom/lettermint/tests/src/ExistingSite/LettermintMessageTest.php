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

    /** @var \Drupal\lettermint\Services\TrackingPolicy $policy */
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
