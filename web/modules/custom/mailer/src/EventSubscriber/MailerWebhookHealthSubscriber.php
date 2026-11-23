<?php

namespace Drupal\mailer\EventSubscriber;

use Drupal\Core\State\StateInterface;
use Drupal\lettermint\Event\WebhookHealthEvent;
use Drupal\mailer\Mailer\LettermintMailerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Mails the site address when the kinds of webhook problems change.
 */
class MailerWebhookHealthSubscriber implements EventSubscriberInterface {

  /**
   * The State key of the kinds of problems the last mail was sent for.
   */
  const string STATE = 'mailer.webhook_health_kinds';

  /**
   * Constructs the subscriber.
   */
  public function __construct(
    protected LettermintMailerInterface $mailer,
    protected StateInterface $state,
  ) {}

  /**
   * Mails the problems when their kinds differ from the last mail.
   *
   * The details after the kind change on every run, for example the message of
   * an API error, so they do not count.
   */
  public function mail(WebhookHealthEvent $event): void {
    $problems = $event->getProblems();
    $kinds = [];
    foreach ($problems as $problem) {
      $kinds[] = strstr($problem, ':', TRUE) ?: $problem;
    }
    $kinds = array_values(array_unique($kinds));
    sort($kinds);
    if ($kinds === $this->state->get(static::STATE, [])) {
      return;
    }
    // A failed mail is sent again on the next change event.
    if ($this->mailer->notifyWebhookHealth($problems)) {
      $this->state->set(static::STATE, $kinds);
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [WebhookHealthEvent::class => ['mail', -100]];
  }

}
