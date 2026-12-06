<?php

namespace Drupal\lettermint_campaign\Plugin\CampaignAudience;

use Drupal\Core\Database\Connection;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint_campaign\Attribute\CampaignAudience;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sends a campaign to the subscribers of its topic.
 *
 * A subscriber is a user with a "subscribed" row for the topic who is active
 * and has an email address.
 */
#[CampaignAudience(
  id: 'topic_subscribers',
  label: new TranslatableMarkup('Subscribers of the topic'),
)]
class TopicSubscribers extends PluginBase implements CampaignAudienceInterface, ContainerFactoryPluginInterface {

  /**
   * Constructs the plugin.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected Connection $database,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * Creates the plugin.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('database'),
    );
  }

  /**
   * Yields the IDs of the topic's subscribers, ordered by ID.
   *
   * Queries IDs only and without access checks. One row per user: the user
   * table has a row per translation.
   */
  public function recipients(CampaignInterface $campaign): iterable {

    $query = $this->database->select('lettermint_subscription', 's');
    $query->innerJoin('users_field_data', 'u', '[u].[uid] = [s].[user]');
    $query->addField('s', 'user', 'uid');
    $query->condition('s.topic', $campaign->getTopicId())
      ->condition('s.status', SubscriptionInterface::STATUS_SUBSCRIBED)
      ->condition('u.default_langcode', 1)
      ->condition('u.status', 1)
      ->isNotNull('u.mail')
      ->condition('u.mail', '', '<>')
      ->orderBy('s.user');

    foreach ($query->execute() as $row) {
      yield (int) $row->uid;
    }
  }

}
