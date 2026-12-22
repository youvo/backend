<?php

namespace Drupal\youvo_lettermint\EventSubscriber;

use Drupal\creatives\Event\CreativeRegisterCompleteEvent;
use Drupal\creatives\Event\CreativeRegisterEvent;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Service\SubscriptionManager;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Subscribes new creatives to the newsletters they asked for at sign-up.
 *
 * The subscriptions stay pending until the creative follows the one-time
 * link of the registration mail, which proves the address.
 */
class RegistrationSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected SubscriptionManager $subscriptionManager,
  ) {}

  /**
   * Gets the handled events: the registration and its completion.
   *
   * @return array<class-string, array{0: string, 1?: int}>
   *   The handler method and priority of each event class.
   */
  public static function getSubscribedEvents(): array {
    return [
      CreativeRegisterEvent::class => ['onCreativeRegister', 0],
      CreativeRegisterCompleteEvent::class => ['onCreativeRegisterComplete'],
    ];
  }

  /**
   * Subscribes the creative to every topic and names them for the mail.
   *
   * Runs before the registration mail is sent with the priority -100.
   */
  public function onCreativeRegister(CreativeRegisterEvent $event): void {

    if (!$event->wantsNewsletter()) {
      return;
    }

    $subscriptions = $this->subscriptionManager->subscribeAll(
      $event->getCreative(),
      SubscriptionInterface::SOURCE_REGISTRATION,
    );
    $topic_labels = [];
    foreach ($subscriptions as $subscription) {
      $topic = $subscription->getTopic();
      if ($topic instanceof TopicInterface) {
        $topic_labels[] = (string) $topic->label();
      }
    }
    $event->setTopicLabels($topic_labels);
  }

  /**
   * Confirms the subscriptions of the registration.
   */
  public function onCreativeRegisterComplete(CreativeRegisterCompleteEvent $event): void {
    $this->subscriptionManager->confirmRegistration($event->getCreative());
  }

}
