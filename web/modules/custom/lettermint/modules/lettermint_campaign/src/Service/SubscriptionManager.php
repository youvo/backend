<?php

namespace Drupal\lettermint_campaign\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint\Service\LettermintSync;
use Drupal\lettermint\Service\MailRenderContext;
use Drupal\lettermint\Service\SuppressionMirror;
use Drupal\lettermint_campaign\Entity\Subscription;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\Topic;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Exception\SubscriptionRefusedException;
use Drupal\user\UserInterface;
use Lettermint\Exceptions\ApiException;
use Lettermint\Exceptions\LettermintException;
use Psr\Log\LoggerInterface;

/**
 * Changes the consent of users to topics.
 *
 * Every way in goes through here: the block, the preference page, the
 * confirmation link, JSON:API, the webhook events, staff edits, the site's
 * registration and a one-time import of earlier consent. Only this service
 * writes the status and the consent fields of a subscription.
 *
 * The confirmation mail follows a change after the save, for the manager's
 * own saves and the routed ones alike, once the save's transaction is
 * committed; see sendDueConfirmation().
 *
 * Each consent change is saved as a new revision of the subscription, so the
 * revisions are the consent history: a subscribe after an unsubscribe keeps
 * the earlier confirmation and source in their revision. Reminders and the
 * housekeeping of pending rows change the current revision in place.
 *
 * An unsubscribe suppression at Lettermint is lifted only after the address
 * has proven itself: when the user's current address has one on the topic's
 * route, a subscribe always goes through double opt-in, and only confirm()
 * lifts it. Otherwise anyone who put someone else's address on their account
 * could lift that person's unsubscribe.
 *
 * A subscribe with the source "registration" is confirmed by the site's own
 * address check instead of the confirmation mail: it stays pending without
 * a mail or a reminder until the site calls confirmRegistration().
 */
class SubscriptionManager {

  /**
   * The seconds after which a pending subscription gets one reminder.
   */
  const int REMIND_AFTER = 3 * 86400;

  /**
   * The seconds after which a pending subscription without reminder ends.
   *
   * That is when the reminder's link would have expired. A reminded one
   * ends when the reminder's link expires. One from the registration of a
   * user who never logged in doesn't end; see endPending().
   */
  const int END_AFTER = self::REMIND_AFTER + ConsentTokens::CONFIRMATION_LIFETIME;

  /**
   * The most subscriptions one housekeeping run reminds or ends.
   */
  const int HOUSEKEEPING_LIMIT = 500;

  public function __construct(
    protected LettermintClientFactory $clientFactory,
    protected ConfirmationMailerInterface $confirmationMailer,
    protected ConsentTokens $consentTokens,
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LettermintSync $lettermintSync,
    protected LoggerInterface $logger,
    protected MailRenderContext $renderContext,
    protected SuppressionMirror $suppressionMirror,
    protected TimeInterface $time,
  ) {}

  /**
   * Subscribes a user to a topic.
   *
   * With double opt-in the subscription is pending until the user confirms
   * it by mail; subscribing again while pending sends the mail again. An
   * unsubscribe suppression of the user's address on the topic's route
   * makes it pending also on a topic without double opt-in, whatever the
   * source. With the source "registration" it is always pending, without a
   * confirmation mail, until confirmRegistration(). An active subscription
   * stays as it is.
   *
   * @throws \Drupal\lettermint_campaign\Exception\SubscriptionRefusedException
   *   When the user may not subscribe; see canSubscribe().
   */
  public function subscribe(AccountInterface $account, TopicInterface $topic, string $source): SubscriptionInterface {

    $uid = (int) $account->id();
    $subscription = Subscription::loadByUserAndTopic($uid, (string) $topic->id());
    if ($subscription?->isSubscribed()) {
      return $subscription;
    }
    if (!$this->canSubscribe($account, $topic, $source)) {
      throw new SubscriptionRefusedException(sprintf('User %d may not subscribe to the topic "%s".', $uid, $topic->id()));
    }

    $subscription ??= Subscription::create([
      'user' => $uid,
      'topic' => $topic->id(),
    ]);
    $this->prepareSubscribe($subscription, $topic, $account, $source);
    $subscription->markSavedByManager()->save();
    return $subscription;
  }

  /**
   * Records a consent the user gave elsewhere, such as on an earlier system.
   *
   * Creates an active subscription with the given times, the topic's current
   * consent version and the source, without a mail. It neither checks
   * canSubscribe() nor lifts a suppression at Lettermint: the caller is
   * responsible for importing only consent that was really given. A user who
   * already has a subscription to the topic, in any status, keeps it.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user who gave the consent.
   * @param \Drupal\lettermint_campaign\Entity\TopicInterface $topic
   *   The topic.
   * @param string $source
   *   The way of the consent, such as SubscriptionInterface::SOURCE_MIGRATION.
   * @param int $subscribed_at
   *   The time the user subscribed.
   * @param int|null $confirmed_at
   *   The time the user confirmed, or NULL when no confirmation is known.
   *
   * @return \Drupal\lettermint_campaign\Entity\SubscriptionInterface|null
   *   The new subscription, or NULL when the user already had one.
   */
  public function import(AccountInterface $account, TopicInterface $topic, string $source, int $subscribed_at, ?int $confirmed_at): ?SubscriptionInterface {

    $uid = (int) $account->id();
    if (Subscription::loadByUserAndTopic($uid, (string) $topic->id()) !== NULL) {
      return NULL;
    }

    $subscription = Subscription::create([
      'user' => $uid,
      'topic' => $topic->id(),
    ]);
    $this->startConsentRevision($subscription);
    $subscription->setStatus(SubscriptionInterface::STATUS_SUBSCRIBED)
      ->setSubscribedAt($subscribed_at)
      ->setConfirmedAt($confirmed_at)
      ->setConsentVersion($topic->getConsentVersion())
      ->setSource($source)
      ->markSavedByManager()
      ->save();
    return $subscription;
  }

  /**
   * Confirms a pending subscription.
   *
   * The confirmed address has proven itself, so the unsubscribe suppression
   * of the topic's route is lifted at Lettermint.
   *
   * @return bool
   *   TRUE when the subscription was pending and is now active.
   */
  public function confirm(SubscriptionInterface $subscription): bool {

    if ($subscription->getStatus() !== SubscriptionInterface::STATUS_PENDING) {
      return FALSE;
    }

    $this->startConsentRevision($subscription);
    $subscription->setStatus(SubscriptionInterface::STATUS_SUBSCRIBED)
      ->setConfirmedAt($this->time->getCurrentTime())
      ->markSavedByManager()
      ->save();
    $this->liftUnsubscribeSuppressions($subscription);
    return TRUE;
  }

  /**
   * Unsubscribes a user from a topic.
   *
   * Without a subscription, or when it is already unsubscribed, nothing
   * changes, so the first source stays.
   *
   * A spam complaint is the exception: it always leaves an unsubscribed row
   * with the source "spam_complaint", as a record of the complaint. Without
   * a row it creates one; on an unsubscribed row it replaces the source and
   * keeps the first time. The record doesn't refuse a later subscribe; the
   * complaint suppression at Lettermint does (see canSubscribe()).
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
      $this->startConsentRevision($subscription);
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
   * Subscribes a user to every topic they may subscribe to.
   *
   * A topic the user is subscribed to or pending on stays as it is and sends
   * no second confirmation mail. offeredTopics() already leaves out the
   * topics the user may not subscribe to (see canSubscribe()), so none is
   * refused.
   *
   * @return array<string, \Drupal\lettermint_campaign\Entity\SubscriptionInterface>
   *   The user's subscriptions to the offered topics, by topic ID.
   */
  public function subscribeAll(AccountInterface $account, string $source): array {
    $uid = (int) $account->id();
    $subscriptions = [];
    foreach ($this->offeredTopics($account, $source) as $topic_id => $offered) {
      if ($offered['status'] !== '') {
        $subscriptions[$topic_id] = Subscription::loadByUserAndTopic($uid, (string) $topic_id);
        continue;
      }
      $subscriptions[$topic_id] = $this->subscribe($account, $offered['topic'], $source);
    }
    return array_filter($subscriptions);
  }

  /**
   * Confirms the user's pending subscriptions from the registration.
   *
   * Call it once the site has proven the user's address, such as through the
   * one-time link of its registration mail. Each goes through confirm(), so
   * the unsubscribe suppression of the topic's route is lifted. Pending
   * subscriptions of other sources stay pending.
   *
   * @return int
   *   The number of confirmed subscriptions.
   */
  public function confirmRegistration(AccountInterface $account): int {

    $storage = $this->entityTypeManager->getStorage('lettermint_subscription');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('user', $account->id())
      ->condition('status', SubscriptionInterface::STATUS_PENDING)
      ->condition('source', SubscriptionInterface::SOURCE_REGISTRATION)
      ->execute();

    $confirmed = 0;
    foreach ($storage->loadMultiple($ids) as $subscription) {
      if ($subscription instanceof SubscriptionInterface && $this->confirm($subscription)) {
        $confirmed++;
      }
    }
    return $confirmed;
  }

  /**
   * Subscribes to the newly checked offered topics, unsubscribes the others.
   *
   * Only the boxes the user changed count, so an untouched box doesn't undo a
   * change made elsewhere since the form was opened; the topic is returned as
   * kept, so that the form can tell. Of the changed boxes, only the
   * differences go to subscribe() and unsubscribe(): a checked topic that is
   * pending gets no second confirmation mail.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user whose subscriptions change.
   * @param string[] $shown_ids
   *   The IDs of the topics whose boxes the form showed as checked.
   * @param string[] $checked_ids
   *   The IDs of the checked topics.
   * @param string $source
   *   The way of the change, one of the SOURCE_* constants.
   *
   * @return array{kept: \Drupal\lettermint_campaign\Entity\TopicInterface[], pending: \Drupal\lettermint_campaign\Entity\TopicInterface[], refused: \Drupal\lettermint_campaign\Entity\TopicInterface[]}
   *   The topics whose stored choice differs from an untouched box, the newly
   *   subscribed topics that await a confirmation, and the topics the user
   *   may not subscribe to.
   */
  public function saveChoices(AccountInterface $account, array $shown_ids, array $checked_ids, string $source): array {
    $result = ['kept' => [], 'pending' => [], 'refused' => []];
    foreach ($this->offeredTopics($account, $source) as $topic_id => $offered) {
      $topic = $offered['topic'];
      $is_checked = in_array((string) $topic_id, $checked_ids, TRUE);
      $is_active = $offered['status'] !== '';
      if ($is_checked === in_array((string) $topic_id, $shown_ids, TRUE)) {
        if ($is_checked !== $is_active) {
          $result['kept'][] = $topic;
        }
        continue;
      }
      if ($is_checked && !$is_active) {
        try {
          $subscription = $this->subscribe($account, $topic, $source);
        }
        catch (SubscriptionRefusedException) {
          $result['refused'][] = $topic;
          continue;
        }
        if ($subscription->getStatus() === SubscriptionInterface::STATUS_PENDING) {
          $result['pending'][] = $topic;
        }
      }
      if (!$is_checked && $is_active) {
        $this->unsubscribe($account, $topic, $source);
      }
    }
    return $result;
  }

  /**
   * Reminds the pending subscriptions once to confirm, after 3 days.
   *
   * Blocked users get no reminder, and neither do subscriptions from the
   * registration, which the site's own address check confirms. One that
   * can't be reminded is logged and tried again by the next run, so it
   * doesn't block the others.
   *
   * @return int
   *   The number of handled subscriptions, including the failed ones. Below
   *   HOUSEKEEPING_LIMIT, none are left.
   */
  public function remindPending(int $now): int {

    $storage = $this->entityTypeManager->getStorage('lettermint_subscription');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('status', SubscriptionInterface::STATUS_PENDING)
      ->condition('source', SubscriptionInterface::SOURCE_REGISTRATION, '<>')
      ->notExists('reminded_at')
      ->condition('subscribed_at', $now - static::REMIND_AFTER, '<=')
      ->condition('user.entity:user.status', 1)
      ->range(0, static::HOUSEKEEPING_LIMIT)
      ->execute();

    foreach ($storage->loadMultiple($ids) as $subscription) {
      if (!$subscription instanceof SubscriptionInterface) {
        continue;
      }
      try {
        $this->sendConfirmation($subscription, TRUE);
        $subscription->setRemindedAt($now)->markSavedByManager()->save();
      }
      catch (\Throwable $e) {
        $this->logger
          ->error('Reminding the subscription @id failed: @class in @file:@line.', [
            '@id' => $subscription->id(),
            '@class' => $e::class,
            '@file' => $e->getFile(),
            '@line' => $e->getLine(),
          ]);
      }
    }
    return count($ids);
  }

  /**
   * Ends the pending subscriptions whose last confirmation link expired.
   *
   * A reminded subscription ends when the reminder's link expires, one
   * without a reminder (a blocked user, the registration) after
   * END_AFTER.
   *
   * One from the registration stays as long as the user never logged in: the
   * site's registration link may still work, and confirms it.
   *
   * A first subscribe that was never confirmed is deleted. A subscribe again
   * after an unsubscribe goes back to unsubscribed in a new revision with the
   * source "expired" and keeps the time of the earlier unsubscribe, so the
   * row stays as proof of it.
   *
   * @return int
   *   The number of deleted or unsubscribed subscriptions.
   */
  public function endPending(int $now): int {

    $storage = $this->entityTypeManager->getStorage('lettermint_subscription');
    $query = $storage->getQuery();
    $unreminded = $query->andConditionGroup()
      ->notExists('reminded_at')
      ->condition('subscribed_at', $now - static::END_AFTER, '<=');
    $expired = $query->orConditionGroup()
      ->condition($unreminded)
      ->condition('reminded_at', $now - ConsentTokens::CONFIRMATION_LIFETIME, '<=');
    $not_registering = $query->orConditionGroup()
      ->condition('source', SubscriptionInterface::SOURCE_REGISTRATION, '<>')
      ->condition('user.entity:user.access', 0, '>');
    $ids = $query->accessCheck(FALSE)
      ->condition('status', SubscriptionInterface::STATUS_PENDING)
      ->condition($expired)
      ->condition($not_registering)
      ->range(0, static::HOUSEKEEPING_LIMIT)
      ->execute();

    $never_confirmed = [];
    foreach ($storage->loadMultiple($ids) as $subscription) {
      if (!$subscription instanceof SubscriptionInterface) {
        continue;
      }
      if ($subscription->getUnsubscribedAt() === NULL) {
        $never_confirmed[] = $subscription;
        continue;
      }
      $this->startConsentRevision($subscription);
      $subscription->setStatus(SubscriptionInterface::STATUS_UNSUBSCRIBED)
        ->setSource(SubscriptionInterface::SOURCE_EXPIRED)
        ->markSavedByManager()
        ->save();
    }
    $storage->delete($never_confirmed);
    return count($ids);
  }

  /**
   * Turns a status write from outside the manager into its logic.
   *
   * A JSON:API write or a staff edit sets the status and saves. Before the
   * save, this makes "subscribed" a subscribe (pending with double opt-in or
   * an unsubscribe suppression) and "unsubscribed" an unsubscribe, with
   * their consent fields, so a row that needs a confirmation becomes active
   * only through confirm(). "subscribed" on a pending row keeps it pending
   * as it is. The subscription status constraint refuses the other writes
   * first, so that JSON:API answers them with a 422.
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

    // "subscribed" on a pending row changes nothing and sends no mail again.
    // Only subscribe() and the reminder resend the confirmation.
    $was_pending = $original instanceof SubscriptionInterface
      && $original->getStatus() === SubscriptionInterface::STATUS_PENDING;
    if ($was_pending && $status === SubscriptionInterface::STATUS_SUBSCRIBED) {
      $subscription->setStatus(SubscriptionInterface::STATUS_PENDING);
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
    if (!$this->canSubscribe($account, $topic, $source)) {
      throw new SubscriptionRefusedException(sprintf('User %d may not subscribe to the topic "%s".', $account->id(), $topic->id()));
    }
    $this->prepareSubscribe($subscription, $topic, $account, $source);
  }

  /**
   * Sends the confirmation mail a saved change calls for, after the commit.
   *
   * A subscription that became pending, or was subscribed again while
   * pending, gets the confirmation mail. Within the same second a second
   * subscribe sends no second mail. A subscription from the registration
   * gets none: the site proves the address with its own mail.
   *
   * The mail goes out when the outermost transaction, the one of the save or
   * one around it, is committed, so a save that is rolled back sends none.
   *
   * @internal
   *   Only the insert and update hooks call this, after every save.
   */
  public function sendDueConfirmation(SubscriptionInterface $subscription): void {

    $original = $subscription->getOriginal();
    $status = $subscription->getStatus();
    $original_status = $original?->getStatus();

    $is_pending = $status === SubscriptionInterface::STATUS_PENDING;
    $was_pending = $original_status === SubscriptionInterface::STATUS_PENDING;
    $subscribed_again = $original instanceof SubscriptionInterface
      && $was_pending
      && $subscription->getSubscribedAt() > $original->getSubscribedAt();
    $is_registration = $subscription->getSource() === SubscriptionInterface::SOURCE_REGISTRATION;
    if ($is_pending && !$is_registration && (!$was_pending || $subscribed_again)) {
      // The hooks run inside the transaction of the entity save.
      $send = function (bool $committed) use ($subscription): void {
        if ($committed) {
          $this->sendConfirmation($subscription, FALSE);
        }
      };
      $this->database
        ->transactionManager()
        ->addPostTransactionCallback($send);
    }
  }

  /**
   * Checks whether a user may subscribe to a topic.
   *
   * The topic's "subscribe" access decides first. After a spam complaint
   * only staff may subscribe the user again: while the user's current
   * address has a complaint suppression on the topic's route, a subscribe
   * from any other source is refused. Lettermint lifts a complaint
   * suppression only after a review by its support.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user to subscribe.
   * @param \Drupal\lettermint_campaign\Entity\TopicInterface $topic
   *   The topic.
   * @param string $source
   *   The way of the change, one of the SOURCE_* constants.
   */
  public function canSubscribe(AccountInterface $account, TopicInterface $topic, string $source): bool {

    if (!$topic->access('subscribe', $account)) {
      return FALSE;
    }
    if ($source === SubscriptionInterface::SOURCE_STAFF) {
      return TRUE;
    }

    // Without the route's Lettermint ID no complaint matches, so the
    // subscribe is allowed. Lettermint still suppresses the sends.
    $complaints = $this->routeSuppressions($topic, $account, 'spam_complaint');
    return $complaints === [];
  }

  /**
   * Checks whether a user receives a topic.
   */
  public function isSubscribed(AccountInterface $account, TopicInterface $topic): bool {
    $uid = (int) $account->id();
    $subscription = Subscription::loadByUserAndTopic($uid, (string) $topic->id());
    return $subscription?->isSubscribed() ?? FALSE;
  }

  /**
   * Gets the topics the user may subscribe to or is on, with the status.
   *
   * A topic the user may not subscribe to, such as after a spam complaint
   * (see canSubscribe()), is offered only while the user is subscribed to it
   * or pending, so that they can leave it.
   *
   * @return array<string, array{topic: \Drupal\lettermint_campaign\Entity\TopicInterface, status: string}>
   *   The topics by ID, sorted by weight and label, each with the status of
   *   the user's subscription: "subscribed", "pending", or an empty string.
   */
  public function offeredTopics(AccountInterface $account, string $source): array {

    $topics = $this->entityTypeManager
      ->getStorage('lettermint_topic')
      ->loadMultiple();

    $uid = (int) $account->id();
    $offered = [];
    foreach ($topics as $topic_id => $topic) {
      if (!$topic instanceof TopicInterface) {
        continue;
      }
      $subscription = Subscription::loadByUserAndTopic($uid, (string) $topic_id);
      $status = $subscription?->getStatus() ?? '';
      if ($status === SubscriptionInterface::STATUS_UNSUBSCRIBED) {
        $status = '';
      }
      if ($status === '' && !$this->canSubscribe($account, $topic, $source)) {
        continue;
      }
      $offered[$topic_id] = [
        'topic' => $topic,
        'status' => $status,
      ];
    }
    uasort($offered, static fn (array $a, array $b) => Topic::sort($a['topic'], $b['topic']));
    return $offered;
  }

  /* Consent changes. */

  /**
   * Sets the consent fields of a subscribe in a new revision, without saving.
   *
   * The subscription is pending with double opt-in, and also when the user's
   * address has an unsubscribe suppression on the topic's route: only a
   * confirmation lifts that. A subscribe from the registration is always
   * pending; confirmRegistration() confirms it.
   */
  protected function prepareSubscribe(SubscriptionInterface $subscription, TopicInterface $topic, AccountInterface $account, string $source): void {

    $this->startConsentRevision($subscription);
    $now = $this->time->getCurrentTime();
    $subscription->setSubscribedAt($now)
      ->setConsentVersion($topic->getConsentVersion())
      ->setSource($source);
    // A subscribe without a request of the site, such as a Drush import,
    // keeps the base URL of an earlier one.
    $base_url = $this->renderContext->currentBaseUrl();
    if ($base_url !== NULL) {
      $subscription->setBaseUrl($base_url);
    }

    $needs_confirmation = $topic->needsDoubleOptIn()
      || $source === SubscriptionInterface::SOURCE_REGISTRATION
      || $this->routeSuppressions($topic, $account, 'unsubscribe') !== [];
    if ($needs_confirmation) {
      $subscription->setStatus(SubscriptionInterface::STATUS_PENDING)
        ->setConfirmedAt(NULL)
        ->setRemindedAt(NULL);
      return;
    }
    $subscription->setStatus(SubscriptionInterface::STATUS_SUBSCRIBED)
      ->setConfirmedAt($now);
  }

  /**
   * Sets the consent fields of an unsubscribe in a new revision, unsaved.
   */
  protected function prepareUnsubscribe(SubscriptionInterface $subscription, string $source): void {
    $this->startConsentRevision($subscription);
    $subscription->setStatus(SubscriptionInterface::STATUS_UNSUBSCRIBED)
      ->setUnsubscribedAt($this->time->getCurrentTime())
      ->setSource($source);
  }

  /**
   * Makes the next save of a consent change a new revision.
   */
  protected function startConsentRevision(SubscriptionInterface $subscription): void {
    $subscription->setNewRevision();
    $subscription->setRevisionCreationTime($this->time->getCurrentTime());
  }

  /* Follow-ups. */

  /**
   * Sends the mail with the confirmation link to the user's current address.
   *
   * The link is signed for exactly that address, so it stops working when
   * the user changes it. It is in the user's preferred language, like the
   * mail, also when cron sends the reminder.
   */
  protected function sendConfirmation(SubscriptionInterface $subscription, bool $reminder): void {

    $topic = $subscription->getTopic();
    $account = $subscription->get('user')->entity;
    if (!$topic instanceof TopicInterface || !$account instanceof UserInterface) {
      return;
    }

    $email = (string) $account->getEmail();
    $langcode = $account->getPreferredLangcode();
    // The link and the mail use the base URL of the subscribe's request.
    $send = function () use ($subscription, $account, $topic, $email, $langcode, $reminder): void {
      $confirm_url = $this->consentTokens
        ->confirmationUrl($subscription, $email, $langcode);
      $this->confirmationMailer
        ->sendConfirmation($account, $topic, $confirm_url, $reminder);
    };
    $this->renderContext->withBaseUrl($subscription->getBaseUrl(), $send);
  }

  /**
   * Lifts the unsubscribe suppression of the topic's route at Lettermint.
   *
   * Only confirm() calls this, once the address has proven itself. Hard
   * bounces, spam complaints and other routes stay; see
   * routeSuppressions(). Without a team token, or when Lettermint
   * refuses, the subscription stays active and the suppression stays at
   * Lettermint.
   */
  protected function liftUnsubscribeSuppressions(SubscriptionInterface $subscription): void {

    $topic = $subscription->getTopic();
    $account = $subscription->get('user')->entity;
    if (!$topic instanceof TopicInterface || !$account instanceof UserInterface) {
      return;
    }
    $suppressions = $this->routeSuppressions($topic, $account, 'unsubscribe');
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

  /* Suppression lookup. */

  /**
   * Finds the suppressions of the user on the topic's route, by reason.
   *
   * Looks up the user's current address in the suppression mirror and keeps
   * only route-scoped suppressions with the reason, such as "unsubscribe" or
   * "spam_complaint", on the topic's route. Suppressions name the route by
   * its Lettermint ID, which "drush lettermint:sync" maps from the slug.
   *
   * @return \Drupal\lettermint\Entity\LettermintSuppressionInterface[]
   *   The matching suppressions, or an empty list.
   */
  protected function routeSuppressions(TopicInterface $topic, AccountInterface $account, string $reason): array {

    $with_reason = [];
    $email = (string) $account->getEmail();
    foreach ($this->suppressionMirror->forEmail($email) as $suppression) {
      $is_match = $suppression->getType() === 'email'
        && $suppression->getScope() === 'route'
        && $suppression->getReason() === $reason;
      if ($is_match) {
        $with_reason[] = $suppression;
      }
    }
    if ($with_reason === []) {
      return [];
    }

    // Without the route's Lettermint ID nothing matches. For an unsubscribe
    // that is accepted: the subscribe needs no confirmation, no suppression
    // is lifted either, and Lettermint keeps suppressing the route for the
    // address. A complaint is not logged: the preferences form checks it on
    // every view.
    $route_id = $this->lettermintSync->getRouteId($topic->getRouteSlug());
    if ($route_id === NULL) {
      if ($reason === 'unsubscribe') {
        $this->logger
          ->warning('An unsubscribe suppression of user @user on the route of the topic @topic may stay at Lettermint: the Lettermint ID of the route is unknown until "drush lettermint:sync" has run.', [
            '@user' => $account->id(),
            '@topic' => $topic->id(),
          ]);
      }
      return [];
    }
    $suppressions = [];
    foreach ($with_reason as $suppression) {
      if ($suppression->getRouteId() === $route_id) {
        $suppressions[] = $suppression;
      }
    }
    return $suppressions;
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
