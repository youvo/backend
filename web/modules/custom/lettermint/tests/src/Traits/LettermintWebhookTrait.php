<?php

namespace Drupal\Tests\lettermint\Traits;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Site\Settings;
use Drupal\Tests\youvo\Traits\RequestTrait;
use PHPUnit\Framework\Attributes\After;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Posts signed Lettermint webhook deliveries in ExistingSite tests.
 */
trait LettermintWebhookTrait {

  use RequestTrait;

  /**
   * The settings before the first change of the webhook secret.
   *
   * @var array<string, mixed>|null
   */
  protected ?array $originalSettings = NULL;

  /**
   * Sets the webhook secret, or removes it with NULL.
   *
   * The client factory reads the settings singleton on every call, so a new
   * singleton is enough.
   */
  protected function setWebhookSecret(?string $secret): void {
    $this->originalSettings ??= Settings::getAll();
    $settings = $this->originalSettings;
    $settings['lettermint'] = is_array($settings['lettermint'] ?? NULL) ? $settings['lettermint'] : [];
    $settings['lettermint']['webhook_secret'] = $secret;
    new Settings($settings);
  }

  /**
   * Restores the settings from before setWebhookSecret().
   *
   * Runs after every test, so that the process-wide settings singleton doesn't
   * keep the test secret even when the test class's cleanup fails.
   */
  #[After]
  public function restoreSettings(): void {
    if ($this->originalSettings !== NULL) {
      new Settings($this->originalSettings);
      $this->originalSettings = NULL;
    }
  }

  /**
   * Posts a signed delivery of an envelope.
   *
   * @param array<string, mixed> $envelope
   *   The envelope.
   * @param string|null $secret
   *   The secret to sign with, by default the configured one.
   * @param int|null $signed_at
   *   The signed time, by default now.
   * @param array<string, string|null> $headers
   *   Headers that replace the signed ones; NULL removes a header.
   */
  protected function postWebhook(array $envelope, ?string $secret = NULL, ?int $signed_at = NULL, array $headers = []): Response {
    $body = Json::encode($envelope);
    $signed_at ??= time();
    $secret ??= (string) (Settings::get('lettermint', [])['webhook_secret'] ?? '');
    $headers += [
      'X-Lettermint-Signature' => $this->signWebhook($body, $secret, $signed_at),
      'X-Lettermint-Delivery' => (string) $signed_at,
      'X-Lettermint-Event' => (string) ($envelope['event'] ?? ''),
    ];
    return $this->postWebhookBody($body, $headers);
  }

  /**
   * Posts a raw body to the webhook endpoint.
   *
   * @param string $body
   *   The request body.
   * @param array<string, string|null> $headers
   *   The headers; NULL removes a header.
   */
  protected function postWebhookBody(string $body, array $headers = []): Response {
    $request = Request::create('/lettermint/webhook', 'POST', [], [], [], [], $body);
    $request->headers->set('Content-Type', 'application/json');
    foreach ($headers as $name => $value) {
      if ($value === NULL) {
        $request->headers->remove($name);
      }
      else {
        $request->headers->set($name, $value);
      }
    }
    return $this->doRequest($request);
  }

  /**
   * Builds the signature header of a body.
   */
  protected function signWebhook(string $body, string $secret, int $signed_at): string {
    return 't=' . $signed_at . ',v1=' . hash_hmac('sha256', $signed_at . '.' . $body, $secret);
  }

  /**
   * Builds a webhook envelope.
   *
   * @param string $type
   *   The event type.
   * @param array<string, mixed> $data
   *   The event data.
   *
   * @return array<string, mixed>
   *   The envelope.
   */
  protected function envelope(string $type, array $data = []): array {
    return [
      'id' => 'evt-test-' . $this->randomMachineName(16),
      'event' => $type,
      'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
      'context' => ['route_id' => 'test'],
      'data' => $data,
    ];
  }

  /**
   * Marks the stored row of an event for cleanup.
   */
  protected function cleanupEvent(string $event_id): void {
    $storage = \Drupal::entityTypeManager()->getStorage('lettermint_event');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('event_id', $event_id)
      ->execute();
    foreach ($storage->loadMultiple($ids) as $stored_event) {
      $this->markEntityForCleanup($stored_event);
    }
  }

}
