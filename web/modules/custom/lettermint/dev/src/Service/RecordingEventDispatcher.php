<?php

namespace Drupal\lettermint_dev\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Site\Settings;
use Drupal\lettermint\Event\LettermintWebhookEventBase;
use Drupal\lettermint\Event\MessageClickedEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Records which listeners handled a webhook event and what they changed.
 *
 * Only the event processor gets this dispatcher. With the development gate
 * on, it calls the site dispatcher's listeners itself, in their order and
 * with their stopped propagation, and logs each one. Otherwise, and for any
 * other event, it hands the dispatch on unchanged.
 */
class RecordingEventDispatcher implements EventDispatcherInterface {

  public function __construct(
    protected EventDispatcherInterface $eventDispatcher,
    protected RequestLog $requestLog,
    protected RowSnapshots $rowSnapshots,
    protected TimeInterface $time,
  ) {}

  /**
   * Adds a listener to the site dispatcher.
   */
  public function addListener(string $event_name, callable $listener, int $priority = 0): void {
    $this->eventDispatcher->addListener($event_name, $listener, $priority);
  }

  /**
   * Adds a subscriber to the site dispatcher.
   */
  public function addSubscriber(EventSubscriberInterface $subscriber): void {
    $this->eventDispatcher->addSubscriber($subscriber);
  }

  /**
   * Removes a listener from the site dispatcher.
   */
  public function removeListener(string $event_name, callable $listener): void {
    $this->eventDispatcher->removeListener($event_name, $listener);
  }

  /**
   * Removes a subscriber from the site dispatcher.
   */
  public function removeSubscriber(EventSubscriberInterface $subscriber): void {
    $this->eventDispatcher->removeSubscriber($subscriber);
  }

  /**
   * Dispatches an event, recording the webhook events with the gate on.
   *
   * A listener's exception is recorded and rethrown, so the stored event
   * stays unprocessed and is retried, as without this module.
   */
  public function dispatch(object $event, ?string $event_name = NULL): object {

    if (!$event instanceof LettermintWebhookEventBase || Settings::get('lettermint_dev') !== TRUE) {
      return $this->eventDispatcher->dispatch($event, $event_name);
    }

    $event_name ??= $event::class;
    $before = $this->capture($event, FALSE);
    $listeners = [];
    $failed = FALSE;
    try {
      // The calling convention of Symfony's EventDispatcher::callListeners().
      foreach ($this->eventDispatcher->getListeners($event_name) as $listener) {
        if ($event->isPropagationStopped()) {
          break;
        }
        $started = hrtime(TRUE);
        try {
          $listener($event, $event_name, $this->eventDispatcher);
        }
        catch (\Throwable $exception) {
          $listeners[] = $this->listenerTrace($listener, $started, $exception);
          $failed = TRUE;
          throw $exception;
        }
        $listeners[] = $this->listenerTrace($listener, $started, NULL);
      }
    }
    finally {
      $this->record($event, $listeners, $before, $failed);
    }
    return $event;
  }

  /**
   * Gets the listeners of the site dispatcher.
   *
   * @return array<mixed>
   *   The listeners, sorted by priority.
   */
  public function getListeners(?string $event_name = NULL): array {
    return $this->eventDispatcher->getListeners($event_name);
  }

  /**
   * Gets the priority of a listener of the site dispatcher.
   */
  public function getListenerPriority(string $event_name, callable $listener): ?int {
    return $this->eventDispatcher->getListenerPriority($event_name, $listener);
  }

  /**
   * Checks whether the site dispatcher has listeners.
   */
  public function hasListeners(?string $event_name = NULL): bool {
    return $this->eventDispatcher->hasListeners($event_name);
  }

  /* Record. */

  /**
   * Captures the rows of an event, or none when that fails.
   *
   * A failure is swallowed for the same reason as in record(): the
   * recording must never change how the site processes the event.
   *
   * @return array<string, array<string, mixed>>
   *   The snapshot.
   */
  protected function capture(LettermintWebhookEventBase $event, bool $reload): array {
    try {
      return $this->rowSnapshots->capture($event, $reload);
    }
    catch (\Throwable) {
      return [];
    }
  }

  /**
   * Writes the trace and the snapshots to the newest log row of the envelope.
   *
   * A failure here is swallowed: it runs in a finally block, where it would
   * replace a listener's exception or turn a successful dispatch into a
   * failed one, and the recording must never change how the site processes
   * the event.
   *
   * @param \Drupal\lettermint\Event\LettermintWebhookEventBase $event
   *   The dispatched event.
   * @param array<int, array<string, mixed>> $listeners
   *   The traces of the called listeners.
   * @param array<string, array<string, mixed>> $before
   *   The snapshot before the dispatch.
   * @param bool $failed
   *   Whether a listener threw.
   */
  protected function record(LettermintWebhookEventBase $event, array $listeners, array $before, bool $failed): void {
    try {
      $trace = [
        'event_class' => $event::class,
        'message_id' => $event->getMessageEntityId(),
        'link_id' => $event instanceof MessageClickedEvent ? $event->getLinkId() : NULL,
        'listeners' => $listeners,
        'failed' => $failed,
        'processed_at' => $this->time->getCurrentTime(),
      ];
      $snapshots = ['before' => $before, 'after' => $this->capture($event, TRUE)];
      $this->requestLog
        ->setProcessing($event->getEventId(), $trace, $snapshots);
    }
    catch (\Throwable) {
      // See the method comment.
    }
  }

  /**
   * Builds the trace of a called listener.
   *
   * @return array<string, mixed>
   *   The name, the duration in milliseconds and the exception, if any.
   */
  protected function listenerTrace(callable $listener, int $started, ?\Throwable $exception): array {
    return [
      'name' => $this->listenerName($listener),
      'duration_ms' => round((hrtime(TRUE) - $started) / 1e6, 2),
      'exception' => $exception === NULL ? NULL : [
        'class' => $exception::class,
        'message' => $exception->getMessage(),
      ],
    ];
  }

  /**
   * Gets a readable name of a listener.
   */
  protected function listenerName(callable $listener): string {
    return match (TRUE) {
      $listener instanceof \Closure => 'Closure',
      is_array($listener) => (is_object($listener[0]) ? $listener[0]::class : $listener[0]) . '::' . $listener[1],
      is_object($listener) => $listener::class,
      default => $listener,
    };
  }

}
