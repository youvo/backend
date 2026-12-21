<?php

namespace Drupal\lettermint_checks\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Event\LettermintWebhook;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint_checks\CheckExpectation;
use Drupal\lettermint_checks\CheckResult;
use Drupal\lettermint_checks\Exception\CheckRefusedException;
use Drupal\lettermint_checks\Plugin\LettermintCheckScenario\LettermintCheckScenarioInterface;

/**
 * Starts check runs, records their webhook events and evaluates them.
 *
 * A run is a record in the expirable key-value store. It holds the
 * expectation of each message and the webhooks recorded for it as
 * objects, so evaluating it needs no plugin and no event query.
 */
class CheckRuns {

  /**
   * The key-value collection of the runs.
   */
  const string COLLECTION = 'lettermint_checks.runs';

  /**
   * The seconds a run is kept, like the messages.
   */
  const int EXPIRE = 30 * 86400;

  /**
   * The seconds a run waits for its events before it fails.
   *
   * Sending and processing the webhook events each wait for a cron run.
   */
  const int TIMEOUT = 15 * 60;

  public function __construct(
    protected LettermintClientFactory $clientFactory,
    protected AccountProxyInterface $currentUser,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected KeyValueExpirableFactoryInterface $keyValueExpirable,
    protected LockBackendInterface $lock,
    protected TimeInterface $time,
    protected UuidInterface $uuid,
  ) {}

  /**
   * Starts a run of a scenario.
   *
   * Refuses the run before anything is sent when the scenario misses
   * requirements or would send to an address outside the test addresses and
   * staff inboxes.
   *
   * @param \Drupal\lettermint_checks\Plugin\LettermintCheckScenario\LettermintCheckScenarioInterface $scenario
   *   The scenario.
   * @param array<string, mixed> $options
   *   The options of the run, such as a route or a staff recipient.
   *
   * @return string
   *   The run ID.
   *
   * @throws \Drupal\lettermint_checks\Exception\CheckRefusedException
   *   When the scenario misses requirements or a recipient isn't allowed.
   */
  public function start(LettermintCheckScenarioInterface $scenario, array $options): string {

    if ($scenario->requirements()) {
      throw new CheckRefusedException('The check scenario misses requirements.');
    }
    $recipients = $scenario->recipients($options);
    $allowed = $this->allowedRecipients();
    foreach ($recipients as $email) {
      if (!in_array(mb_strtolower($email), $allowed, TRUE)) {
        throw new CheckRefusedException('A check may send only to Lettermint test addresses and staff inboxes.');
      }
    }

    $run_id = $this->uuid->generate();
    $started_at = $this->time->getCurrentTime();
    $message_ids = $scenario->send($run_id, $options);

    $messages = [];
    $storage = $this->entityTypeManager->getStorage('lettermint_message');
    /** @var \Drupal\lettermint\Entity\LettermintMessageInterface $message */
    foreach ($storage->loadMultiple($message_ids) as $message_id => $message) {
      $messages[$message_id] = [
        'expectation' => $scenario->expectation($message),
        'received' => [],
      ];
    }

    $this->store()->setWithExpire($run_id, [
      'id' => $run_id,
      'scenario' => $scenario->getPluginId(),
      'label' => $scenario->label(),
      'manual' => $scenario->isManual(),
      'started_at' => $started_at,
      'uid' => (int) $this->currentUser->id(),
      'messages' => $messages,
    ], static::EXPIRE);

    return $run_id;
  }

  /**
   * Records a processed webhook event on the run of its message.
   *
   * Only test messages tagged "check" with a known run count; other messages
   * are ignored. The run is read and written under a lock, since the events
   * of one run may be processed at the same time.
   *
   * @param int $message_id
   *   The ID of the message the event belongs to.
   * @param string $event_id
   *   The ID of the stored event; an event is recorded once per message.
   * @param \Drupal\lettermint\Event\LettermintWebhook $webhook
   *   The webhook of the event.
   * @param int $time
   *   The time the event occurred.
   *
   * @throws \RuntimeException
   *   When the run stays locked; the event then stays unprocessed with the
   *   error, like any failed event.
   */
  public function record(int $message_id, string $event_id, LettermintWebhook $webhook, int $time): void {

    $storage = $this->entityTypeManager->getStorage('lettermint_message');
    $message = $storage->load($message_id);
    if (!$message instanceof LettermintMessageInterface) {
      return;
    }
    $run_id = $message->isTest() ? $message->getTag('check') : NULL;
    if ($run_id === NULL) {
      return;
    }

    $lock_name = static::COLLECTION . ':' . $run_id;
    if (!$this->lock->acquire($lock_name)) {
      $this->lock->wait($lock_name);
      if (!$this->lock->acquire($lock_name)) {
        throw new \RuntimeException('The check run is locked.');
      }
    }
    try {
      $this->addReceived($run_id, $message_id, [
        'event_id' => $event_id,
        'webhook' => $webhook,
        'time' => $time,
      ]);
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Loads a run.
   *
   * @return array<string, mixed>|null
   *   The run, or NULL when it is unknown or expired.
   */
  public function load(string $run_id): ?array {
    return $this->store()->get($run_id);
  }

  /**
   * Evaluates a run against the webhook events recorded on it.
   *
   * @throws \InvalidArgumentException
   *   When the run is unknown or expired.
   */
  public function evaluate(string $run_id): CheckResult {

    $run = $this->load($run_id);
    if ($run === NULL) {
      throw new \InvalidArgumentException('The check run is unknown or expired.');
    }

    $storage = $this->entityTypeManager->getStorage('lettermint_message');
    /** @var \Drupal\lettermint\Entity\LettermintMessageInterface[] $messages */
    $messages = $storage->loadMultiple(array_keys($run['messages']));

    $evaluated_messages = [];
    foreach ($run['messages'] as $message_id => $stored) {
      $expectation = $stored['expectation'];
      $webhooks = array_column($stored['received'], 'webhook');
      $message = $messages[$message_id] ?? NULL;
      $state = $this->messageState($message, $expectation);
      $evaluated_messages[$message_id] = [
        'received' => $stored['received'],
        'met' => $expectation->isMet($webhooks, $state),
      ];
    }

    $now = $this->time->getCurrentTime();
    $timed_out = $now >= $run['started_at'] + static::TIMEOUT;
    return CheckResult::fromMessages(
      $evaluated_messages,
      $run['manual'],
      $timed_out,
    );
  }

  /**
   * Gets the newest runs.
   *
   * @return list<array<string, mixed>>
   *   The runs, newest first.
   */
  public function recent(int $limit = 20): array {
    $runs = array_values($this->store()->getAll());
    usort(
      $runs,
      static fn (array $a, array $b) => $b['started_at'] <=> $a['started_at'],
    );
    return array_slice($runs, 0, $limit);
  }

  /**
   * Gets the check messages a suppression of an address can belong to.
   *
   * A suppression follows its bounce within the hour, so these are the
   * messages created in the hour before it occurred.
   *
   * @param string $email
   *   The suppressed address.
   * @param int $occurred_at
   *   The time the suppression occurred.
   *
   * @return int[]
   *   The IDs of the test messages tagged "check" to the address.
   */
  public function openMessageIds(string $email, int $occurred_at): array {
    $ids = $this->entityTypeManager
      ->getStorage('lettermint_message')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('email', mb_strtolower($email))
      ->condition('test', TRUE)
      ->condition('tags.name', 'check')
      ->condition('created', [$occurred_at - 3600, $occurred_at], 'BETWEEN')
      ->execute();
    return array_values(array_map(static fn ($id) => (int) $id, $ids));
  }

  /**
   * Gets the staff inboxes a check may send to.
   *
   * These are the current user's own address and the check recipients of the
   * settings that aren't Lettermint test addresses.
   *
   * @return string[]
   *   The addresses in lower case, without duplicates.
   */
  public function staffInboxes(): array {
    $inboxes = [
      (string) $this->currentUser->getEmail(),
      ...$this->clientFactory->getCheckRecipients(),
    ];
    $inboxes = array_map('mb_strtolower', array_filter($inboxes));
    $test_addresses = LettermintCheckScenarioInterface::TEST_ADDRESSES;
    return array_values(array_unique(array_diff($inboxes, $test_addresses)));
  }

  /**
   * Gets the addresses a check may send to.
   *
   * @return string[]
   *   The Lettermint test addresses and the staff inboxes, in lower case.
   */
  public function allowedRecipients(): array {
    return [
      ...LettermintCheckScenarioInterface::TEST_ADDRESSES,
      ...$this->staffInboxes(),
    ];
  }

  /* Recording. */

  /**
   * Adds a received event to a message of a run, once per event ID.
   *
   * The caller holds the lock of the run.
   *
   * @param string $run_id
   *   The run ID.
   * @param int $message_id
   *   The ID of the message.
   * @param array{event_id: string, webhook: \Drupal\lettermint\Event\LettermintWebhook, time: int} $received
   *   The received event.
   */
  protected function addReceived(string $run_id, int $message_id, array $received): void {

    $run = $this->load($run_id);
    if ($run === NULL || !isset($run['messages'][$message_id])) {
      return;
    }
    $event_ids = array_column($run['messages'][$message_id]['received'], 'event_id');
    if (in_array($received['event_id'], $event_ids, TRUE)) {
      return;
    }
    $run['messages'][$message_id]['received'][] = $received;

    // A run never outlives its messages.
    $now = $this->time->getCurrentTime();
    $expire = $run['started_at'] + static::EXPIRE - $now;
    $this->store()->setWithExpire($run_id, $run, $expire);
  }

  /* Evaluation. */

  /**
   * Gets the state of a message that an expectation tests.
   *
   * @param \Drupal\lettermint\Entity\LettermintMessageInterface|null $message
   *   The message, or NULL when it was deleted.
   * @param \Drupal\lettermint_checks\CheckExpectation $expectation
   *   The expectation of the message.
   *
   * @return array<string, mixed>
   *   The state, keyed like the conditions.
   */
  protected function messageState(?LettermintMessageInterface $message, CheckExpectation $expectation): array {

    if ($message === NULL) {
      return [];
    }

    $state = [];
    foreach ($expectation->stateKeys() as $key) {
      if ($message->hasField($key)) {
        $state[$key] = $message->get($key)->value;
      }
    }
    return $state;
  }

  /* Storage. */

  /**
   * Gets the key-value store of the runs.
   */
  protected function store(): KeyValueStoreExpirableInterface {
    return $this->keyValueExpirable->get(static::COLLECTION);
  }

}
