<?php

namespace Drupal\logbook\EventSubscriber;

use Drupal\Component\EventDispatcher\Event;
use Drupal\correspondence\CorrespondenceInterface;
use Drupal\lettermint\Event\MessageFailedEvent;
use Drupal\lettermint\Event\MessageHardBouncedEvent;
use Drupal\lettermint\Event\MessagePolicyRejectedEvent;
use Drupal\lettermint\Event\MessageSuppressedEvent;
use Drupal\projects\ProjectInterface;

/**
 * Logbook subscriber that logs project mails which were not delivered.
 *
 * The log holds references only: never the recipient or the bounce reason.
 */
class LogbookMailBounceSubscriber extends LogbookSubscriberBase {

  const string LOG_PATTERN = 'mail_bounce';

  /**
   * Logs that a project mail was not delivered.
   */
  public function log(Event $event): void {

    /** @var \Drupal\lettermint\Event\MessageFailedEvent|\Drupal\lettermint\Event\MessageHardBouncedEvent|\Drupal\lettermint\Event\MessagePolicyRejectedEvent|\Drupal\lettermint\Event\MessageSuppressedEvent $event */
    $message = $event->getMessage();
    if (!$message) {
      return;
    }

    // The correspondence entry of a mail shares the UUID of its message.
    $entries = $this->entityTypeManager
      ->getStorage('correspondence')
      ->loadByProperties(['uuid' => $message->uuid()]);
    $entry = reset($entries);
    if (!$entry instanceof CorrespondenceInterface) {
      return;
    }
    $project = $entry->getParentEntity();
    if (!$project instanceof ProjectInterface || !$log = $this->createLog($event)) {
      return;
    }

    $organization = $project->getOwner();
    $log->setProject($project);
    $log->setOrganization($organization);
    if ($manager = $organization->getManager()) {
      $log->setManager($manager);
    }
    // The status comes from the event, not from the message: the accumulator
    // that updates the message may run after this subscriber.
    $log->setMisc([
      'correspondence' => $entry->uuid(),
      'subtype' => $entry->getSubtype(),
      'delivery_status' => substr($event->getType(), strlen('message.')),
    ]);
    $log->save();
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      MessageFailedEvent::class => 'log',
      MessageHardBouncedEvent::class => 'log',
      MessagePolicyRejectedEvent::class => 'log',
      MessageSuppressedEvent::class => 'log',
    ];
  }

}
