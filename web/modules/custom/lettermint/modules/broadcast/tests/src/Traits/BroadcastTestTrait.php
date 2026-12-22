<?php

namespace Drupal\Tests\lettermint_broadcast\Traits;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Core\Site\Settings;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_broadcast\BroadcastBuilderManager;
use Drupal\lettermint_broadcast\Service\BroadcastPayloads;
use Drupal\lettermint_broadcast\Service\BroadcastQueue;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\After;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Runs the broadcast worker on a mock client and a test builder.
 *
 * The test's container, with the client factory and the stub builder manager,
 * is rebuilt for every test, so only the process-wide settings need restoring.
 */
trait BroadcastTestTrait {

  /**
   * The settings before the first change of the tokens.
   *
   * @var array<string, mixed>|null
   */
  protected ?array $settingsBeforeBroadcast = NULL;

  /**
   * The requests and responses of the mock client.
   *
   * @var array<int, array{request: \Psr\Http\Message\RequestInterface}>
   */
  protected array $history = [];

  /**
   * The builder that the stub builder manager returns.
   */
  protected TestBroadcastBuilder $builder;

  /**
   * The data of the items the worker queued again, in call order.
   *
   * @var array<int, array<string, mixed>>
   */
  protected array $requeuedItems = [];

  /**
   * The entries logged to the lettermint channel.
   *
   * @var array<int, array{level: mixed, message: string, context: array<string, mixed>}>
   */
  protected array $logRecords = [];

  /**
   * The UUIDs of the messages the test created.
   *
   * @var string[]
   */
  protected array $messageUuids = [];

  /**
   * Sets the sending and team tokens; NULL removes a token.
   *
   * Also drops the local delivery of test messages, which a local settings
   * file may switch on.
   */
  protected function useTokens(?string $sending_token, ?string $team_token = NULL): void {
    $this->settingsBeforeBroadcast ??= Settings::getAll();
    $settings = $this->settingsBeforeBroadcast;
    $lettermint = is_array($settings['lettermint'] ?? NULL) ? $settings['lettermint'] : [];
    $lettermint['sending_token'] = $sending_token;
    $lettermint['team_token'] = $team_token;
    unset($lettermint['deliver_tests_locally']);
    new Settings(['lettermint' => $lettermint] + $settings);
  }

  /**
   * Removes the tokens and delivers test messages through the site's mailer.
   */
  protected function useLocalTestDelivery(): void {
    $this->useTokens(NULL);
    $settings = Settings::getAll();
    $settings['lettermint']['deliver_tests_locally'] = TRUE;
    new Settings($settings);
  }

  /**
   * Restores the settings from before useTokens().
   *
   * Runs after every test, also when the test's cleanup fails.
   */
  #[After]
  public function restoreBroadcastSettings(): void {
    if ($this->settingsBeforeBroadcast !== NULL) {
      new Settings($this->settingsBeforeBroadcast);
      $this->settingsBeforeBroadcast = NULL;
    }
  }

  /**
   * Lets the client factory answer with the given responses only.
   *
   * @param array<int, \GuzzleHttp\Psr7\Response|\Closure> $responses
   *   The responses of the Lettermint API, or steps from timeoutResponse();
   *   any further request fails.
   */
  protected function useResponses(array $responses): void {
    $handler_stack = HandlerStack::create(new MockHandler($responses));
    $handler_stack->push(Middleware::history($this->history));
    $http_client = new Client(['handler' => $handler_stack]);
    $this->container
      ->get('lettermint.client_factory')
      ->useHttpClient($http_client);
  }

  /**
   * Puts a stub builder manager that returns the test builder in place.
   */
  protected function useTestBuilder(): void {
    $this->builder = new TestBroadcastBuilder();
    $builder_manager = $this->createMock(BroadcastBuilderManager::class);
    $builder_manager->method('createInstance')->willReturn($this->builder);
    $this->container
      ->set('plugin.manager.lettermint_broadcast_builder', $builder_manager);
  }

  /**
   * Puts a queue double in place that records the items queued again.
   *
   * The site's real queue is never touched.
   */
  protected function useRecordingQueue(): void {
    $record = function (array $message_ids, string $builder_id, int $attempt = 0, int $not_before = 0): void {
      foreach (array_chunk($message_ids, BroadcastQueue::BATCH_SIZE) as $batch) {
        $this->requeuedItems[] = [
          'messages' => $batch,
          'builder' => $builder_id,
          'attempt' => $attempt,
          'not_before' => $not_before,
        ];
      }
    };
    $queue = $this->createMock(BroadcastQueue::class);
    $queue->method('enqueue')->willReturnCallback($record);
    $this->container->set('lettermint_broadcast.queue', $queue);
  }

  /**
   * Records every entry logged to the lettermint channel.
   */
  protected function captureLogs(): void {

    $record = function (array $record): void {
      $this->logRecords[] = $record;
    };

    $logger = $this->container->get('logger.channel.lettermint');
    $logger->addLogger(new class($record) implements LoggerInterface {

      use RfcLoggerTrait;

      public function __construct(
        protected \Closure $record,
      ) {}

      /**
       * Records the log entry.
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        ($this->record)(['level' => $level, 'message' => (string) $message, 'context' => $context]);
      }

    });
  }

  /**
   * Gets the logged errors with their placeholders filled in.
   *
   * @return string[]
   *   The error messages.
   */
  protected function loggedErrors(): array {
    $errors = [];
    foreach ($this->logRecords as $record) {
      if ($record['level'] === RfcLogLevel::ERROR) {
        $placeholders = array_filter($record['context'], static fn ($key) => str_starts_with($key, '@'), ARRAY_FILTER_USE_KEY);
        $errors[] = strtr($record['message'], $placeholders);
      }
    }
    return $errors;
  }

  /**
   * Creates a queued broadcast message and marks it for cleanup.
   *
   * @param array<string, mixed> $values
   *   Values that replace the defaults.
   */
  protected function createMessage(array $values = []): LettermintMessageInterface {
    $message = LettermintMessage::create($values + [
      'message_type' => 'broadcast',
      'route' => 'broadcast-test',
      'email' => 'Broadcast.Test+' . $this->randomMachineName() . '@Example.org',
      'idempotency_key' => 'test-' . $this->randomMachineName(16),
      'track_opens' => TRUE,
      'track_clicks' => FALSE,
    ]);
    $message->addTag('campaign', 'spring_2026');
    $message->save();
    $this->markEntityForCleanup($message);
    $this->messageUuids[] = $message->uuid();
    return $message;
  }

  /**
   * Stores a batch item for a message, as an earlier attempt would have.
   */
  protected function storePayload(LettermintMessageInterface $message): void {
    $this->container
      ->get(BroadcastPayloads::class)
      ->set($message->uuid(), [
        'idempotency_key' => $message->getIdempotencyKey(),
        'route' => $message->getRouteSlug(),
        'from' => 'Broadcast Test <broadcast@example.org>',
        'to' => [$message->getEmail()],
        'subject' => 'Stored ' . $message->id(),
        'html' => '<p>Stored ' . $message->id() . '</p>',
        'text' => 'Stored ' . $message->id(),
        'metadata' => ['message' => $message->uuid()],
        'tags' => $message->getTags(),
      ]);
  }

  /**
   * Gets the stored batch items of the test's messages, keyed by UUID.
   *
   * @return array<string, array<string, mixed>>
   *   The stored batch items.
   */
  protected function storedPayloads(): array {
    return $this->container
      ->get(BroadcastPayloads::class)
      ->getMultiple($this->messageUuids);
  }

  /**
   * Processes a hand-built queue item with a new worker.
   *
   * @param int[] $message_ids
   *   The IDs of the messages.
   * @param array<string, mixed> $data
   *   Item data that replaces the defaults.
   */
  protected function processItem(array $message_ids, array $data = []): void {
    $worker = $this->container
      ->get('plugin.manager.queue_worker')
      ->createInstance(BroadcastQueue::QUEUE);
    $worker->processItem($data + [
      'messages' => $message_ids,
      'builder' => 'test_builder',
      'attempt' => 0,
      'not_before' => 0,
    ]);
  }

  /**
   * Builds a /send/batch response with one result per message ID.
   *
   * @param string[] $message_ids
   *   The Lettermint message IDs, in batch order.
   */
  protected function batchResponse(array $message_ids): Response {
    $results = [];
    foreach ($message_ids as $message_id) {
      $results[] = ['message_id' => $message_id, 'status' => 'pending'];
    }
    return new Response(202, ['Content-Type' => 'application/json'], Json::encode($results));
  }

  /**
   * Builds an API error response.
   *
   * @param int $status
   *   The HTTP status.
   * @param string $message
   *   The error message.
   * @param array<string, mixed> $details
   *   The error details, such as `accepted`.
   * @param array<string, string> $headers
   *   Further headers.
   */
  protected function errorResponse(int $status, string $message, array $details = [], array $headers = []): Response {
    $body = [
      'error' => [
        'code' => 'TEST_ERROR',
        'message' => $message,
        'details' => $details,
      ],
    ];
    return new Response($status, $headers + ['Content-Type' => 'application/json'], Json::encode($body));
  }

  /**
   * Builds a mock handler step that times out.
   */
  protected function timeoutResponse(): \Closure {
    return static fn (RequestInterface $request) => new ConnectException('Operation timed out', $request);
  }

  /**
   * Gets the decoded body of a recorded request.
   *
   * @return array<int, array<string, mixed>>
   *   The batch items.
   */
  protected function requestItems(int $index): array {
    return Json::decode((string) $this->history[$index]['request']->getBody());
  }

  /**
   * Reloads a message from the database.
   */
  protected function reloadMessage(LettermintMessageInterface $message): LettermintMessageInterface {
    $stored_message = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_message')
      ->loadUnchanged($message->id());
    $this->assertInstanceOf(LettermintMessageInterface::class, $stored_message);
    return $stored_message;
  }

  /**
   * Deletes the stored payloads of the test's messages.
   *
   * Call it in tearDown() before the parent's, while the container exists.
   */
  protected function deleteBroadcastPayloads(): void {
    $this->container
      ->get(BroadcastPayloads::class)
      ->delete($this->messageUuids);
  }

}
