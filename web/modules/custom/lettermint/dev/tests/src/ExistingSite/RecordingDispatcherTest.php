<?php

namespace Drupal\Tests\lettermint_dev\ExistingSite;

use Drupal\lettermint\Entity\LettermintEventInterface;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintSuppression;
use Drupal\lettermint\Event\MessageDeliveredEvent;
use Drupal\lettermint_dev\Service\RequestLog;
use Drupal\Tests\lettermint\Traits\LettermintWebhookTrait;
use Drupal\Tests\lettermint_dev\Traits\DevGateTrait;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests that the recording dispatcher traces the processing of an event.
 */
#[Group('lettermint_dev')]
class RecordingDispatcherTest extends ExistingSiteBase {

  use DevGateTrait;
  use LettermintWebhookTrait;

  /**
   * The recipient of the test messages, with mixed case and a plus.
   */
  const string RECIPIENT = 'Dev.Trace+Test@Example.COM';

  /**
   * The envelope IDs the tests posted.
   *
   * @var string[]
   */
  protected array $envelopeIds = [];

  /**
   * The listener a test added to the site dispatcher.
   */
  protected ?\Closure $listener = NULL;

  /**
   * Sets the webhook secret and turns the gate on.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setWebhookSecret('whsec_test');
    $this->setGate(TRUE);
  }

  /**
   * Removes the added listener, the stored events and their log rows.
   */
  protected function tearDown(): void {
    if ($this->listener !== NULL) {
      $dispatcher = \Drupal::service('event_dispatcher');
      $dispatcher->removeListener(MessageDeliveredEvent::class, $this->listener);
    }
    foreach ($this->envelopeIds as $envelope_id) {
      $this->cleanupEvent($envelope_id);
      \Drupal::database()
        ->delete(RequestLog::TABLE)
        ->condition('envelope_id', $envelope_id)
        ->execute();
    }
    parent::tearDown();
  }

  /**
   * Tests the listener order and the diff of a delivery.
   */
  public function testTracesListenersAndDiff(): void {

    $message = $this->createMessage();
    $suppression = LettermintSuppression::create([
      'suppression_id' => 'sup-' . $this->randomMachineName(),
      'type' => 'email',
      'value' => mb_strtolower(static::RECIPIENT),
    ]);
    $suppression->save();
    $this->markEntityForCleanup($suppression);
    $stored_event = $this->postDelivered($message);

    $dispatcher = \Drupal::service('event_dispatcher');
    $listeners = $dispatcher->getListeners(MessageDeliveredEvent::class);
    \Drupal::service('lettermint.event_processor')->process($stored_event);

    $row = $this->loggedRow($stored_event->getEventId());
    $trace = $row['trace'];
    $this->assertSame(MessageDeliveredEvent::class, $trace['event_class']);
    $this->assertSame((int) $message->id(), $trace['message_id']);
    $this->assertNull($trace['link_id']);
    $this->assertSame($this->listenerNames($listeners), array_column($trace['listeners'], 'name'));
    $this->assertSame([NULL], array_unique(array_column($trace['listeners'], 'exception')));

    $snapshots = $row['snapshots'];
    $row_snapshots = \Drupal::service('lettermint_dev.row_snapshots');
    $diff = $row_snapshots->diff($snapshots['before'], $snapshots['after']);
    $message_key = 'lettermint_message:' . $message->id();
    $this->assertNull($diff[$message_key]['delivery_status']['before']);
    $this->assertSame('delivered', $diff[$message_key]['delivery_status']['after']);
    $this->assertArrayHasKey('delivered_at', $diff[$message_key]);
    // The suppression of the recipient is captured and stays unchanged.
    $suppression_key = 'lettermint_suppression:' . $suppression->id();
    $this->assertArrayHasKey($suppression_key, $snapshots['before']);
    $this->assertArrayHasKey($suppression_key, $snapshots['after']);
    $this->assertArrayNotHasKey($suppression_key, $diff);
  }

  /**
   * Tests that a listener's exception is recorded and rethrown.
   */
  public function testRecordsAndRethrowsException(): void {

    $message = $this->createMessage();
    $stored_event = $this->postDelivered($message);
    $this->listener = static function (): void {
      throw new \RuntimeException('Listener failed on purpose.');
    };
    $dispatcher = \Drupal::service('event_dispatcher');
    $dispatcher->addListener(MessageDeliveredEvent::class, $this->listener, 10000);

    $thrown = NULL;
    try {
      \Drupal::service('lettermint.event_processor')->process($stored_event);
    }
    catch (\RuntimeException $exception) {
      $thrown = $exception;
    }

    $this->assertInstanceOf(\RuntimeException::class, $thrown);
    $this->assertSame('Listener failed on purpose.', $thrown->getMessage());
    $this->assertFalse($this->reloadEvent($stored_event)->isProcessed());
    $trace = $this->loggedRow($stored_event->getEventId())['trace'];
    $listeners = $trace['listeners'];
    $this->assertCount(1, $listeners);
    $this->assertSame('Closure', $listeners[0]['name']);
    $this->assertSame(\RuntimeException::class, $listeners[0]['exception']['class']);
  }

  /**
   * Tests that nothing is traced with the gate off.
   */
  public function testGateOffWritesNoTrace(): void {

    $message = $this->createMessage();
    $stored_event = $this->postDelivered($message);
    $this->setGate(FALSE);

    \Drupal::service('lettermint.event_processor')->process($stored_event);

    $row = $this->loggedRow($stored_event->getEventId());
    $this->assertNull($row['trace']);
    $this->assertNull($row['snapshots']);
    $this->assertTrue($this->reloadEvent($stored_event)->isProcessed());
    $reloaded = $this->reloadMessage($message);
    $this->assertSame('delivered', $reloaded->getDeliveryStatus());
  }

  /**
   * Tests that stopped propagation ends the trace and skips the listeners.
   */
  public function testStoppedPropagationEndsTrace(): void {

    $message = $this->createMessage();
    $stored_event = $this->postDelivered($message);
    $this->listener = static function (MessageDeliveredEvent $event): void {
      $event->stopPropagation();
    };
    $dispatcher = \Drupal::service('event_dispatcher');
    $dispatcher->addListener(MessageDeliveredEvent::class, $this->listener, 10000);
    $listeners = $dispatcher->getListeners(MessageDeliveredEvent::class);
    $stopper_index = array_search($this->listener, $listeners, TRUE);
    $this->assertIsInt($stopper_index);

    \Drupal::service('lettermint.event_processor')->process($stored_event);

    $trace = $this->loggedRow($stored_event->getEventId())['trace'];
    $expected = $this->listenerNames(array_slice($listeners, 0, $stopper_index + 1));
    $this->assertSame($expected, array_column($trace['listeners'], 'name'));
    $this->assertNull($this->reloadMessage($message)->getDeliveryStatus());
  }

  /**
   * Creates a message to the awkward recipient that Lettermint accepted.
   */
  protected function createMessage(): LettermintMessageInterface {
    $message = LettermintMessage::create([
      'message_type' => 'transactional',
      'email' => static::RECIPIENT,
    ]);
    $message->markAccepted('lm-' . $this->randomMachineName(), time());
    $message->save();
    $this->markEntityForCleanup($message);
    return $message;
  }

  /**
   * Posts a delivery of a message and loads the stored event.
   */
  protected function postDelivered(LettermintMessageInterface $message): LettermintEventInterface {

    $envelope = $this->envelope('message.delivered', [
      'delivered_at' => gmdate('Y-m-d\TH:i:s\Z'),
      'message_id' => $message->getMessageId(),
      'metadata' => ['message' => $message->uuid()],
      'recipient' => static::RECIPIENT,
    ]);
    $envelope['id'] = 'Evt+MiXed-' . $this->randomMachineName(8);
    $this->envelopeIds[] = $envelope['id'];
    $this->assertSame(200, $this->postWebhook($envelope)->getStatusCode());

    $stored_events = \Drupal::entityTypeManager()
      ->getStorage('lettermint_event')
      ->loadByProperties(['event_id' => $envelope['id']]);
    $stored_event = reset($stored_events);
    $this->assertInstanceOf(LettermintEventInterface::class, $stored_event);
    return $stored_event;
  }

  /**
   * Gets the newest log row of an envelope.
   *
   * @return array<string, mixed>
   *   The row with decoded JSON columns.
   */
  protected function loggedRow(string $envelope_id): array {

    $id = \Drupal::database()
      ->select(RequestLog::TABLE, 'r')
      ->fields('r', ['id'])
      ->condition('envelope_id', $envelope_id)
      ->orderBy('id', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchField();
    $this->assertNotFalse($id);

    $row = \Drupal::service('lettermint_dev.request_log')->load((int) $id);
    $this->assertIsArray($row);
    return $row;
  }

  /**
   * Names listeners the way the trace does.
   *
   * @param array<mixed> $listeners
   *   The listeners of the site dispatcher.
   *
   * @return string[]
   *   The names.
   */
  protected function listenerNames(array $listeners): array {
    $names = [];
    foreach ($listeners as $listener) {
      $names[] = match (TRUE) {
        $listener instanceof \Closure => 'Closure',
        is_array($listener) => (is_object($listener[0]) ? $listener[0]::class : $listener[0]) . '::' . $listener[1],
        is_object($listener) => $listener::class,
        default => $listener,
      };
    }
    return $names;
  }

  /**
   * Loads the stored state of an event.
   */
  protected function reloadEvent(LettermintEventInterface $stored_event): LettermintEventInterface {
    $reloaded = \Drupal::entityTypeManager()
      ->getStorage('lettermint_event')
      ->loadUnchanged($stored_event->id());
    $this->assertInstanceOf(LettermintEventInterface::class, $reloaded);
    return $reloaded;
  }

  /**
   * Loads the stored state of a message.
   */
  protected function reloadMessage(LettermintMessageInterface $message): LettermintMessageInterface {
    $reloaded = \Drupal::entityTypeManager()
      ->getStorage('lettermint_message')
      ->loadUnchanged($message->id());
    $this->assertInstanceOf(LettermintMessageInterface::class, $reloaded);
    return $reloaded;
  }

}
