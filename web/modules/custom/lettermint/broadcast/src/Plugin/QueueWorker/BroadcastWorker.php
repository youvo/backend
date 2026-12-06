<?php

namespace Drupal\lettermint_broadcast\Plugin\QueueWorker;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint_broadcast\BroadcastBuilderManager;
use Drupal\lettermint_broadcast\Plugin\BroadcastBuilder\BroadcastBuilderInterface;
use Drupal\lettermint_broadcast\Service\BroadcastPayloads;
use Lettermint\Lettermint;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sends a batch of queued broadcast messages through Lettermint.
 *
 * Each message is built once, and its batch item is stored before the first
 * send attempt. Every later attempt resends the stored item with the same
 * idempotency key, so Lettermint sends a message at most once.
 *
 * @see \Drupal\lettermint_broadcast\Service\BroadcastQueue
 */
#[QueueWorker(
  id: 'lettermint_broadcast',
  title: new TranslatableMarkup('Lettermint broadcasts'),
  cron: ['time' => 60],
)]
class BroadcastWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected BroadcastBuilderManager $builderManager,
    protected LettermintClientFactory $clientFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LoggerInterface $logger,
    protected BroadcastPayloads $payloads,
    protected TimeInterface $time,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * Creates the worker.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('plugin.manager.lettermint_broadcast_builder'),
      $container->get('lettermint.client_factory'),
      $container->get('entity_type.manager'),
      $container->get('logger.channel.lettermint'),
      $container->get('lettermint_broadcast.payloads'),
      $container->get('datetime.time'),
    );
  }

  /**
   * Sends the messages of a queue item.
   *
   * @param array{messages: int[], builder: string, attempt: int, first_attempt: int|null, not_before: int} $data
   *   The item data, as BroadcastQueue documents it.
   */
  public function processItem($data): void {

    // Only a site with a sending token sends. Elsewhere the items wait.
    $client = $this->clientFactory->get();
    if ($client === NULL || !$this->clientFactory->hasSendingToken()) {
      throw new SuspendQueueException('Lettermint broadcasts need a sending token.');
    }

    $request_time = $this->time->getRequestTime();
    if ($data['not_before'] > $request_time) {
      throw new DelayedRequeueException($data['not_before'] - $request_time);
    }

    $batch = $this->prepareBatch($data['messages'], $data['builder']);
    if ($batch !== []) {
      $this->send($client, $batch, $data['first_attempt'] ?? $request_time);
    }
  }

  /**
   * Gets the batch items of the messages that are still to be sent.
   *
   * A message is sent while it is queued and has a recipient. Others were
   * canceled, settled by an earlier attempt or anonymized, and are skipped.
   *
   * @param int[] $message_ids
   *   The IDs of the messages.
   * @param string $builder_id
   *   The ID of the builder plugin for messages without a stored item.
   *
   * @return list<array{message: \Drupal\lettermint\Entity\LettermintMessageInterface, item: array<string, mixed>}>
   *   The messages with their batch items, in the order of the IDs.
   */
  protected function prepareBatch(array $message_ids, string $builder_id): array {

    /** @var \Drupal\lettermint\Entity\LettermintMessageInterface[] $messages */
    $messages = $this->entityTypeManager
      ->getStorage('lettermint_message')
      ->loadMultiple($message_ids);
    $sendable_messages = [];
    foreach ($messages as $message) {
      $queued = $message->getStatus() === LettermintMessageInterface::STATUS_QUEUED;
      if ($queued && $message->getEmail() !== NULL) {
        $sendable_messages[$message->uuid()] = $message;
      }
    }
    if ($sendable_messages === []) {
      return [];
    }

    // A stored item is sent as it is: only a message without one is built.
    $items = $this->payloads->getMultiple(array_keys($sendable_messages));
    $unbuilt_messages = array_diff_key($sendable_messages, $items);
    if ($unbuilt_messages !== []) {
      /** @var \Drupal\lettermint_broadcast\Plugin\BroadcastBuilder\BroadcastBuilderInterface $builder */
      $builder = $this->builderManager->createInstance($builder_id);
      foreach ($unbuilt_messages as $uuid => $message) {
        $item = $this->build($message, $builder);
        if ($item !== NULL) {
          $items[$uuid] = $item;
        }
      }
    }

    $batch = [];
    foreach ($sendable_messages as $uuid => $message) {
      if (isset($items[$uuid])) {
        $batch[] = ['message' => $message, 'item' => $items[$uuid]];
      }
    }
    return $batch;
  }

  /**
   * Builds and stores the batch item of a message.
   *
   * A builder that throws fails only this message.
   *
   * @return array<string, mixed>|null
   *   The batch item, or NULL when the builder failed.
   */
  protected function build(LettermintMessageInterface $message, BroadcastBuilderInterface $builder): ?array {

    if ($message->getIdempotencyKey() === NULL) {
      $message->set('idempotency_key', 'message-' . $message->uuid());
    }

    try {
      $content = $builder->build($message);
    }
    catch (\Throwable $e) {
      $message->markFailedToSend()->save();
      $this->logFailure($message, $e);
      return NULL;
    }

    // Saves the key and the tags the builder added before the first attempt.
    $message->save();
    $item = [
      'idempotency_key' => $message->getIdempotencyKey(),
      'route' => $message->getRouteId(),
      'from' => $content->from,
      'to' => [$message->getEmail()],
      'subject' => $content->subject,
      'html' => $content->html,
      'text' => $content->text,
      'metadata' => ['message' => $message->uuid()],
      'tags' => $message->getTags(),
      'settings' => [
        'track_opens' => $message->tracksOpens(),
        'track_clicks' => $message->tracksClicks(),
      ],
    ];
    $this->payloads->set($message->uuid(), $item);
    return $item;
  }

  /**
   * Logs a builder failure.
   *
   * Leaves out the exception message, which may contain the recipient or the
   * mail content.
   */
  protected function logFailure(LettermintMessageInterface $message, \Throwable $e): void {
    $this->logger
      ->error('Building the broadcast message @id failed: @class in @file:@line.', [
        '@id' => $message->id(),
        '@class' => $e::class,
        '@file' => $e->getFile(),
        '@line' => $e->getLine(),
      ]);
  }

  /**
   * Sends a batch and marks its messages accepted.
   *
   * @param \Lettermint\Lettermint $client
   *   The client with the sending token.
   * @param list<array{message: \Drupal\lettermint\Entity\LettermintMessageInterface, item: array<string, mixed>}> $batch
   *   The messages with their batch items.
   * @param int $first_attempt
   *   The time of the item's first send attempt, which a retry keeps.
   */
  protected function send(Lettermint $client, array $batch, int $first_attempt): void {

    $responses = $client->emails->sendBatch(array_column($batch, 'item'));

    $request_time = $this->time->getRequestTime();
    $uuids = [];
    foreach ($batch as $index => $entry) {
      $message_id = $responses[$index]->message_id;
      $entry['message']->markAccepted($message_id, $request_time)->save();
      $uuids[] = $entry['message']->uuid();
    }
    $this->payloads->delete($uuids);
  }

}
