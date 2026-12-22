<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use Drupal\lettermint\Entity\LettermintEventInterface;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintMessageLink;
use Drupal\lettermint\Entity\LettermintMessageLinkInterface;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint\Entity\LettermintRouteInterface;
use Drupal\Tests\lettermint\Traits\LettermintWebhookTrait;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests that webhook events accumulate on messages and links.
 */
#[Group('lettermint')]
class MessageAccumulatorTest extends ExistingSiteBase {

  use LettermintWebhookTrait;

  /**
   * The tracked route of the test messages.
   */
  protected LettermintRouteInterface $route;

  /**
   * Creates the tracked route.
   */
  protected function setUp(): void {
    parent::setUp();
    $route = LettermintRoute::create([
      'id' => 'test-accumulator-' . mb_strtolower($this->randomMachineName()),
      'label' => 'Test accumulator',
      'route_type' => LettermintRoute::ROUTE_TYPE_TRANSACTIONAL,
      'track_opens' => TRUE,
      'track_clicks' => TRUE,
      'default' => FALSE,
    ]);
    $route->save();
    $this->markEntityForCleanup($route);
    $this->route = $route;
  }

  /**
   * Tests that the created event fills in the Lettermint message ID.
   */
  public function testCreatedSetsMessageId(): void {

    $message = LettermintMessage::create([
      'message_type' => 'transactional',
      'email' => 'accumulator@example.com',
      'route' => $this->route->id(),
    ]);
    $message->save();
    $this->markEntityForCleanup($message);

    $message_id = 'lm-' . $this->randomMachineName();
    $this->process('message.created', [
      'message_id' => $message_id,
      'metadata' => ['message' => $message->uuid()],
    ]);

    $this->assertSame($message_id, $this->reload($message)->getMessageId());
  }

  /**
   * Tests that the created event accepts only a message of unknown outcome.
   */
  public function testCreatedResolvesOutcomeUnknown(): void {

    $unknown = LettermintMessage::create([
      'message_type' => 'broadcast',
      'email' => 'Unknown.Outcome+test@Example.com',
      'route' => $this->route->id(),
    ]);
    $unknown->markOutcomeUnknown(time())->save();
    $this->markEntityForCleanup($unknown);
    $status = $this->reload($unknown)->getStatus();
    $this->assertSame(LettermintMessageInterface::STATUS_OUTCOME_UNKNOWN, $status);

    $queued = LettermintMessage::create([
      'message_type' => 'broadcast',
      'email' => 'queued@example.com',
      'route' => $this->route->id(),
    ]);
    $queued->save();
    $this->markEntityForCleanup($queued);

    $failed = LettermintMessage::create([
      'message_type' => 'broadcast',
      'email' => 'failed@example.com',
      'route' => $this->route->id(),
    ]);
    $failed->markFailedToSend()->save();
    $this->markEntityForCleanup($failed);

    $statuses = [
      LettermintMessageInterface::STATUS_ACCEPTED => $unknown,
      LettermintMessageInterface::STATUS_QUEUED => $queued,
      LettermintMessageInterface::STATUS_FAILED_TO_SEND => $failed,
    ];
    foreach ($statuses as $status => $message) {
      $message_id = 'lm-' . $this->randomMachineName();
      $this->process('message.created', [
        'created_at' => $this->at(100),
        'message_id' => $message_id,
        'metadata' => ['message' => $message->uuid()],
      ]);
      $reloaded = $this->reload($message);
      $this->assertSame($status, $reloaded->getStatus());
      $this->assertSame($message_id, $reloaded->getMessageId());
    }
    $accepted_at = $this->reload($unknown)->get('accepted_at')->value;
    $this->assertSame(100, (int) $accepted_at);
    $this->assertTrue($this->reload($queued)->get('accepted_at')->isEmpty());
  }

  /**
   * Tests that an event keeps what another process wrote to the message.
   *
   * The database update leaves the loaded copy in the entity cache stale, as
   * a write of another process does.
   */
  public function testKeepsConcurrentChange(): void {

    $message = $this->createMessage();
    $storage = \Drupal::entityTypeManager()->getStorage('lettermint_message');
    $storage->load($message->id());
    \Drupal::database()
      ->update('lettermint_message')
      ->fields(['email' => NULL])
      ->condition('id', $message->id())
      ->execute();

    $this->process('message.delivered', [
      'message_id' => $message->getMessageId(),
    ]);

    $reloaded = $this->reload($message);
    $this->assertNull($reloaded->getEmail());
    $this->assertSame('delivered', $reloaded->getDeliveryStatus());
  }

  /**
   * Tests that a hard bounce outranks a delivery and a later soft bounce.
   */
  public function testHardBounceAfterDelivered(): void {

    $message = $this->createMessage();
    $this->process('message.delivered', [
      'delivered_at' => $this->at(100),
      'message_id' => $message->getMessageId(),
    ]);
    $this->process('message.hard_bounced', [
      'bounced_at' => $this->at(200),
      'message_id' => $message->getMessageId(),
      'response' => ['content' => '550 No such user'],
    ]);

    $reloaded = $this->reload($message);
    $this->assertSame('hard_bounced', $reloaded->getDeliveryStatus());
    $this->assertSame(100, (int) $reloaded->get('delivered_at')->value);
    $this->assertSame(200, (int) $reloaded->get('hard_bounced_at')->value);
    $this->assertSame('550 No such user', $reloaded->get('bounce_reason')->value);

    $this->process('message.soft_bounced', [
      'bounced_at' => $this->at(300),
      'message_id' => $message->getMessageId(),
      'response' => ['content' => '421 Try again later'],
    ]);
    $reloaded = $this->reload($message);
    $this->assertSame('hard_bounced', $reloaded->getDeliveryStatus());
    $this->assertSame('550 No such user', $reloaded->get('bounce_reason')->value);
  }

  /**
   * Tests that the earliest delivery time wins whatever the order.
   */
  public function testOutOfOrderDelivered(): void {

    $message = $this->createMessage();
    foreach ([200, 100] as $time) {
      $this->process('message.delivered', [
        'delivered_at' => $this->at($time),
        'message_id' => $message->getMessageId(),
      ]);
    }

    $reloaded = $this->reload($message);
    $this->assertSame(100, (int) $reloaded->get('delivered_at')->value);
    $this->assertSame('delivered', $reloaded->getDeliveryStatus());
  }

  /**
   * Tests that opens count once per tracking event and bots don't count.
   */
  public function testOpenCountsOncePerTrackingEvent(): void {

    $message = $this->createMessage();
    $tracking_event_id = 'te-' . $this->randomMachineName();
    foreach ([200, 100] as $time) {
      $this->process('message.opened', [
        'opened_at' => $this->at($time),
        'message_id' => $message->getMessageId(),
        'tracking_event_id' => $tracking_event_id,
      ]);
    }
    $reloaded = $this->reload($message);
    $this->assertSame(1, (int) $reloaded->get('open_count')->value);
    $this->assertSame(100, (int) $reloaded->get('opened_at')->value);

    $this->process('message.opened', [
      'opened_at' => $this->at(300),
      'message_id' => $message->getMessageId(),
      'tracking_event_id' => 'te-' . $this->randomMachineName(),
    ]);
    $this->assertSame(2, (int) $this->reload($message)->get('open_count')->value);

    $this->process('message.opened', [
      'opened_at' => $this->at(50),
      'message_id' => $message->getMessageId(),
      'tracking_event_id' => 'te-' . $this->randomMachineName(),
      'bot' => ['classification' => 'bot', 'counts_for_metrics' => FALSE],
    ]);
    $reloaded = $this->reload($message);
    $this->assertSame(2, (int) $reloaded->get('open_count')->value);
    $this->assertSame(100, (int) $reloaded->get('opened_at')->value);
  }

  /**
   * Tests a privacy proxy open that a later revision classifies as genuine.
   */
  public function testPrivacyRevision(): void {

    $message = $this->createMessage();
    $tracking_event_id = 'te-' . $this->randomMachineName();
    $this->process('message.opened', [
      'opened_at' => $this->at(100),
      'message_id' => $message->getMessageId(),
      'tracking_event_id' => $tracking_event_id,
      'classification_revision' => 1,
      'bot' => ['classification' => 'privacy_proxy'],
    ]);

    $reloaded = $this->reload($message);
    $this->assertSame(100, (int) $reloaded->get('privacy_opened_at')->value);
    $this->assertNull($reloaded->get('opened_at')->value);
    $this->assertSame(0, (int) $reloaded->get('open_count')->value);

    $this->process('message.opened', [
      'opened_at' => $this->at(150),
      'message_id' => $message->getMessageId(),
      'tracking_event_id' => $tracking_event_id,
      'classification_revision' => 2,
      'bot' => ['classification' => 'genuine'],
    ]);

    $reloaded = $this->reload($message);
    $this->assertSame(150, (int) $reloaded->get('opened_at')->value);
    $this->assertSame(1, (int) $reloaded->get('open_count')->value);
  }

  /**
   * Tests a counted open that a later revision classifies as a bot.
   */
  public function testBotRevision(): void {

    $message = $this->createMessage();
    $tracking_event_id = 'te-' . $this->randomMachineName();
    $this->process('message.opened', [
      'opened_at' => $this->at(100),
      'message_id' => $message->getMessageId(),
      'tracking_event_id' => $tracking_event_id,
      'classification_revision' => 1,
      'bot' => ['classification' => 'genuine'],
    ]);
    $reloaded = $this->reload($message);
    $this->assertSame(1, (int) $reloaded->get('open_count')->value);

    $this->process('message.opened', [
      'opened_at' => $this->at(100),
      'message_id' => $message->getMessageId(),
      'tracking_event_id' => $tracking_event_id,
      'classification_revision' => 2,
      'bot' => ['classification' => 'security_scanner', 'counts_for_metrics' => FALSE],
    ]);
    $reloaded = $this->reload($message);
    $this->assertSame(0, (int) $reloaded->get('open_count')->value);
    $this->assertNull($reloaded->get('opened_at')->value);
  }

  /**
   * Tests that a revision arriving after a higher one sets no time.
   */
  public function testLateEarlierRevision(): void {

    $message = $this->createMessage();
    $tracking_event_id = 'te-' . $this->randomMachineName();
    $this->process('message.opened', [
      'opened_at' => $this->at(150),
      'message_id' => $message->getMessageId(),
      'tracking_event_id' => $tracking_event_id,
      'classification_revision' => 2,
      'bot' => ['classification' => 'genuine'],
    ]);
    $this->process('message.opened', [
      'opened_at' => $this->at(100),
      'message_id' => $message->getMessageId(),
      'tracking_event_id' => $tracking_event_id,
      'classification_revision' => 1,
      'bot' => ['classification' => 'privacy_proxy'],
    ]);

    $reloaded = $this->reload($message);
    $this->assertNull($reloaded->get('privacy_opened_at')->value);
    $this->assertSame(150, (int) $reloaded->get('opened_at')->value);
    $this->assertSame(1, (int) $reloaded->get('open_count')->value);
  }

  /**
   * Tests that clicks count on the message and on the matched link.
   */
  public function testClickOnLink(): void {

    $message = $this->createMessage();
    $link = LettermintMessageLink::create([
      'message' => $message->id(),
      'destination_url' => 'https://example.com/projects/1',
      'position' => 1,
    ]);
    $link->save();
    $this->markEntityForCleanup($link);

    foreach ([200, 100] as $time) {
      $this->process('message.clicked', [
        'clicked_at' => $this->at($time),
        'message_id' => $message->getMessageId(),
        'destination_url' => 'https://example.com/projects/1',
        'tracking_event_id' => 'te-' . $this->randomMachineName(),
      ]);
    }

    $reloaded = $this->reload($message);
    $this->assertSame(2, (int) $reloaded->get('click_count')->value);
    $this->assertSame(100, (int) $reloaded->get('clicked_at')->value);
    $reloaded_link = $this->reloadLink($link);
    $this->assertSame(2, (int) $reloaded_link->get('click_count')->value);
    $this->assertSame(100, (int) $reloaded_link->get('clicked_at')->value);

    $this->process('message.clicked', [
      'clicked_at' => $this->at(50),
      'message_id' => $message->getMessageId(),
      'destination_url' => 'https://example.com/unknown',
      'tracking_event_id' => 'te-' . $this->randomMachineName(),
    ]);

    $reloaded = $this->reload($message);
    $this->assertSame(3, (int) $reloaded->get('click_count')->value);
    $this->assertSame(50, (int) $reloaded->get('clicked_at')->value);
    $reloaded_link = $this->reloadLink($link);
    $this->assertSame(2, (int) $reloaded_link->get('click_count')->value);
    $this->assertSame(100, (int) $reloaded_link->get('clicked_at')->value);
  }

  /**
   * Tests that opens of a message that doesn't track them are ignored.
   */
  public function testUntrackedIgnored(): void {

    $message = $this->createMessage(FALSE, TRUE);
    $this->process('message.opened', [
      'opened_at' => $this->at(100),
      'message_id' => $message->getMessageId(),
      'tracking_event_id' => 'te-' . $this->randomMachineName(),
    ]);
    $this->process('message.clicked', [
      'clicked_at' => $this->at(100),
      'message_id' => $message->getMessageId(),
      'destination_url' => 'https://example.com/unknown',
      'tracking_event_id' => 'te-' . $this->randomMachineName(),
    ]);

    $reloaded = $this->reload($message);
    $this->assertSame(0, (int) $reloaded->get('open_count')->value);
    $this->assertNull($reloaded->get('opened_at')->value);
    $this->assertSame(1, (int) $reloaded->get('click_count')->value);
  }

  /**
   * Tests that turning off the route's tracking keeps sent messages tracked.
   */
  public function testRouteChangeKeepsEngagement(): void {

    $message = $this->createMessage();
    $this->route->set('track_opens', FALSE)->set('track_clicks', FALSE)->save();

    $this->process('message.opened', [
      'opened_at' => $this->at(100),
      'message_id' => $message->getMessageId(),
      'tracking_event_id' => 'te-' . $this->randomMachineName(),
    ]);

    $this->assertSame(1, (int) $this->reload($message)->get('open_count')->value);
  }

  /**
   * Tests that events without a known message are processed without error.
   */
  public function testUnknownMessageIgnored(): void {

    $delivered = $this->process('message.delivered', [
      'delivered_at' => $this->at(100),
      'message_id' => 'lm-unknown-' . $this->randomMachineName(),
    ]);
    $opened = $this->process('message.opened', [
      'opened_at' => $this->at(100),
      'message_id' => 'lm-unknown-' . $this->randomMachineName(),
      'tracking_event_id' => 'te-' . $this->randomMachineName(),
    ]);

    $storage = \Drupal::entityTypeManager()->getStorage('lettermint_event');
    foreach ([$delivered, $opened] as $stored_event) {
      $reloaded = $storage->loadUnchanged($stored_event->id());
      $this->assertInstanceOf(LettermintEventInterface::class, $reloaded);
      $this->assertTrue($reloaded->isProcessed());
    }
  }

  /**
   * Stores and processes an event of a type.
   *
   * @param string $type
   *   The event type.
   * @param array<string, mixed> $data
   *   The event data. Its first key ending in _at sets the envelope time,
   *   which is the occurred time of event types without an own time.
   *
   * @return \Drupal\lettermint\Entity\LettermintEventInterface
   *   The stored event.
   */
  protected function process(string $type, array $data): LettermintEventInterface {
    $envelope = $this->envelope($type, $data);
    foreach ($data as $key => $value) {
      if (str_ends_with($key, '_at')) {
        $envelope['timestamp'] = $value;
        break;
      }
    }
    $stored_event = \Drupal::service('lettermint.event_store')->storeOnce($envelope);
    $this->assertInstanceOf(LettermintEventInterface::class, $stored_event);
    $this->markEntityForCleanup($stored_event);
    \Drupal::service('lettermint.event_processor')->process($stored_event);
    return $stored_event;
  }

  /**
   * Formats a Unix timestamp as Lettermint does.
   */
  protected function at(int $time): string {
    return gmdate('Y-m-d\TH:i:s\Z', $time);
  }

  /**
   * Creates a message on the tracked route that Lettermint accepted.
   */
  protected function createMessage(bool $track_opens = TRUE, bool $track_clicks = TRUE): LettermintMessageInterface {
    $message = LettermintMessage::create([
      'message_type' => 'transactional',
      'email' => 'accumulator@example.com',
      'route' => $this->route->id(),
      'track_opens' => $track_opens,
      'track_clicks' => $track_clicks,
    ]);
    $message->markAccepted('lm-' . $this->randomMachineName(), time());
    $message->save();
    $this->markEntityForCleanup($message);
    return $message;
  }

  /**
   * Loads the stored state of a message.
   */
  protected function reload(LettermintMessageInterface $message): LettermintMessageInterface {
    $reloaded = \Drupal::entityTypeManager()
      ->getStorage('lettermint_message')
      ->loadUnchanged($message->id());
    $this->assertInstanceOf(LettermintMessageInterface::class, $reloaded);
    return $reloaded;
  }

  /**
   * Loads the stored state of a link.
   */
  protected function reloadLink(LettermintMessageLinkInterface $link): LettermintMessageLinkInterface {
    $reloaded = \Drupal::entityTypeManager()
      ->getStorage('lettermint_message_link')
      ->loadUnchanged($link->id());
    $this->assertInstanceOf(LettermintMessageLinkInterface::class, $reloaded);
    return $reloaded;
  }

}
