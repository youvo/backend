<?php

namespace Drupal\Tests\lettermint_dev\ExistingSite;

use Drupal\Core\Session\AccountInterface;
use Drupal\lettermint_dev\Controller\WebhookDeliveriesController;
use Drupal\lettermint_dev\Service\RequestLog;
use Drupal\Tests\lettermint\Traits\LettermintWebhookTrait;
use Drupal\Tests\lettermint_dev\Traits\DevGateTrait;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the access to the webhook pages and what they show.
 *
 * The requests run in-process, so the gate the tests flip applies to them.
 */
#[Group('lettermint_dev')]
class WebhooksPageTest extends ExistingSiteBase {

  use DevGateTrait;
  use LettermintWebhookTrait;

  /**
   * The path of the list.
   */
  const string PATH = '/admin/config/development/lettermint/webhooks';

  /**
   * The envelope ID of the seeded row.
   */
  protected string $envelopeId;

  /**
   * Sets the envelope ID of the seeded row.
   */
  protected function setUp(): void {
    parent::setUp();
    $suffix = mb_strtolower($this->randomMachineName());
    $this->envelopeId = 'test-webhooks-page-' . $suffix;
  }

  /**
   * Removes the seeded rows.
   */
  protected function tearDown(): void {
    \Drupal::database()
      ->delete(RequestLog::TABLE)
      ->condition('envelope_id', $this->envelopeId)
      ->execute();
    parent::tearDown();
  }

  /**
   * Tests that the pages need the gate and the permission.
   */
  public function testAccess(): void {

    $this->setGate(FALSE);
    $permitted = $this->createUser(['use lettermint dev tools']);
    $this->assertSame(403, $this->getStatus(static::PATH, $permitted));

    $this->setGate(TRUE);
    $unpermitted = $this->createUser([]);
    $this->assertSame(403, $this->getStatus(static::PATH, $unpermitted));
    $this->assertSame(200, $this->getStatus(static::PATH, $permitted));
  }

  /**
   * Tests that the list and the tabs show a seeded row, and a missing row 404s.
   */
  public function testPagesShowRow(): void {

    $this->setGate(TRUE);
    $account = $this->createUser(['use lettermint dev tools']);
    $id = $this->seedRow();

    $this->assertSame(200, $this->getStatus(static::PATH, $account));
    $this->assertPageContains('message.delivered');

    $base = static::PATH . '/' . $id;
    $this->assertSame(200, $this->getStatus($base, $account));
    $this->assertPageContains($this->envelopeId);
    $this->assertSame(200, $this->getStatus($base . '/processing', $account));
    $this->assertPageContains('TestListener::handle');
    $this->assertSame(200, $this->getStatus($base . '/diff', $account));
    $this->assertPageContains('lettermint_message:1');

    // The 404 page of the site is no concern of this module, so the missing
    // row is asserted on the controller.
    $controller = WebhookDeliveriesController::create($this->container);
    $this->expectException(NotFoundHttpException::class);
    $controller->request($id + 1000000);
  }

  /**
   * Asserts that the last response contains a text.
   */
  protected function assertPageContains(string $text): void {
    $this->assertStringContainsString($text, $this->getRawContent());
  }

  /**
   * Logs a processed delivery.
   *
   * @return int
   *   The row ID.
   */
  protected function seedRow(): int {
    $log = \Drupal::service('lettermint_dev.request_log');
    $id = $log->add([
      'source' => 'incoming',
      'envelope_id' => $this->envelopeId,
      'event_type' => 'message.delivered',
      'status' => 200,
      'stored' => 1,
      'duration_ms' => 3,
      'headers' => ['content-type' => 'application/json'],
      'body' => '{"id":"' . $this->envelopeId . '"}',
      'verdict' => [
        'signature' => ['valid' => TRUE, 'reason' => NULL],
        'accepted' => TRUE,
        'duplicate' => FALSE,
        'stored_event_id' => 1,
      ],
    ]);
    $log->setProcessing(
      $this->envelopeId,
      [
        'event_class' => 'TestEvent',
        'message_id' => 1,
        'link_id' => NULL,
        'listeners' => [
          ['name' => 'TestListener::handle', 'duration_ms' => 1.5, 'exception' => NULL],
        ],
        'processed_at' => time(),
      ],
      [
        'before' => ['lettermint_message:1' => ['status' => 'queued']],
        'after' => ['lettermint_message:1' => ['status' => 'delivered']],
      ],
    );
    return $id;
  }

  /**
   * Requests a page as a user in-process and returns the status code.
   */
  protected function getStatus(string $path, AccountInterface $account): int {
    \Drupal::currentUser()->setAccount($account);
    $request = Request::create($path);
    $request->headers->set('Accept', 'text/html');
    return $this->doRequest($request)->getStatusCode();
  }

}
