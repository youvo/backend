<?php

namespace Drupal\lettermint\Controller;

use Drupal\Core\Database\Connection;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Utility\Error;
use Drupal\lettermint\Service\EventStore;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint\Service\WebhookConfig;
use Drupal\lettermint\Service\WebhookStatus;
use Lettermint\Exceptions\WebhookVerificationException;
use Lettermint\Webhook;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Receives the webhook deliveries of Lettermint.
 *
 * The route is public, so the signature is the only protection. The
 * controller answers every request itself and never throws: the blocker mode
 * turns kernel exceptions into a 403, which Lettermint doesn't retry.
 *
 * Lettermint retries only some answers, such as 5xx, and gives up a delivery
 * on any other 4xx. A failed signature check therefore answers 503: after a
 * rotated secret, clock drift or a proxy that drops a header, the deliveries
 * arrive again once the cause is fixed. The same goes for the webhook switch:
 * while it is off, events are answered with 503, so Lettermint retries them
 * for about 14 hours; after about 72 hours of failures it disables the
 * webhook and the events of that time are lost. An event type the site
 * doesn't listen to is answered with 200 and dropped; the health check
 * reports the mismatch.
 */
class WebhookController implements ContainerInjectionInterface {

  /**
   * The largest accepted body, in bytes.
   */
  const int MAX_BODY_SIZE = 1048576;

  /**
   * The largest accepted age of a signature, in seconds.
   */
  const int TOLERANCE = 300;

  /**
   * The queue of stored events.
   */
  const string QUEUE = 'lettermint_event';

  public function __construct(
    protected LettermintClientFactory $clientFactory,
    protected Connection $database,
    protected EventStore $eventStore,
    protected LoggerInterface $logger,
    protected QueueFactory $queueFactory,
    protected WebhookConfig $webhookConfig,
    protected WebhookStatus $webhookStatus,
  ) {}

  /**
   * Creates the controller with its services.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('lettermint.client_factory'),
      $container->get('database'),
      $container->get('lettermint.event_store'),
      $container->get('logger.channel.lettermint'),
      $container->get('queue'),
      $container->get('lettermint.webhook_config'),
      $container->get('lettermint.webhook_status'),
    );
  }

  /**
   * Verifies a delivery, stores its event once and queues it.
   */
  public function receive(Request $request): Response {

    // The header spares reading a large body; the body length decides.
    if ((int) $request->headers->get('Content-Length', '0') > static::MAX_BODY_SIZE) {
      return new Response('', 413);
    }
    $body = $request->getContent();
    if (strlen($body) > static::MAX_BODY_SIZE) {
      return new Response('', 413);
    }

    $secret = $this->clientFactory->getWebhookSecret();
    if ($secret === NULL) {
      $this->logger
        ->error('Refused a Lettermint webhook delivery: no webhook secret is configured.');
      return new Response('', 503);
    }

    try {
      $payload = (new Webhook($secret, tolerance: static::TOLERANCE))->verify($body, $request->headers);
      $envelope = $payload->toArray();
      // A test proves that receiving works, but is no event of a message.
      if ($payload->event === 'webhook.test') {
        $this->webhookStatus->recordTest($envelope['data'] ?? []);
        return new Response('', 200);
      }
      // Lettermint can send a test of any event type, with fake data.
      if (($envelope['test'] ?? NULL) === TRUE) {
        return new Response('', 200);
      }
      if (!$this->webhookConfig->isEnabled()) {
        return new Response('', 503);
      }
      if (!$this->webhookConfig->accepts($payload->event)) {
        return new Response('', 200);
      }
      $this->storeAndQueue($envelope);
    }
    catch (WebhookVerificationException $e) {
      // The reason only; the body and headers may hold personal data.
      $this->logger
        ->warning('Rejected a Lettermint webhook delivery: @reason.', [
          '@reason' => $e->reason,
        ]);
      return new Response('', 503);
    }
    catch (\Throwable $e) {
      // A 500 makes Lettermint retry the delivery.
      Error::logException($this->logger, $e);
      return new Response('', 500);
    }

    return new Response('', 200);
  }

  /**
   * Stores an envelope once and queues its event, or does neither.
   *
   * An event that was stored but not queued would never be processed: the
   * retry of its delivery counts as a repeated one.
   *
   * @param array<string, mixed> $envelope
   *   The verified webhook envelope.
   */
  protected function storeAndQueue(array $envelope): void {
    $transaction = $this->database->startTransaction();
    try {
      $stored_event = $this->eventStore->storeOnce($envelope);
      if ($stored_event !== NULL) {
        $this->queueFactory
          ->get(static::QUEUE)
          ->createItem(['event' => (int) $stored_event->id()]);
      }
      $transaction->commitOrRelease();
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

}
