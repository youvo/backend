<?php

namespace Drupal\youvo_lettermint\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Service\SubscriptionManager;
use Drupal\user\UserInterface;

/**
 * Imports the stored newsletter choice of users as subscriptions.
 *
 * The earlier field_newsletter was an opt-out without a date. Its users keep
 * the newsletter as active subscriptions without a confirmation mail.
 * Blocked users are imported too: the audiences skip them, and they keep
 * their choice if they come back.
 */
class NewsletterMigration {

  /**
   * The ID of the topic that the choice is imported to.
   */
  const string TOPIC_ID = 'newsletter';

  /**
   * The number of users loaded at once.
   */
  const int CHUNK_SIZE = 100;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected SubscriptionManager $subscriptionManager,
    protected TimeInterface $time,
  ) {}

  /**
   * Imports the users with field_newsletter checked.
   *
   * A user who already has a subscription to the topic keeps it as it is,
   * so a second run imports nothing.
   *
   * @param int[]|null $uids
   *   Only these users, or NULL for all users.
   *
   * @return array{imported: int, skipped: int}
   *   The number of imported users and of those skipped because they already
   *   had a subscription to the topic.
   */
  public function migrate(?array $uids = NULL): array {

    $topic = $this->entityTypeManager
      ->getStorage('lettermint_topic')
      ->load(static::TOPIC_ID);
    if (!$topic instanceof TopicInterface) {
      throw new \RuntimeException('The newsletter topic does not exist.');
    }

    $user_storage = $this->entityTypeManager->getStorage('user');
    $query = $user_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('field_newsletter', 1)
      ->sort('uid');
    if ($uids !== NULL) {
      $query->condition('uid', $uids ?: [0], 'IN');
    }
    $subscription_storage = $this->entityTypeManager
      ->getStorage('lettermint_subscription');

    $counts = ['imported' => 0, 'skipped' => 0];
    $source = SubscriptionInterface::SOURCE_MIGRATION;
    $now = $this->time->getCurrentTime();
    foreach (array_chunk($query->execute(), static::CHUNK_SIZE) as $chunk) {
      foreach ($user_storage->loadMultiple($chunk) as $user) {
        if (!$user instanceof UserInterface) {
          continue;
        }
        $subscription = $this->subscriptionManager
          ->import($user, $topic, $source, $now, NULL);
        $counts[$subscription === NULL ? 'skipped' : 'imported']++;
      }
      $user_storage->resetCache($chunk);
      $subscription_storage->resetCache();
    }
    return $counts;
  }

}
