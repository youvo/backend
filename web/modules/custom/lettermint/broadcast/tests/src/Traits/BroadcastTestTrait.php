<?php

namespace Drupal\Tests\lettermint_broadcast\Traits;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Site\Settings;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_broadcast\BroadcastBuilderManager;
use Drupal\lettermint_broadcast\Service\BroadcastPayloads;
use Drupal\lettermint_broadcast\Service\BroadcastQueue;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\After;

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
   * The UUIDs of the messages the test created.
   *
   * @var string[]
   */
  protected array $messageUuids = [];

  /**
   * Sets the sending and team tokens; NULL removes a token.
   */
  protected function useTokens(?string $sending_token, ?string $team_token = NULL): void {
    $this->settingsBeforeBroadcast ??= Settings::getAll();
    $settings = $this->settingsBeforeBroadcast;
    $lettermint = is_array($settings['lettermint'] ?? NULL) ? $settings['lettermint'] : [];
    $lettermint['sending_token'] = $sending_token;
    $lettermint['team_token'] = $team_token;
    new Settings(['lettermint' => $lettermint] + $settings);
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
   * @param \GuzzleHttp\Psr7\Response[] $responses
   *   The responses of the Lettermint API; any further request fails.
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
      'first_attempt' => NULL,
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
    return new Response(200, ['Content-Type' => 'application/json'], Json::encode($results));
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
