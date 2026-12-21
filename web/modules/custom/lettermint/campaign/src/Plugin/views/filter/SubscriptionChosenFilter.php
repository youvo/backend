<?php

namespace Drupal\lettermint_campaign\Plugin\views\filter;

use Drupal\Core\Database\Connection;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\views\Attribute\ViewsFilter;
use Drupal\views\Plugin\views\filter\BooleanOperator;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Filters users by whether they chose a topic.
 *
 * A user chose a topic with a subscribed or pending subscription to it.
 * EXISTS instead of a join, so a user with several topics appears once.
 *
 * @see \Drupal\lettermint_campaign\Hook\SubscriptionViewsHooks::viewsDataAlter()
 */
#[ViewsFilter('lettermint_campaign_subscribed')]
class SubscriptionChosenFilter extends BooleanOperator {

  /**
   * Constructs the filter.
   *
   * @param array $configuration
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
   * Creates the filter with its services.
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
   * Adds the existence condition for a chosen subscription.
   */
  public function query(): void {

    $this->ensureMyTable();
    $user = '[' . $this->tableAlias . '].[' . $this->realField . ']';
    $subscription = $this->database
      ->select('lettermint_subscription', 'chosen_subscription');
    $subscription->addExpression('1');
    $subscription->where('[chosen_subscription].[user] = ' . $user);
    $subscription->condition('chosen_subscription.status', [
      SubscriptionInterface::STATUS_SUBSCRIBED,
      SubscriptionInterface::STATUS_PENDING,
    ], 'IN');

    $condition = $this->database->condition('AND');
    if (empty($this->value)) {
      $condition->notExists($subscription);
    }
    else {
      $condition->exists($subscription);
    }
    /** @var \Drupal\views\Plugin\views\query\Sql $query */
    $query = $this->query;
    $query->addWhere($this->options['group'], $condition);
  }

}
