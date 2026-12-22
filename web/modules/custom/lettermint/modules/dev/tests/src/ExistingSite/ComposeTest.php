<?php

namespace Drupal\Tests\lettermint_dev\ExistingSite;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Form\FormState;
use Drupal\lettermint\Entity\LettermintEventInterface;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Event\MessageDeliveredEvent;
use Drupal\lettermint\Event\WebhookEventType;
use Drupal\lettermint_dev\Form\ComposeForm;
use Drupal\lettermint_dev\Form\ReplayForm;
use Drupal\lettermint_dev\Service\RequestLog;
use Drupal\lettermint_dev\Service\WebhookSender;
use Drupal\Tests\lettermint\Traits\LettermintWebhookTrait;
use Drupal\Tests\lettermint_dev\Traits\DevGateTrait;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests composing and replaying webhook events through the full request path.
 */
#[Group('lettermint_dev')]
class ComposeTest extends ExistingSiteBase {

  use DevGateTrait;
  use LettermintWebhookTrait;

  /**
   * The recipient of the test messages, with mixed case and a plus.
   */
  const string RECIPIENT = 'Dev.Compose+Test@Example.COM';

  /**
   * The envelope IDs the tests sent.
   *
   * @var string[]
   */
  protected array $envelopeIds = [];

  /**
   * Sets the webhook secret and turns the gate on.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setWebhookSecret('whsec_test');
    $this->setGate(TRUE);
  }

  /**
   * Removes the stored events and the log rows of the sent envelopes.
   */
  protected function tearDown(): void {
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
   * Tests composing from a fixture: stored, processed, traced and diffed.
   */
  public function testComposeFromFixture(): void {

    $message = $this->createMessage();
    $envelope = $this->composeDelivered($message);
    $stack = \Drupal::requestStack();
    $outer_request = $stack->getCurrentRequest();
    $row_id = $this->sender()->send($envelope, 'compose', TRUE);
    $this->assertIsInt($row_id);
    // The sub-request leaves the outer request as the current one.
    $this->assertSame($outer_request, $stack->getCurrentRequest());

    $row = $this->requestLog()->load($row_id);
    $this->assertSame('compose', $row['source']);
    $this->assertSame($envelope['id'], $row['envelope_id']);
    $this->assertSame(200, (int) $row['status']);
    $this->assertTrue($row['verdict']['signature']['valid']);
    $this->assertFalse($row['verdict']['duplicate']);
    $this->assertNotNull($row['verdict']['stored_event_id']);

    $stored_events = $this->loadStoredEvents($envelope['id']);
    $this->assertCount(1, $stored_events);
    $stored_event = reset($stored_events);
    $this->assertInstanceOf(LettermintEventInterface::class, $stored_event);
    $this->assertTrue($stored_event->isProcessed());

    $row = $this->requestLog()->load($row_id);
    $this->assertNotNull($row['trace']);
    $snapshots = $row['snapshots'];
    $diff = \Drupal::service('lettermint_dev.row_snapshots')->diff($snapshots['before'], $snapshots['after']);
    $message_diff = $diff['lettermint_message:' . $message->id()];
    $this->assertSame('delivered', $message_diff['delivery_status']['after']);

    $reloaded = $this->reload($message);
    $this->assertSame('delivered', $reloaded->getDeliveryStatus());
  }

  /**
   * Tests that a replay with the same ID is a duplicate and with a new ID not.
   */
  public function testReplay(): void {

    $message = $this->createMessage();
    $envelope = $this->composeDelivered($message);
    $this->sender()->send($envelope, 'compose', TRUE);

    $row_id = $this->sender()->send($envelope, 'replay', TRUE);
    $row = $this->requestLog()->load($row_id);
    $this->assertSame('replay', $row['source']);
    $this->assertTrue($row['verdict']['duplicate']);
    $this->assertCount(1, $this->loadStoredEvents($envelope['id']));

    $fixtures = \Drupal::service('lettermint_dev.fixtures');
    $new_envelope = $fixtures->prepare($envelope, NULL, TRUE);
    $this->assertNotSame($envelope['id'], $new_envelope['id']);
    $this->envelopeIds[] = $new_envelope['id'];
    $row_id = $this->sender()->send($new_envelope, 'replay', TRUE);
    $row = $this->requestLog()->load($row_id);
    $this->assertFalse($row['verdict']['duplicate']);
    $this->assertCount(1, $this->loadStoredEvents($new_envelope['id']));
  }

  /**
   * Tests that the sender signs like Lettermint and needs the secret.
   */
  public function testSignAndMissingSecret(): void {

    $body = '{"a":"b"}';
    $headers = $this->sender()->signedHeaders($body, 1700000000);
    $signature = $this->signWebhook($body, 'whsec_test', 1700000000);
    $this->assertSame($signature, $headers['X-Lettermint-Signature']);
    $this->assertSame('1700000000', $headers['X-Lettermint-Delivery']);
    $this->assertSame('application/json', $headers['Content-Type']);

    $this->setWebhookSecret(NULL);
    $this->setGate(TRUE);
    $envelope = $this->envelope('message.delivered');
    $this->assertNull($this->sender()->send($envelope, 'compose', FALSE));
  }

  /**
   * Tests that every fixture follows the envelope and composes and posts.
   */
  public function testEveryFixtureComposes(): void {
    $fixtures = \Drupal::service('lettermint_dev.fixtures');
    $types = array_keys($fixtures->list());
    $this->assertContains('webhook.test', $types);
    $this->assertContains('message.soft_bounced', $types);
    foreach ($types as $type) {
      $fixture = $fixtures->load($type);
      $this->assertSame($type, $fixture['event']);
      foreach (['id', 'timestamp', 'context', 'data'] as $key) {
        $this->assertArrayHasKey($key, $fixture, $type);
      }
      $envelope = $fixtures->prepare($fixture, $this->createMessage(), TRUE);
      $this->envelopeIds[] = $envelope['id'];
      $row_id = $this->sender()->send($envelope, 'compose', TRUE);
      $this->assertIsInt($row_id, $type);
      $row = $this->requestLog()->load($row_id);
      $this->assertSame(200, (int) $row['status'], $type);
      $this->assertTrue($row['verdict']['signature']['valid'], $type);
    }
  }

  /**
   * Tests that the sender posts nothing with the gate off.
   */
  public function testSendNeedsGate(): void {
    $envelope = $this->envelope('message.delivered');
    $this->envelopeIds[] = $envelope['id'];
    $this->setGate(FALSE);
    $this->assertNull($this->sender()->send($envelope, 'compose', TRUE));
    $this->assertCount(0, $this->loadStoredEvents($envelope['id']));
    $count = \Drupal::database()
      ->select(RequestLog::TABLE, 'r')
      ->condition('envelope_id', $envelope['id'])
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame(0, (int) $count);
  }

  /**
   * Tests how a pasted export is prepared.
   */
  public function testPrepareExport(): void {

    $message = $this->createMessage();
    // The shape of export-event: one line, the recipient replaced.
    $export = Json::encode([
      'id' => 'evt-exported',
      'event' => 'message.delivered',
      'timestamp' => '2026-01-01T00:00:00Z',
      'context' => ['route_id' => 'r1'],
      'data' => [
        'recipient' => 'ok@lettermint.dev',
        'message_id' => 'msg-old',
        'metadata' => ['message' => 'old-uuid', 'campaign' => 'keep'],
        'response' => ['content' => '250 OK'],
      ],
    ]);
    $envelope = Json::decode($export);

    $fixtures = \Drupal::service('lettermint_dev.fixtures');
    $prepared = $fixtures->prepare($envelope, $message, TRUE);
    $this->assertNotSame('evt-exported', $prepared['id']);
    $this->assertStringStartsWith('evt-dev-', $prepared['id']);
    $this->assertNotSame('2026-01-01T00:00:00Z', $prepared['timestamp']);
    $uuid = $message->uuid();
    $this->assertSame($uuid, $prepared['data']['metadata']['message']);
    $this->assertSame('keep', $prepared['data']['metadata']['campaign']);
    $this->assertSame(static::RECIPIENT, $prepared['data']['recipient']);
    $message_id = $message->getMessageId();
    $this->assertSame($message_id, $prepared['data']['message_id']);
    $this->assertSame('250 OK', $prepared['data']['response']['content']);
    $this->assertSame('r1', $prepared['context']['route_id']);

    $kept = $fixtures->prepare($envelope, NULL, FALSE);
    $this->assertSame('evt-exported', $kept['id']);
    $this->assertSame('ok@lettermint.dev', $kept['data']['recipient']);

    // Every type the module listens to has a fixture.
    $listened = array_column(WebhookEventType::cases(), 'value');
    $this->assertSame([], array_diff($listened, array_keys($fixtures->list())));
    $clicked = $fixtures->load('message.clicked');
    $this->assertSame('https://example.com/projects/1', $clicked['data']['destination_url']);
    $this->assertNull($fixtures->load('nope'));
  }

  /**
   * Tests that the compose form sends from inside a form submit.
   */
  public function testComposeFormSubmit(): void {

    $message = $this->createMessage();
    $fixtures = \Drupal::service('lettermint_dev.fixtures');
    $editor = Json::encode($fixtures->load('message.delivered'));
    $form_state = (new FormState())->setValues([
      'paste' => '',
      'editor' => $editor,
      'message_id' => $message->id(),
      'new_id' => TRUE,
      'process' => TRUE,
    ]);

    $newest_before = $this->newestRowId();
    \Drupal::formBuilder()->submitForm(ComposeForm::class, $form_state);
    $this->assertFalse($form_state->hasAnyErrors());

    $row = $this->trackNewestRow($newest_before, 'compose', 'message.delivered');
    $this->assertStringStartsWith('evt-dev-', $row['envelope_id']);
    $reloaded = $this->reload($message);
    $this->assertSame('delivered', $reloaded->getDeliveryStatus());

    // Invalid input is a form error and sends nothing.
    $form_state = (new FormState())->setValues(['paste' => '', 'editor' => '{"id":1}', 'message_id' => '']);
    \Drupal::formBuilder()->submitForm(ComposeForm::class, $form_state);
    $this->assertTrue($form_state->hasAnyErrors());
  }

  /**
   * Tests that a failing listener neither escapes nor marks the event done.
   */
  public function testFailingListenerDoesNotEscape(): void {

    $thrower = static function (): never {
      throw new \LogicException('Listener failed');
    };
    $dispatcher = \Drupal::service('event_dispatcher');
    $dispatcher->addListener(MessageDeliveredEvent::class, $thrower, 1000);
    $fixtures = \Drupal::service('lettermint_dev.fixtures');
    $form_state = (new FormState())->setValues([
      'paste' => '',
      'editor' => Json::encode($fixtures->load('message.delivered')),
      'message_id' => '',
      'new_id' => TRUE,
      'process' => TRUE,
    ]);
    $newest_before = $this->newestRowId();
    try {
      \Drupal::formBuilder()->submitForm(ComposeForm::class, $form_state);
    }
    finally {
      $dispatcher->removeListener(MessageDeliveredEvent::class, $thrower);
    }
    $this->assertFalse($form_state->hasAnyErrors());

    $row = $this->trackNewestRow($newest_before, 'compose', 'message.delivered');
    $trace = $this->requestLog()->load((int) $row['id'])['trace'];
    $this->assertTrue($trace['failed']);
    $this->assertSame(\LogicException::class, $trace['listeners'][0]['exception']['class']);
    $stored_events = $this->loadStoredEvents($row['envelope_id']);
    $this->assertCount(1, $stored_events);
    $stored_event = reset($stored_events);
    $this->assertInstanceOf(LettermintEventInterface::class, $stored_event);
    $this->assertFalse($stored_event->isProcessed());

    $warnings = \Drupal::messenger()->messagesByType('warning');
    $this->assertCount(1, $warnings);
    \Drupal::messenger()->deleteAll();

    // With the listener fixed, a replay with the same ID processes the
    // stored event and returns the storing row with the new trace.
    $body = $this->requestLog()->load((int) $row['id'])['body'];
    $envelope = Json::decode($body);
    $retry_row_id = $this->sender()->send($envelope, 'replay', TRUE);
    $this->assertSame((int) $row['id'], $retry_row_id);
    $retry_trace = $this->requestLog()->load($retry_row_id)['trace'];
    $this->assertFalse($retry_trace['failed']);
    $stored_events = $this->loadStoredEvents($row['envelope_id']);
    $stored_event = reset($stored_events);
    $this->assertInstanceOf(LettermintEventInterface::class, $stored_event);
    $this->assertTrue($stored_event->isProcessed());
  }

  /**
   * Tests that the replay form sends with a new ID for the second button.
   */
  public function testReplayFormWithNewId(): void {

    $envelope = $this->composeDelivered($this->createMessage());
    $row_id = $this->sender()->send($envelope, 'compose', FALSE);
    $this->assertIsInt($row_id);

    $form_state = (new FormState())
      ->setValue('op', 'Replay with new envelope ID');
    $newest_before = $this->newestRowId();
    \Drupal::formBuilder()->submitForm(ReplayForm::class, $form_state, $row_id);
    $this->assertFalse($form_state->hasAnyErrors());

    $row = $this->trackNewestRow($newest_before, 'replay', 'message.delivered');
    $this->assertNotSame($envelope['id'], $row['envelope_id']);
    $this->assertCount(1, $this->loadStoredEvents($envelope['id']));
    $this->assertCount(1, $this->loadStoredEvents($row['envelope_id']));
    \Drupal::messenger()->deleteAll();
  }

  /**
   * Tests that a pasted envelope wins over the editor.
   */
  public function testPasteWinsOverEditor(): void {

    $fixtures = \Drupal::service('lettermint_dev.fixtures');
    $form_state = (new FormState())->setValues([
      'paste' => Json::encode($fixtures->load('message.clicked')),
      'editor' => Json::encode($fixtures->load('message.delivered')),
      'message_id' => '',
      'new_id' => TRUE,
      'process' => FALSE,
    ]);
    $newest_before = $this->newestRowId();
    \Drupal::formBuilder()->submitForm(ComposeForm::class, $form_state);
    $this->assertFalse($form_state->hasAnyErrors());

    $this->trackNewestRow($newest_before, 'compose', 'message.clicked');
    \Drupal::messenger()->deleteAll();
  }

  /**
   * Gets the ID of the newest log row, or 0.
   */
  protected function newestRowId(): int {
    return (int) \Drupal::database()
      ->query('SELECT MAX(id) FROM {' . RequestLog::TABLE . '}')
      ->fetchField();
  }

  /**
   * Finds the newest log row after an ID and tracks its envelope ID.
   *
   * @return array<string, mixed>
   *   The ID and the envelope ID of the row.
   */
  protected function trackNewestRow(int $after_id, string $source, string $event_type): array {
    $row = \Drupal::database()
      ->select(RequestLog::TABLE, 'r')
      ->fields('r', ['id', 'envelope_id'])
      ->condition('id', $after_id, '>')
      ->condition('source', $source)
      ->condition('event_type', $event_type)
      ->orderBy('id', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    $this->assertIsArray($row);
    $this->envelopeIds[] = $row['envelope_id'];
    return $row;
  }

  /**
   * Gets the sender.
   */
  protected function sender(): WebhookSender {
    return \Drupal::service('lettermint_dev.webhook_sender');
  }

  /**
   * Gets the request log.
   */
  protected function requestLog(): RequestLog {
    return \Drupal::service('lettermint_dev.request_log');
  }

  /**
   * Prepares the delivered fixture for a message and tracks its envelope ID.
   *
   * @return array<string, mixed>
   *   The envelope.
   */
  protected function composeDelivered(LettermintMessageInterface $message): array {
    $fixtures = \Drupal::service('lettermint_dev.fixtures');
    $fixture = $fixtures->load('message.delivered');
    $envelope = $fixtures->prepare($fixture, $message, TRUE);
    $this->envelopeIds[] = $envelope['id'];
    return $envelope;
  }

  /**
   * Loads the stored events of an envelope ID.
   *
   * @return \Drupal\Core\Entity\EntityInterface[]
   *   The events.
   */
  protected function loadStoredEvents(string $envelope_id): array {
    return \Drupal::entityTypeManager()
      ->getStorage('lettermint_event')
      ->loadByProperties(['event_id' => $envelope_id]);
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
   * Reloads a message from the database.
   */
  protected function reload(LettermintMessageInterface $message): LettermintMessageInterface {
    $reloaded = \Drupal::entityTypeManager()
      ->getStorage('lettermint_message')
      ->loadUnchanged($message->id());
    $this->assertInstanceOf(LettermintMessageInterface::class, $reloaded);
    return $reloaded;
  }

}
