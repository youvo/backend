<?php

namespace Drupal\lettermint_dev\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Site\Settings;
use Drupal\lettermint\Entity\LettermintEventInterface;
use Drupal\lettermint\Service\EventProcessor;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint_dev\StackMiddleware\WebhookInspectorMiddleware;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Posts signed webhook deliveries to this site, as Lettermint would.
 */
class WebhookSender {

  public function __construct(
    protected LettermintClientFactory $clientFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EventProcessor $eventProcessor,
    protected HttpKernelInterface $httpKernel,
    protected RequestLog $requestLog,
    protected RequestStack $requestStack,
    protected TimeInterface $time,
  ) {}

  /**
   * Builds the headers of a signed delivery.
   *
   * @return array<string, string>
   *   The headers by name, without the event type header, which the body
   *   decides.
   */
  public function signedHeaders(string $body, int $signed_at): array {
    $secret = (string) $this->clientFactory->getWebhookSecret();
    $signature = hash_hmac('sha256', $signed_at . '.' . $body, $secret);
    return [
      'Content-Type' => 'application/json',
      'X-Lettermint-Delivery' => (string) $signed_at,
      'X-Lettermint-Signature' => 't=' . $signed_at . ',v1=' . $signature,
    ];
  }

  /**
   * Sends an envelope through the full request path of this site.
   *
   * The delivery runs as a sub-request, so the controller, its checks and the
   * request log act as for a real delivery.
   *
   * @param array<string, mixed> $envelope
   *   The envelope; its "id" must be a string.
   * @param string $source
   *   The source the log shows, such as "compose" or "replay".
   * @param bool $process
   *   Whether to process the stored event straight away, ignoring whether the
   *   site processes this type on arrival. A processing failure does not
   *   escape; the trace of the log row shows it.
   *
   * @return int|null
   *   The ID of the log row, or NULL with the development gate off, without a
   *   webhook secret or when nothing was logged. With processing, the row
   *   that stored the event and holds the trace, which is an earlier one for
   *   a duplicate delivery.
   */
  public function send(array $envelope, string $source, bool $process): ?int {

    if (Settings::get('lettermint_dev') !== TRUE) {
      return NULL;
    }
    if ($this->clientFactory->getWebhookSecret() === NULL) {
      return NULL;
    }

    $body = Json::encode($envelope);
    $request = $this->buildRequest($body, (string) ($envelope['event'] ?? ''));
    $request->attributes
      ->set(WebhookInspectorMiddleware::SOURCE_ATTRIBUTE, $source);
    $this->httpKernel->handle($request, HttpKernelInterface::SUB_REQUEST);

    $envelope_id = (string) $envelope['id'];
    $row_id = $this->requestLog->newestId($envelope_id);
    $stored_event = $process ? $this->loadUnprocessed($envelope_id) : NULL;
    if ($stored_event === NULL) {
      return $row_id;
    }
    try {
      $this->eventProcessor->process($stored_event);
    }
    catch (\Throwable) {
      // The recording dispatcher wrote the exception into the trace, the
      // event stays unprocessed and the queue retries it. No watchdog entry,
      // the message may hold personal data.
    }
    // For a duplicate delivery of an unprocessed event, the trace goes to the
    // row that stored the event.
    return $this->requestLog->newestId($envelope_id, TRUE) ?? $row_id;
  }

  /* Request and processing. */

  /**
   * Builds the signed request of a delivery.
   *
   * The scheme, host and base path of the current request are carried over,
   * so the sub-request resolves like a request to this site.
   */
  protected function buildRequest(string $body, string $event_type): Request {
    $current = $this->requestStack->getCurrentRequest();
    $base_url = '';
    $server = [];
    if ($current !== NULL) {
      $base_url = $current->getSchemeAndHttpHost() . $current->getBasePath();
      $server = array_filter([
        'SCRIPT_NAME' => $current->server->get('SCRIPT_NAME'),
        'SCRIPT_FILENAME' => $current->server->get('SCRIPT_FILENAME'),
      ]);
    }
    $uri = $base_url . WebhookInspectorMiddleware::PATH;
    $request = Request::create($uri, 'POST', [], [], [], $server, $body);
    $headers = $this->signedHeaders($body, $this->time->getCurrentTime());
    $headers['X-Lettermint-Event'] = $event_type;
    foreach ($headers as $name => $value) {
      $request->headers->set($name, $value);
    }
    return $request;
  }

  /**
   * Loads the stored event of an envelope, if it is not processed yet.
   */
  protected function loadUnprocessed(string $envelope_id): ?LettermintEventInterface {
    $stored_events = $this->entityTypeManager
      ->getStorage('lettermint_event')
      ->loadByProperties(['event_id' => $envelope_id]);
    $stored_event = reset($stored_events);
    if (!$stored_event instanceof LettermintEventInterface || $stored_event->isProcessed()) {
      return NULL;
    }
    return $stored_event;
  }

}
