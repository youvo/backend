<?php

namespace Drupal\Tests\lettermint_dev\ExistingSite;

use Drupal\Component\Serialization\Json;
use Drupal\lettermint\Controller\WebhookController;
use Drupal\lettermint\Entity\LettermintEventInterface;
use Drupal\lettermint\Service\WebhookStatus;
use Drupal\lettermint_dev\Hook\RequestLogHooks;
use Drupal\lettermint_dev\Service\RequestLog;
use Drupal\Tests\lettermint\Traits\LettermintWebhookTrait;
use Drupal\Tests\lettermint_dev\Traits\DevGateTrait;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests that the webhook inspector logs the deliveries.
 */
#[Group('lettermint_dev')]
class WebhookInspectorTest extends ExistingSiteBase {

  use DevGateTrait;
  use LettermintWebhookTrait;

  /**
   * The webhook secret of the tests.
   */
  const string SECRET = 'whsec_test';

  /**
   * The envelope IDs the tests posted.
   *
   * @var string[]
   */
  protected array $envelopeIds = [];

  /**
   * Sets the webhook secret and turns the gate on.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setWebhookSecret(static::SECRET);
    $this->setGate(TRUE);
  }

  /**
   * Removes the stored events and the log rows of the posted envelopes.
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
   * Tests that nothing is logged with the gate off.
   */
  public function testGateOffLogsNothing(): void {
    $this->setGate(FALSE);
    $envelope = $this->trackedEnvelope('message.delivered');
    $this->assertSame(200, $this->postWebhook($envelope)->getStatusCode());
    $this->assertSame([], $this->loggedRows($envelope['id']));
  }

  /**
   * Tests that a valid, accepted delivery is logged as stored.
   */
  public function testValidDeliveryIsLogged(): void {

    $envelope = $this->trackedEnvelope('message.delivered');
    $this->assertSame(200, $this->postWebhook($envelope)->getStatusCode());

    $rows = $this->loggedRows($envelope['id']);
    $this->assertCount(1, $rows);
    $row = $rows[0];
    $this->assertSame('incoming', $row['source']);
    $this->assertSame('message.delivered', $row['event_type']);
    $this->assertSame(200, (int) $row['status']);
    // The signature header is a credential and is not stored.
    $header_names = ['content-type', 'x-lettermint-delivery', 'x-lettermint-event'];
    $this->assertEqualsCanonicalizing($header_names, array_keys($row['headers']));
    $this->assertStringNotContainsString('v1=', Json::encode($row['headers']));
    // The body is stored as received, with its escaped characters.
    $this->assertStringContainsString('Gr\\u00fc\\u00dfe', $row['body']);
    $this->assertTrue($row['verdict']['signature']['valid']);
    $this->assertTrue($row['verdict']['accepted']);
    $this->assertFalse($row['verdict']['duplicate']);
    $this->assertIsInt($row['verdict']['stored_event_id']);
  }

  /**
   * Tests that cron deletes the rows older than seven days, gate on or off.
   */
  public function testCronPurgesOldRows(): void {

    $log = $this->requestLog();
    $old = $this->trackedEnvelope('message.delivered');
    $recent = $this->trackedEnvelope('message.delivered');
    $ids = [];
    foreach ([$old, $recent] as $envelope) {
      $ids[$envelope['id']] = $log->add([
        'source' => 'incoming',
        'envelope_id' => $envelope['id'],
        'event_type' => 'message.delivered',
        'status' => 200,
        'stored' => 0,
        'duration_ms' => 1,
        'headers' => [],
        'body' => Json::encode($envelope),
        'verdict' => [],
      ]);
    }
    $eight_days_ago = \Drupal::time()->getRequestTime() - 8 * 86400;
    \Drupal::database()
      ->update(RequestLog::TABLE)
      ->fields(['created' => $eight_days_ago])
      ->condition('id', $ids[$old['id']])
      ->execute();

    $this->setGate(FALSE);
    \Drupal::service(RequestLogHooks::class)->cronPurgeRequestLog();
    $this->assertNull($log->load($ids[$old['id']]));
    $this->assertNotNull($log->load($ids[$recent['id']]));
  }

  /**
   * Tests that the same envelope again is logged as a duplicate.
   */
  public function testRepeatedDeliveryIsLoggedAsDuplicate(): void {

    $envelope = $this->trackedEnvelope('message.delivered');
    $this->postWebhook($envelope);
    $this->assertSame(200, $this->postWebhook($envelope)->getStatusCode());

    $rows = $this->loggedRows($envelope['id']);
    $this->assertCount(2, $rows);
    $this->assertFalse($rows[0]['verdict']['duplicate']);
    $this->assertTrue($rows[1]['verdict']['duplicate']);
    $this->assertSame($rows[0]['verdict']['stored_event_id'], $rows[1]['verdict']['stored_event_id']);
  }

  /**
   * Tests that a bad signature is logged with its reason.
   */
  public function testBadSignatureIsLoggedWithReason(): void {

    $envelope = $this->trackedEnvelope('message.delivered');
    $response = $this->postWebhook($envelope, 'whsec_wrong');
    $this->assertSame(503, $response->getStatusCode());

    $rows = $this->loggedRows($envelope['id']);
    $this->assertCount(1, $rows);
    $this->assertSame(503, (int) $rows[0]['status']);
    $this->assertFalse($rows[0]['verdict']['signature']['valid']);
    $this->assertNotEmpty($rows[0]['verdict']['signature']['reason']);
    $this->assertArrayNotHasKey('accepted', $rows[0]['verdict']);
    $this->assertArrayNotHasKey('stored_event_id', $rows[0]['verdict']);
  }

  /**
   * Tests that an event type the site doesn't accept is logged as such.
   */
  public function testUnacceptedEventIsLogged(): void {

    $envelope = $this->trackedEnvelope('message.not_a_listened_type');
    $this->assertSame(200, $this->postWebhook($envelope)->getStatusCode());

    $rows = $this->loggedRows($envelope['id']);
    $this->assertCount(1, $rows);
    $this->assertTrue($rows[0]['verdict']['signature']['valid']);
    $this->assertFalse($rows[0]['verdict']['accepted']);
    $this->assertNull($rows[0]['verdict']['stored_event_id']);
  }

  /**
   * Tests that a rejected delivery shows no verdict on the stored event.
   */
  public function testRejectedDeliveryHasNoStoreVerdict(): void {

    $envelope = $this->trackedEnvelope('message.delivered');
    $this->assertSame(200, $this->postWebhook($envelope)->getStatusCode());
    $rejected = $this->postWebhook($envelope, 'whsec_wrong');
    $this->assertSame(503, $rejected->getStatusCode());

    $rows = $this->loggedRows($envelope['id']);
    $this->assertCount(2, $rows);
    $this->assertSame(1, (int) $rows[0]['stored']);
    $this->assertFalse($rows[1]['verdict']['signature']['valid']);
    $this->assertArrayNotHasKey('duplicate', $rows[1]['verdict']);
    $this->assertArrayNotHasKey('stored_event_id', $rows[1]['verdict']);
    $this->assertSame(0, (int) $rows[1]['stored']);
  }

  /**
   * Tests that a test delivery is marked as such, not as unaccepted.
   */
  public function testTestDeliveryIsMarked(): void {

    $state = \Drupal::state();
    $test = $state->get(WebhookStatus::TEST_STATE);
    try {
      $envelope = $this->trackedEnvelope('webhook.test');
      $this->assertSame(200, $this->postWebhook($envelope)->getStatusCode());
    }
    finally {
      if ($test === NULL) {
        $state->delete(WebhookStatus::TEST_STATE);
      }
      else {
        $state->set(WebhookStatus::TEST_STATE, $test);
      }
    }

    $rows = $this->loggedRows($envelope['id']);
    $this->assertCount(1, $rows);
    $this->assertTrue($rows[0]['verdict']['test']);
    $this->assertArrayNotHasKey('accepted', $rows[0]['verdict']);
    $this->assertSame(0, (int) $rows[0]['stored']);
  }

  /**
   * Tests that an oversized body is answered with 413 and not kept in the log.
   */
  public function testOversizedBodyIsNotLogged(): void {

    $request_log = \Drupal::service('lettermint_dev.request_log');
    $envelope = $this->trackedEnvelope('message.delivered');
    $envelope['data']['padding'] = str_repeat('x', WebhookController::MAX_BODY_SIZE);
    $this->assertSame(413, $this->postWebhook($envelope)->getStatusCode());

    // The body isn't decoded, so the row has no envelope ID: it is the newest.
    $row = $request_log->list(1, 0);
    $row = reset($row);
    \Drupal::database()
      ->delete(RequestLog::TABLE)
      ->condition('id', $row['id'])
      ->execute();
    $this->assertNull($row['envelope_id']);
    $this->assertSame(413, (int) $row['status']);
    $this->assertSame('', $row['body']);
    $this->assertTrue($row['verdict']['body_too_large']);
    $this->assertFalse($row['verdict']['signature']['valid']);
    $this->assertSame(0, (int) $row['stored']);
  }

  /**
   * Tests that the processing trace goes to the row that stored the event.
   */
  public function testTraceGoesToStoringRow(): void {

    $envelope = $this->trackedEnvelope('message.delivered');
    $this->postWebhook($envelope);
    $this->postWebhook($envelope);
    $stored_events = \Drupal::entityTypeManager()
      ->getStorage('lettermint_event')
      ->loadByProperties(['event_id' => $envelope['id']]);
    $stored_event = reset($stored_events);
    $this->assertInstanceOf(LettermintEventInterface::class, $stored_event);
    \Drupal::service('lettermint.event_processor')->process($stored_event);

    $rows = $this->loggedRows($envelope['id']);
    $this->assertCount(2, $rows);
    $this->assertSame(1, (int) $rows[0]['stored']);
    $this->assertNotNull($rows[0]['trace']);
    $this->assertSame(0, (int) $rows[1]['stored']);
    $this->assertNull($rows[1]['trace']);
  }

  /**
   * Builds an envelope with an awkward ID and a body with escaped characters.
   *
   * @return array<string, mixed>
   *   The envelope.
   */
  protected function trackedEnvelope(string $type): array {
    $data = ['message_id' => 'lm-' . $this->randomMachineName(), 'note' => 'Grüße, Zoë'];
    $envelope = $this->envelope($type, $data);
    $envelope['id'] = 'Evt+MiXed-' . $this->randomMachineName(8);
    $this->envelopeIds[] = $envelope['id'];
    return $envelope;
  }

  /**
   * Gets the log rows of an envelope, oldest first.
   *
   * @return array<int, array<string, mixed>>
   *   The rows.
   */
  protected function loggedRows(string $envelope_id): array {
    $request_log = $this->requestLog();
    $ids = \Drupal::database()
      ->select(RequestLog::TABLE, 'r')
      ->fields('r', ['id'])
      ->condition('envelope_id', $envelope_id)
      ->orderBy('id')
      ->execute()
      ->fetchCol();
    $rows = [];
    foreach ($ids as $id) {
      $rows[] = $request_log->load((int) $id);
    }
    return $rows;
  }

  /**
   * Gets the request log.
   */
  protected function requestLog(): RequestLog {
    return \Drupal::service('lettermint_dev.request_log');
  }

}
