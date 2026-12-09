<?php

namespace Drupal\lettermint_dev\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Entity\EntityTypeManagerInterface;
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
  public function sign(string $body, int $time): array {
    $secret = (string) $this->clientFactory->getWebhookSecret();
    return [
      'Content-Type' => 'application/json',
      'X-Lettermint-Delivery' => (string) $time,
      'X-Lettermint-Signature' => 't=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $body, $secret),
    ];
  }

  /**
   * Sends an envelope through the full request path of this site.
   *
   * The delivery runs as a sub-request, so the controller, its checks and the
   * request log act as for a real delivery.
   *
   * @param array<string, mixed> $envelope
   *   The envelope.
   * @param string $source
   *   The source the log shows, such as "compose" or "replay".
   * @param bool $process
   *   Whether to process the stored event straight away, ignoring whether the
   *   site processes this type on arrival.
   *
   * @return int|null
   *   The ID of the log row, or NULL without a webhook secret or when nothing
   *   was logged.
   */
  public function send(array $envelope, string $source, bool $process): ?int {

    if ($this->clientFactory->getWebhookSecret() === NULL) {
      return NULL;
    }

    $body = Json::encode($envelope);
    $request = $this->buildRequest($body, (string) ($envelope['event'] ?? ''));
    $attributes = $request->attributes;
    $attributes->set(WebhookInspectorMiddleware::SOURCE_ATTRIBUTE, $source);
    $this->httpKernel->handle($request, HttpKernelInterface::SUB_REQUEST);

    $envelope_id = $envelope['id'] ?? NULL;
    if (!is_string($envelope_id)) {
      return NULL;
    }
    $row_id = $this->requestLog->newestId($envelope_id);
    if ($process) {
      $this->processStored($envelope_id);
    }
    return $row_id;
  }

  /* Request and processing. */

  /**
   * Builds the signed request of a delivery.
   *
   * The scheme and host of the current request are carried over, so the
   * sub-request resolves like a request to this site.
   */
  protected function buildRequest(string $body, string $event_type): Request {
    $current = $this->requestStack->getCurrentRequest();
    $base_url = $current?->getSchemeAndHttpHost() ?? '';
    $request = Request::create($base_url . WebhookInspectorMiddleware::PATH, 'POST', [], [], [], [], $body);
    $headers = $this->sign($body, $this->time->getCurrentTime());
    $headers['X-Lettermint-Event'] = $event_type;
    foreach ($headers as $name => $value) {
      $request->headers->set($name, $value);
    }
    return $request;
  }

  /**
   * Processes the stored event of an envelope, if there is one.
   */
  protected function processStored(string $envelope_id): void {
    $stored_events = $this->entityTypeManager
      ->getStorage('lettermint_event')
      ->loadByProperties(['event_id' => $envelope_id]);
    $stored_event = reset($stored_events);
    if ($stored_event instanceof LettermintEventInterface) {
      $this->eventProcessor->process($stored_event);
    }
  }

}
