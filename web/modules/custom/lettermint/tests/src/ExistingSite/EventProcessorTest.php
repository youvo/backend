<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use Drupal\lettermint\Entity\LettermintEventInterface;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageLink;
use Drupal\lettermint\Event\MessageClickedEvent;
use Drupal\lettermint\Event\MessageDeliveredEvent;
use Drupal\lettermint\Event\MessageOpenedEvent;
use Drupal\Tests\lettermint\Traits\LettermintWebhookTrait;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests that stored webhook events are dispatched as Drupal events.
 */
#[Group('lettermint')]
class EventProcessorTest extends ExistingSiteBase {

  use LettermintWebhookTrait;

  /**
   * The events the test listener received.
   */
  protected \ArrayObject $received;

  /**
   * The listener registered for MessageDeliveredEvent.
   */
  protected \Closure $listener;

  /**
   * Registers the recording listener.
   */
  protected function setUp(): void {
    parent::setUp();
    $received = new \ArrayObject();
    $this->received = $received;
    $this->listener = static function (MessageDeliveredEvent $event) use ($received): void {
      $received->append($event);
    };
    $this->container
      ->get('event_dispatcher')
      ->addListener(MessageDeliveredEvent::class, $this->listener);
  }

  /**
   * Removes the recording listener.
   */
  protected function tearDown(): void {
    $this->container
      ->get('event_dispatcher')
      ->removeListener(MessageDeliveredEvent::class, $this->listener);
    parent::tearDown();
  }

  /**
   * Tests the message resolution by UUID, by message ID and for no message.
   */
  public function testResolvesMessage(): void {

    $message = $this->createMessage('lm-' . $this->randomMachineName());

    $by_uuid = $this->store('message.delivered', ['metadata' => ['message' => $message->uuid()]]);
    $by_id = $this->store('message.delivered', ['message_id' => $message->getMessageId()]);
    $unknown = $this->store('message.delivered', [
      'message_id' => 'lm-unknown-' . $this->randomMachineName(),
      'metadata' => ['message' => '00000000-0000-4000-8000-000000000000'],
    ]);

    $processor = \Drupal::service('lettermint.event_processor');
    foreach ([$by_uuid, $by_id, $unknown] as $stored_event) {
      $processor->process($stored_event);
    }

    $this->assertCount(3, $this->received);
    $this->assertEquals($message->id(), $this->received[0]->getMessage()->id());
    $this->assertEquals($message->id(), $this->received[1]->getMessage()->id());
    $this->assertNull($this->received[2]->getMessage());
    $this->assertSame('test', $this->received[0]->getRouteId());

    foreach ([$by_uuid, $by_id, $unknown] as $stored_event) {
      $this->assertTrue($this->reload($stored_event)->isProcessed());
    }
    $this->assertSame((int) $message->id(), $this->reload($by_uuid)->getMessageEntityId());
    $this->assertNull($this->reload($unknown)->getMessageEntityId());
  }

  /**
   * Tests that an event is dispatched once and unknown types are skipped.
   */
  public function testProcessedOnce(): void {

    $stored_event = $this->store('message.delivered');
    $unknown = $this->store('message.unheard_of');
    $processor = \Drupal::service('lettermint.event_processor');
    $processor->process($stored_event);
    $processor->process($stored_event);
    $processor->process($unknown);

    $this->assertCount(1, $this->received);
    $this->assertTrue($this->reload($unknown)->isProcessed());
  }

  /**
   * Tests that a click is matched to its link and exposes no person.
   */
  public function testClickAndAnonymity(): void {

    $message = $this->createMessage('lm-' . $this->randomMachineName());
    $link = LettermintMessageLink::create([
      'message' => $message->id(),
      'destination_url' => 'https://example.com/projects/1',
    ]);
    $link->save();
    $this->markEntityForCleanup($link);

    $clicked = [];
    $listener = static function (MessageClickedEvent $event) use (&$clicked): void {
      $clicked[] = $event;
    };
    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener(MessageClickedEvent::class, $listener);

    try {
      $stored_event = $this->store('message.clicked', [
        'message_id' => $message->getMessageId(),
        'recipient' => 'click@example.com',
        'destination_url' => 'https://example.com/projects/1',
        'tracking_event_id' => 'te-' . $this->randomMachineName(),
      ]);
      \Drupal::service('lettermint.event_processor')->process($stored_event);
    }
    finally {
      $dispatcher->removeListener(MessageClickedEvent::class, $listener);
    }

    $this->assertCount(1, $clicked);
    $this->assertSame((int) $link->id(), $clicked[0]->getLinkId());
    $this->assertSame((int) $message->id(), $clicked[0]->getMessageEntityId());
    $this->assertSame('https://example.com/projects/1', $clicked[0]->getDestinationUrl());
    $this->assertFalse($clicked[0]->hasEarlierRevision());

    foreach ([MessageOpenedEvent::class, MessageClickedEvent::class] as $class) {
      $reflection = new \ReflectionClass($class);
      foreach (['getMessage', 'getRecipient', 'getStoredEvent', 'getData'] as $method) {
        $public = $reflection->hasMethod($method) && $reflection->getMethod($method)->isPublic();
        $this->assertFalse($public, $class . ' must not have a public ' . $method);
      }
    }
  }

  /**
   * Tests that a revised open knows about its earlier revision.
   */
  public function testRevision(): void {

    $message = $this->createMessage('lm-' . $this->randomMachineName());
    $tracking_event_id = 'te-' . $this->randomMachineName();
    $first = $this->store('message.opened', [
      'message_id' => $message->getMessageId(),
      'tracking_event_id' => $tracking_event_id,
      'classification_revision' => 1,
      'bot' => ['classification' => 'privacy_proxy'],
    ]);
    $second = $this->store('message.opened', [
      'message_id' => $message->getMessageId(),
      'tracking_event_id' => $tracking_event_id,
      'classification_revision' => 2,
      'bot' => ['classification' => 'human'],
    ]);

    $opened = [];
    $listener = static function (MessageOpenedEvent $event) use (&$opened): void {
      $opened[] = $event;
    };
    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener(MessageOpenedEvent::class, $listener);

    try {
      $processor = \Drupal::service('lettermint.event_processor');
      $processor->process($first);
      $processor->process($second);
    }
    finally {
      $dispatcher->removeListener(MessageOpenedEvent::class, $listener);
    }

    $this->assertCount(2, $opened);
    $this->assertTrue($opened[0]->isPrivacyProxy());
    $this->assertFalse($opened[0]->hasEarlierRevision());
    $this->assertTrue($opened[1]->hasEarlierRevision());
  }

  /**
   * Tests that an earlier revision counts although it is not processed yet.
   */
  public function testRevisionBeforeProcessing(): void {

    $tracking_event_id = 'te-' . $this->randomMachineName();
    $message_id = 'lm-' . $this->randomMachineName();
    foreach ([1, 2] as $revision) {
      $stored_event = $this->store('message.opened', [
        'message_id' => $message_id,
        'tracking_event_id' => $tracking_event_id,
        'classification_revision' => $revision,
      ]);
    }

    $opened = [];
    $listener = static function (MessageOpenedEvent $event) use (&$opened): void {
      $opened[] = $event;
    };
    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener(MessageOpenedEvent::class, $listener);

    try {
      \Drupal::service('lettermint.event_processor')->process($stored_event);
    }
    finally {
      $dispatcher->removeListener(MessageOpenedEvent::class, $listener);
    }

    $this->assertCount(1, $opened);
    $this->assertTrue($opened[0]->hasEarlierRevision());
  }

  /**
   * Tests that a failing subscriber leaves the row unprocessed.
   */
  public function testSubscriberFailureKeepsRowUnprocessed(): void {

    $message = $this->createMessage('lm-' . $this->randomMachineName());
    $stored_event = $this->store('message.delivered', ['message_id' => $message->getMessageId()]);
    $failing = static function (): void {
      throw new \RuntimeException('Subscriber failed.');
    };
    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener(MessageDeliveredEvent::class, $failing);

    try {
      $this->expectException(\RuntimeException::class);
      \Drupal::service('lettermint.event_processor')->process($stored_event);
    }
    finally {
      $dispatcher->removeListener(MessageDeliveredEvent::class, $failing);
      $reloaded = $this->reload($stored_event);
      $this->assertFalse($reloaded->isProcessed());
      $this->assertNull($reloaded->getMessageEntityId());
    }
  }

  /**
   * Tests that the queue worker records a failure and does not retry.
   */
  public function testWorkerRecordsFailure(): void {

    $message = $this->createMessage('lm-' . $this->randomMachineName());
    $stored_event = $this->store('message.delivered', ['message_id' => $message->getMessageId()]);
    $failing = static function (): void {
      throw new \RuntimeException("Failed for O'Neil+Test@Example.org.");
    };
    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener(MessageDeliveredEvent::class, $failing);

    $worker = \Drupal::service('plugin.manager.queue_worker')->createInstance('lettermint_event');
    try {
      // No exception: the queue deletes the item instead of retrying it.
      $worker->processItem(['event' => $stored_event->id()]);
    }
    finally {
      $dispatcher->removeListener(MessageDeliveredEvent::class, $failing);
    }

    $reloaded = $this->reload($stored_event);
    $this->assertFalse($reloaded->isProcessed());
    // The exception message can hold an address, so only the place is stored.
    $error = (string) $reloaded->getError();
    $this->assertStringContainsString('RuntimeException in ' . __FILE__, $error);
    $this->assertStringNotContainsStringIgnoringCase('example.org', $error);
  }

  /**
   * Stores an event of a type and marks it for cleanup.
   *
   * @param string $type
   *   The event type.
   * @param array<string, mixed> $data
   *   The event data.
   *
   * @return \Drupal\lettermint\Entity\LettermintEventInterface
   *   The stored event.
   */
  protected function store(string $type, array $data = []): LettermintEventInterface {
    $envelope = $this->envelope($type, $data);
    $stored_event = \Drupal::service('lettermint.event_store')->storeOnce($envelope);
    $this->assertNotNull($stored_event);
    $this->markEntityForCleanup($stored_event);
    return $stored_event;
  }

  /**
   * Loads the stored state of an event.
   */
  protected function reload(LettermintEventInterface $stored_event): LettermintEventInterface {
    $reloaded = \Drupal::entityTypeManager()
      ->getStorage('lettermint_event')
      ->loadUnchanged($stored_event->id());
    $this->assertInstanceOf(LettermintEventInterface::class, $reloaded);
    return $reloaded;
  }

  /**
   * Creates a message that Lettermint accepted.
   */
  protected function createMessage(string $message_id): LettermintMessage {
    $message = LettermintMessage::create([
      'message_type' => 'transactional',
      'email' => 'processor@example.com',
    ]);
    $message->markAccepted($message_id, time());
    $message->save();
    $this->markEntityForCleanup($message);
    return $message;
  }

}
