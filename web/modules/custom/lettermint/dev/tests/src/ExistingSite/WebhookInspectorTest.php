<?php

namespace Drupal\Tests\lettermint_dev\ExistingSite;

use Drupal\Core\Site\Settings;
use Drupal\lettermint_dev\Service\RequestLog;
use Drupal\Tests\lettermint\Traits\LettermintWebhookTrait;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests that the webhook inspector logs the deliveries.
 */
#[Group('lettermint_dev')]
class WebhookInspectorTest extends ExistingSiteBase {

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
    $header_names = ['content-type', 'x-lettermint-delivery', 'x-lettermint-event', 'x-lettermint-signature'];
    $this->assertEqualsCanonicalizing($header_names, array_keys($row['headers']));
    // The body is stored as received, with its escaped characters.
    $this->assertStringContainsString('Gr\\u00fc\\u00dfe', $row['body']);
    $this->assertTrue($row['verdict']['signature']['valid']);
    $this->assertTrue($row['verdict']['accepted']);
    $this->assertFalse($row['verdict']['duplicate']);
    $this->assertIsInt($row['verdict']['stored_event_id']);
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
    $this->assertSame(401, $response->getStatusCode());

    $rows = $this->loggedRows($envelope['id']);
    $this->assertCount(1, $rows);
    $this->assertSame(401, (int) $rows[0]['status']);
    $this->assertFalse($rows[0]['verdict']['signature']['valid']);
    $this->assertNotEmpty($rows[0]['verdict']['signature']['reason']);
    $this->assertArrayNotHasKey('accepted', $rows[0]['verdict']);
    $this->assertNull($rows[0]['verdict']['stored_event_id']);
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
   * Turns the dev gate on or off, keeping the other settings.
   */
  protected function setGate(bool $gate): void {
    $this->originalSettings ??= Settings::getAll();
    $settings = Settings::getAll();
    $settings['lettermint_dev'] = $gate;
    new Settings($settings);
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

    $request_log = \Drupal::service('lettermint_dev.request_log');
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

}
