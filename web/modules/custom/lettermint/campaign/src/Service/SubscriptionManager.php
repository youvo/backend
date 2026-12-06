<?php

namespace Drupal\lettermint_campaign\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint\Service\LettermintSync;
use Drupal\lettermint\Service\SuppressionMirror;
use Drupal\lettermint_campaign\Entity\Subscription;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Exception\SubscriptionRefusedException;
use Drupal\lettermint_campaign\Mailer\ConfirmationMailer;
use Drupal\user\UserInterface;
use Lettermint\Exceptions\ApiException;
use Lettermint\Exceptions\LettermintException;
use Psr\Log\LoggerInterface;

/**
 * Changes the consent of users to topics.
 *
 * Every way in goes through here: the block, the preference page, the confirm
 * link, JSON:API, the webhooks and staff edits. Only this service writes the
 * status and the consent fields of a subscription.
 *
 * What follows a change, the confirmation mail and lifting the unsubscribe
 * suppression at Lettermint, runs after the save in settle(), for the
 * manager's own saves and the routed ones alike.
 */
class SubscriptionManager {

  /**
   * The seconds after which a pending subscription gets one reminder.
   */
  const int REMIND_AFTER = 259200;

  /**
   * The seconds after which a pending subscription is deleted.
   */
  const int DELETE_AFTER = 2592000;

  /**
   * The most subscriptions one housekeeping run reminds or deletes.
   */
  const int HOUSEKEEPING_LIMIT = 500;

  public function __construct(
    protected LettermintClientFactory $clientFactory,
    protected ConfirmationMailer $confirmationMailer,
    protected ConsentTokens $consentTokens,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LettermintSync $lettermintSync,
    protected LoggerInterface $logger,
    protected SuppressionMirror $suppressionMirror,
    protected TimeInterface $time,
  ) {}

  /**
   * Subscribes a user to a topic.
   *
   * With double opt-in the subscription is pending until the user confirms
   * it by mail; subscribing again while pending sends the mail again. An
   * active subscription stays as it is.
   *
   * @throws \Drupal\lettermint_campaign\Exception\SubscriptionRefusedException
   *   When the user may not subscribe; see canSubscribe().
   */
  public function subscribe(AccountInterface $account, TopicInterface $topic, string $source): SubscriptionInterface {

    $uid = (int) $account->id();
    $subscription = Subscription::loadByUserAndTopic($uid, (string) $topic->id());
    if (!$this->canSubscribe($account, $topic, $source, $subscription)) {
      throw new SubscriptionRefusedException(sprintf('User %d may not subscribe to the topic "%s".', $uid, $topic->id()));
    }
    if ($subscription?->isSubscribed()) {
      return $subscription;
    }

    $subscription ??= Subscription::create([
      'user' => $uid,
      'topic' => $topic->id(),
    ]);
    $this->prepareSubscribe($subscription, $topic, $source);
    $subscription->markSavedByManager()->save();
    return $subscription;
  }

  /**
   * Confirms a pending subscription.
   *
   * @return bool
   *   TRUE when the subscription was pending and is now active.
   */
  public function confirm(SubscriptionInterface $subscription): bool {

    if ($subscription->getStatus() !== SubscriptionInterface::STATUS_PENDING) {
      return FALSE;
    }

    $subscription->setStatus(SubscriptionInterface::STATUS_SUBSCRIBED)
      ->setConfirmedAt($this->time->getCurrentTime())
      ->markSavedByManager()
      ->save();
    return TRUE;
  }

  /**
   * Unsubscribes a user from a topic.
   *
   * Without a subscription, or when it is already unsubscribed, nothing
   * changes, so the first source stays.
   *
   * A spam complaint is the exception: it always leaves an unsubscribed row
   * with the source "spam_complaint", so that the user can't subscribe again
   * themselves (see canSubscribe()). Without a row it creates one; on an
   * unsubscribed row it replaces the source and keeps the first time.
   */
  public function unsubscribe(AccountInterface $account, TopicInterface $topic, string $source): void {

    $uid = (int) $account->id();
    $subscription = Subscription::loadByUserAndTopic($uid, (string) $topic->id());
    $is_complaint = $source === SubscriptionInterface::SOURCE_SPAM_COMPLAINT;
    if ($subscription === NULL && !$is_complaint) {
      return;
    }
    $subscription ??= Subscription::create([
      'user' => $uid,
      'topic' => $topic->id(),
    ]);

    if ($subscription->getStatus() === SubscriptionInterface::STATUS_UNSUBSCRIBED) {
      if (!$is_complaint || $subscription->getSource() === $source) {
        return;
      }
      $subscription->setSource($source)->markSavedByManager()->save();
      return;
    }

    $this->prepareUnsubscribe($subscription, $source);
    $subscription->markSavedByManager()->save();
  }

  /**
   * Unsubscribes a user from every topic.
   */
  public function unsubscribeAll(AccountInterface $account, string $source): void {

    $storage = $this->entityTypeManager->getStorage('lettermint_subscription');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('user', $account->id())
      ->condition('status', SubscriptionInterface::STATUS_UNSUBSCRIBED, '<>')
      ->execute();

    foreach ($storage->loadMultiple($ids) as $subscription) {
      if (!$subscription instanceof SubscriptionInterface) {
        continue;
      }
      $this->prepareUnsubscribe($subscription, $source);
      $subscription->markSavedByManager()->save();
    }
  }

  /**
   * Reminds the pending subscriptions once to confirm, after 3 days.
   *
   * @return int
   *   The number of reminded subscriptions.
   */
  public function remindPending(int $now): int {

    $storage = $this->entityTypeManager->getStorage('lettermint_subscription');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('status', SubscriptionInterface::STATUS_PENDING)
      ->notExists('reminded_at')
      ->condition('subscribed_at', $now - static::REMIND_AFTER, '<=')
      ->range(0, static::HOUSEKEEPING_LIMIT)
      ->execute();

    $reminded = 0;
    foreach ($storage->loadMultiple($ids) as $subscription) {
      if (!$subscription instanceof SubscriptionInterface) {
        continue;
      }
      $this->sendConfirmation($subscription, TRUE);
      $subscription->setRemindedAt($now)->markSavedByManager()->save();
      $reminded++;
    }
    return $reminded;
  }

  /**
   * Deletes the subscriptions still pending after 30 days.
   *
   * @return int
   *   The number of deleted subscriptions.
   */
  public function deletePending(int $now): int {

    $storage = $this->entityTypeManager->getStorage('lettermint_subscription');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('status', SubscriptionInterface::STATUS_PENDING)
      ->condition('subscribed_at', $now - static::DELETE_AFTER, '<=')
      ->range(0, static::HOUSEKEEPING_LIMIT)
      ->execute();

    $storage->delete($storage->loadMultiple($ids));
    return count($ids);
  }

  /**
   * Turns a status write from outside the manager into its logic.
   *
   * A JSON:API write or a staff edit sets the status and saves. Before the
   * save, this makes "subscribed" a subscribe (pending with double opt-in)
   * and "unsubscribed" an unsubscribe, with their consent fields. The
   * subscription status constraint refuses the other writes first, so that
   * JSON:API answers them with a 422.
   *
   * @internal
   *   Only the presave hook calls this.
   *
   * @throws \Drupal\lettermint_campaign\Exception\SubscriptionRefusedException
   *   When the user or the topic can't be loaded, the status is not
   *   "subscribed" or "unsubscribed", or the user may not subscribe. The
   *   entity storage wraps it, so the caller of save() gets an
   *   \Drupal\Core\Entity\EntityStorageException.
   */
  public function applyStatusWrite(SubscriptionInterface $subscription, string $source): void {

    $original = $subscription->getOriginal();
    $status = $subscription->getStatus();
    if ($original instanceof SubscriptionInterface && $original->getStatus() === $status) {
      return;
    }
    $topic = $subscription->getTopic();
    $account = $subscription->get('user')->entity;
    if (!$topic instanceof TopicInterface || !$account instanceof UserInterface) {
      throw new SubscriptionRefusedException('A subscription needs an existing user and topic.');
    }

    if ($status === SubscriptionInterface::STATUS_UNSUBSCRIBED) {
      $this->prepareUnsubscribe($subscription, $source);
      return;
    }
    if ($status !== SubscriptionInterface::STATUS_SUBSCRIBED && $status !== '') {
      throw new SubscriptionRefusedException(sprintf('Only the subscription manager sets the status "%s".', $status));
    }
    if (!$this->canSubscribe($account, $topic, $source, $original)) {
      throw new SubscriptionRefusedException(sprintf('User %d may not subscribe to the topic "%s".', $account->id(), $topic->id()));
    }
    $this->prepareSubscribe($subscription, $topic, $source);
  }

  /**
   * Runs what follows a saved change of a subscription.
   *
   * A subscription that became pending, or was subscribed again while
   * pending, gets the confirmation mail. Within the same second a second
   * subscribe sends no second mail. A subscription that became active has
   * its unsubscribe suppression lifted at Lettermint.
   *
   * @internal
   *   Only the insert and update hooks call this, after every save.
   */
  public function settle(SubscriptionInterface $subscription): void {

    $original = $subscription->getOriginal();
    $status = $subscription->getStatus();
    $original_status = $original?->getStatus();

    $is_pending = $status === SubscriptionInterface::STATUS_PENDING;
    $was_pending = $original_status === SubscriptionInterface::STATUS_PENDING;
    $subscribed_again = $original instanceof SubscriptionInterface
      && $was_pending
      && $subscription->getSubscribedAt() > $original->getSubscribedAt();
    if ($is_pending && (!$was_pending || $subscribed_again)) {
      $this->sendConfirmation($subscription, FALSE);
    }

    $is_subscribed = $status === SubscriptionInterface::STATUS_SUBSCRIBED;
    $was_subscribed = $original_status === SubscriptionInterface::STATUS_SUBSCRIBED;
    if ($is_subscribed && !$was_subscribed) {
      $this->liftUnsubscribeSuppressions($subscription);
    }
  }

  /**
   * Checks whether a user may subscribe to a topic.
   *
   * The topic's "subscribe" access decides first. After a spam complaint
   * only staff may subscribe the user again: Lettermint lifts a complaint
   * suppression only after a review by its support.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user to subscribe.
   * @param \Drupal\lettermint_campaign\Entity\TopicInterface $topic
   *   The topic.
   * @param string $source
   *   The way of the change, one of the SOURCE_* constants.
   * @param \Drupal\lettermint_campaign\Entity\SubscriptionInterface|null $subscription
   *   The stored subscription of the user to the topic, if any.
   */
  public function canSubscribe(AccountInterface $account, TopicInterface $topic, string $source, ?SubscriptionInterface $subscription = NULL): bool {
    if (!$topic->access('subscribe', $account)) {
      return FALSE;
    }
    return $subscription?->getSource() !== SubscriptionInterface::SOURCE_SPAM_COMPLAINT
      || $source === SubscriptionInterface::SOURCE_STAFF;
  }

  /**
   * Checks whether a user receives a topic.
   */
  public function isSubscribed(AccountInterface $account, TopicInterface $topic): bool {
    $uid = (int) $account->id();
    $subscription = Subscription::loadByUserAndTopic($uid, (string) $topic->id());
    return $subscription?->isSubscribed() ?? FALSE;
  }

  /* Consent changes. */

  /**
   * Sets the consent fields of a subscribe, without saving.
   */
  protected function prepareSubscribe(SubscriptionInterface $subscription, TopicInterface $topic, string $source): void {

    $now = $this->time->getCurrentTime();
    $subscription->setSubscribedAt($now)
      ->setConsentVersion($topic->getConsentVersion())
      ->setSource($source);

    if ($topic->needsDoubleOptIn()) {
      $subscription->setStatus(SubscriptionInterface::STATUS_PENDING)
        ->setConfirmedAt(NULL)
        ->setRemindedAt(NULL);
      return;
    }
    $subscription->setStatus(SubscriptionInterface::STATUS_SUBSCRIBED)
      ->setConfirmedAt($now);
  }

  /**
   * Sets the consent fields of an unsubscribe, without saving.
   */
  protected function prepareUnsubscribe(SubscriptionInterface $subscription, string $source): void {
    $subscription->setStatus(SubscriptionInterface::STATUS_UNSUBSCRIBED)
      ->setUnsubscribedAt($this->time->getCurrentTime())
      ->setSource($source);
  }

  /* Follow-ups. */

  /**
   * Sends the mail with the confirm link to the user's current address.
   */
  protected function sendConfirmation(SubscriptionInterface $subscription, bool $reminder): void {

    $topic = $subscription->getTopic();
    $account = $subscription->get('user')->entity;
    if (!$topic instanceof TopicInterface || !$account instanceof UserInterface) {
      return;
    }

    $token = $this->consentTokens->confirmation($subscription);
    $confirm_url = Url::fromRoute('lettermint_campaign.confirm', ['token' => $token])
      ->setAbsolute()
      ->toString();
    $this->confirmationMailer
      ->sendConfirmation($account, $topic, $confirm_url, $reminder);
  }

  /**
   * Lifts the unsubscribe suppression of the topic's route at Lettermint.
   *
   * Looks up the user's current address in the suppression mirror. Only a
   * route-scoped "unsubscribe" suppression on the topic's route is deleted;
   * hard bounces, spam complaints and other routes stay. Suppressions name
   * the route by its Lettermint ID, which "drush lettermint:sync" maps from
   * the slug. Without that ID or a team token, or when Lettermint refuses,
   * the subscription stays active and the suppression stays at Lettermint.
   */
  protected function liftUnsubscribeSuppressions(SubscriptionInterface $subscription): void {

    $topic = $subscription->getTopic();
    $account = $subscription->get('user')->entity;
    if (!$topic instanceof TopicInterface || !$account instanceof UserInterface) {
      return;
    }

    $unsubscribes = [];
    $email = (string) $account->getEmail();
    foreach ($this->suppressionMirror->forEmail($email) as $suppression) {
      $is_unsubscribe = $suppression->getType() === 'email'
        && $suppression->getScope() === 'route'
        && $suppression->getReason() === 'unsubscribe';
      if ($is_unsubscribe) {
        $unsubscribes[] = $suppression;
      }
    }
    if ($unsubscribes === []) {
      return;
    }

    $route_id = $this->lettermintSync->getRouteId($topic->getRouteId());
    if ($route_id === NULL) {
      $this->logger
        ->warning('The subscription @subscription to the topic @topic is active, but its unsubscribe suppression may stay at Lettermint: the Lettermint ID of the route is unknown until "drush lettermint:sync" has run.', [
          '@subscription' => $subscription->id(),
          '@topic' => $topic->id(),
        ]);
      return;
    }
    $suppressions = [];
    foreach ($unsubscribes as $suppression) {
      if ($suppression->getRouteId() === $route_id) {
        $suppressions[] = $suppression;
      }
    }
    if ($suppressions === []) {
      return;
    }

    $client = $this->clientFactory->get();
    if ($client === NULL || !$this->clientFactory->hasTeamToken()) {
      $this->logger
        ->warning('The subscription @subscription to the topic @topic is active, but its unsubscribe suppression stays at Lettermint: no team token is set.', [
          '@subscription' => $subscription->id(),
          '@topic' => $topic->id(),
        ]);
      return;
    }

    foreach ($suppressions as $suppression) {
      $suppression_id = $suppression->getSuppressionId();
      try {
        $client->suppressions->delete($suppression_id);
      }
      catch (LettermintException $e) {
        $this->logLiftFailure($subscription, $topic, $e);
        continue;
      }
      $this->suppressionMirror->remove($suppression_id);
    }
  }

  /* Logging. */

  /**
   * Logs a failed deletion of an unsubscribe suppression.
   *
   * Logs the class, the HTTP status and the error code, never the message
   * of the API, which may name the address.
   */
  protected function logLiftFailure(SubscriptionInterface $subscription, TopicInterface $topic, LettermintException $e): void {
    $response = $e instanceof ApiException
      ? 'HTTP ' . $e->status . ', error code ' . ($e->errorCode ?? 'none')
      : 'no response';
    $this->logger
      ->error('Lifting the unsubscribe suppression of the subscription @subscription to the topic @topic failed: @class, @response.', [
        '@subscription' => $subscription->id(),
        '@topic' => $topic->id(),
        '@class' => $e::class,
        '@response' => $response,
      ]);
  }

}
