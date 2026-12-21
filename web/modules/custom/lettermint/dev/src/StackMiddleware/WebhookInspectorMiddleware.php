<?php

namespace Drupal\lettermint_dev\StackMiddleware;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Site\Settings;
use Drupal\lettermint\Controller\WebhookController;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint\Service\WebhookConfig;
use Drupal\lettermint_dev\Service\RequestLog;
use Lettermint\Exceptions\WebhookVerificationException;
use Lettermint\Webhook;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Logs the deliveries of the Lettermint webhook while the dev gate is on.
 *
 * The response is always the one of the inner kernel.
 */
class WebhookInspectorMiddleware implements HttpKernelInterface {

  /**
   * The path of the webhook route.
   */
  const string PATH = '/lettermint/webhook';

  /**
   * The request attribute that names the source of a delivery.
   */
  const string SOURCE_ATTRIBUTE = '_lettermint_dev_source';

  /**
   * Keeps the inner kernel first, as core's middlewares do.
   */
  public function __construct(
    protected HttpKernelInterface $httpKernel,
    protected LettermintClientFactory $clientFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected RequestLog $requestLog,
    protected WebhookConfig $webhookConfig,
  ) {}

  /**
   * Hands the request on and logs a webhook delivery on the way.
   */
  public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {

    if (
      !$request->isMethod('POST')
      || $request->getPathInfo() !== static::PATH
      || Settings::get('lettermint_dev') !== TRUE
    ) {
      return $this->httpKernel->handle($request, $type, $catch);
    }

    $envelope = [];
    $existed = FALSE;
    try {
      // An oversized body is neither decoded here nor by the controller.
      $body = $request->getContent();
      if (strlen($body) <= WebhookController::MAX_BODY_SIZE) {
        $envelope = Json::decode($body);
        $envelope = is_array($envelope) ? $envelope : [];
        $existed = $this->findStoredEventId($envelope['id'] ?? NULL) !== NULL;
      }
    }
    catch (\Throwable) {
      // The webhook path must never throw; the delivery is then logged
      // without the envelope. No watchdog entry, the body may hold personal
      // data.
    }

    $started = hrtime(TRUE);
    $response = $this->httpKernel->handle($request, $type, $catch);
    $duration_ms = (int) ((hrtime(TRUE) - $started) / 1000000);

    try {
      $this->log($request, $response, $envelope, $existed, $duration_ms);
    }
    catch (\Throwable) {
      // The webhook path must never throw, and the response stays the
      // controller's. No watchdog entry, the body may hold personal data.
    }
    return $response;
  }

  /* Logging. */

  /**
   * Writes the log row of a delivery.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param \Symfony\Component\HttpFoundation\Response $response
   *   The response of the inner kernel.
   * @param array<mixed> $envelope
   *   The decoded body, or an empty array.
   * @param bool $existed
   *   Whether the envelope was stored before the request.
   * @param int $duration_ms
   *   The time the inner kernel took.
   */
  protected function log(Request $request, Response $response, array $envelope, bool $existed, int $duration_ms): void {

    $body = $request->getContent();
    $envelope_id = is_string($envelope['id'] ?? NULL) ? $envelope['id'] : NULL;
    $event_type = is_string($envelope['event'] ?? NULL) ? $envelope['event'] : NULL;

    // The controller answers 413 before verifying and reads no body beyond
    // the limit, so the log keeps no body and an unchecked signature.
    if (strlen($body) > WebhookController::MAX_BODY_SIZE) {
      $verdict = [
        'signature' => ['valid' => FALSE, 'reason' => 'not checked'],
        'body_too_large' => TRUE,
      ];
      $body = '';
    }
    else {
      $verdict = ['signature' => $this->verify($request, $body)];
    }
    $stored = FALSE;
    // Without a valid signature the controller neither stores nor checks.
    if ($verdict['signature']['valid'] ?? FALSE) {
      // The controller drops every test delivery, of any event type.
      if ($event_type === 'webhook.test' || ($envelope['test'] ?? NULL) === TRUE) {
        $verdict['test'] = TRUE;
      }
      // Switched off, the controller refuses every delivery with a 503.
      elseif (!$this->webhookConfig->isEnabled()) {
        $verdict['paused'] = TRUE;
      }
      else {
        $verdict['accepted'] = $this->webhookConfig->accepts($event_type ?? '');
      }
      $stored_event_id = $this->findStoredEventId($envelope_id);
      $verdict['duplicate'] = $existed;
      $verdict['stored_event_id'] = $stored_event_id;
      $stored = !$existed && $stored_event_id !== NULL;
    }

    $source = $request->attributes->get(static::SOURCE_ATTRIBUTE, 'incoming');
    $this->requestLog->add([
      'source' => $source,
      'envelope_id' => $envelope_id,
      'event_type' => $event_type,
      'status' => $response->getStatusCode(),
      'stored' => (int) $stored,
      'duration_ms' => $duration_ms,
      'headers' => $this->getHeaders($request),
      'body' => $body,
      'verdict' => $verdict,
    ]);
  }

  /**
   * Verifies the signature like the controller does.
   *
   * @return array<string, mixed>|null
   *   The result with a valid flag and a reason, or NULL without a secret.
   */
  protected function verify(Request $request, string $body): ?array {
    $secret = $this->clientFactory->getWebhookSecret();
    if ($secret === NULL) {
      return NULL;
    }
    try {
      $webhook = new Webhook($secret, tolerance: WebhookController::TOLERANCE);
      $webhook->verify($body, $request->headers);
      return ['valid' => TRUE, 'reason' => NULL];
    }
    catch (WebhookVerificationException $e) {
      return ['valid' => FALSE, 'reason' => $e->reason];
    }
  }

  /**
   * Gets the Lettermint headers and the content type of a request.
   *
   * The signature is left out: it is a credential for the signed body, and
   * the verdict already says whether it was valid.
   *
   * @return array<string, string|null>
   *   The header values by name.
   */
  protected function getHeaders(Request $request): array {
    $headers = [];
    foreach ($request->headers->keys() as $name) {
      if ($name === 'x-lettermint-signature') {
        continue;
      }
      if (str_starts_with($name, 'x-lettermint-') || $name === 'content-type') {
        $headers[$name] = $request->headers->get($name);
      }
    }
    return $headers;
  }

  /* Lookup. */

  /**
   * Finds the ID of the stored event of an envelope.
   */
  protected function findStoredEventId(mixed $envelope_id): ?int {
    if (!is_string($envelope_id)) {
      return NULL;
    }
    $ids = $this->entityTypeManager
      ->getStorage('lettermint_event')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('event_id', $envelope_id)
      ->range(0, 1)
      ->execute();
    return $ids ? (int) reset($ids) : NULL;
  }

}
