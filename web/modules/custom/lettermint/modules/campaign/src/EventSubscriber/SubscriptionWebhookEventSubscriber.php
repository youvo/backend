<?php

namespace Drupal\lettermint_campaign\EventSubscriber;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRouteInterface;
use Drupal\lettermint\Event\MessageSpamComplaintEvent;
use Drupal\lettermint\Event\MessageUnsubscribedEvent;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Service\SubscriptionManager;
use Drupal\user\UserInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Follows Lettermint's hosted unsubscribe and spam complaints in topics.
 *
 * A broadcast message unsubscribes its user from every topic on its route.
 * After day 30 the message no longer names its user; then the user is the
 * one whose current address is the event's recipient.
 *
 * Test messages are ignored. They go to the sender or a check recipient,
 * whose address can belong to any user, and a click on their unsubscribe
 * link is part of checking the mail. Lettermint still suppresses the
 * address on the route, so the route's later mails to it are suppressed
 * until that suppression is removed at Lettermint.
 */
class SubscriptionWebhookEventSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected SubscriptionManager $subscriptionManager,
  ) {}

  /**
   * Gets the handled events.
   *
   * @return array<class-string, string>
   *   The handler method of each event class.
   */
  public static function getSubscribedEvents(): array {
    return [
      MessageUnsubscribedEvent::class => 'onUnsubscribed',
      MessageSpamComplaintEvent::class => 'onSpamComplaint',
    ];
  }

  /**
   * Unsubscribes the user after Lettermint's hosted unsubscribe.
   */
  public function onUnsubscribed(MessageUnsubscribedEvent $event): void {
    $message = $event->getMessage();
    $recipient = $event->getRecipient();
    $this->unsubscribe($message, $recipient, SubscriptionInterface::SOURCE_UNSUBSCRIBE);
  }

  /**
   * Unsubscribes the user after a spam complaint.
   */
  public function onSpamComplaint(MessageSpamComplaintEvent $event): void {
    $message = $event->getMessage();
    $recipient = $event->getRecipient();
    $this->unsubscribe($message, $recipient, SubscriptionInterface::SOURCE_SPAM_COMPLAINT);
  }

  /* Unsubscribe. */

  /**
   * Unsubscribes the recipient of a broadcast message from its route.
   */
  protected function unsubscribe(?LettermintMessageInterface $message, ?string $recipient, string $source): void {

    if (!$message instanceof LettermintMessageInterface) {
      return;
    }
    if ($message->getMessageType() !== LettermintRouteInterface::ROUTE_TYPE_BROADCAST || $message->isTest()) {
      return;
    }
    $account = $this->loadUser($message, $recipient);
    if (!$account instanceof UserInterface) {
      return;
    }

    $topics = $this->entityTypeManager
      ->getStorage('lettermint_topic')
      ->loadByProperties(['route' => $message->getRouteSlug()]);
    foreach ($topics as $topic) {
      if ($topic instanceof TopicInterface) {
        $this->subscriptionManager->unsubscribe($account, $topic, $source);
      }
    }
  }

  /**
   * Loads the user of a message, or the one with the recipient's address.
   *
   * The address is compared case-insensitively. The database narrows the
   * candidates, and PHP compares exactly, because a collation may also
   * ignore accents. More than one match gives no user.
   */
  protected function loadUser(LettermintMessageInterface $message, ?string $recipient): ?UserInterface {

    $storage = $this->entityTypeManager->getStorage('user');
    $uid = $message->getUserId();
    if ($uid !== NULL) {
      $account = $storage->load($uid);
      return $account instanceof UserInterface ? $account : NULL;
    }
    if ($recipient === NULL || $recipient === '') {
      return NULL;
    }

    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('mail', $this->database->escapeLike($recipient), 'LIKE')
      ->execute();
    $matches = [];
    $address = mb_strtolower($recipient);
    foreach ($storage->loadMultiple($ids) as $account) {
      $is_match = $account instanceof UserInterface
        && mb_strtolower((string) $account->getEmail()) === $address;
      if ($is_match) {
        $matches[] = $account;
      }
    }
    return count($matches) === 1 ? reset($matches) : NULL;
  }

}
