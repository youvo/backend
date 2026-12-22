<?php

namespace Drupal\Tests\lettermint_campaign\ExistingSite;

use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\Tests\lettermint_campaign\Traits\CampaignTestTrait;
use Drupal\views\Entity\View;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the views filter of users by whether they chose a topic.
 */
#[Group('lettermint_campaign')]
class SubscriptionChosenFilterTest extends ExistingSiteBase {

  use CampaignTestTrait;

  /**
   * Deletes the topics after their subscriptions.
   */
  protected function tearDown(): void {
    $this->deleteCampaignTopics();
    parent::tearDown();
  }

  /**
   * A subscribed or pending row counts, once per user; others don't.
   */
  public function testFilter(): void {

    $topic = $this->createCampaignTopic();
    $other_topic = $this->createCampaignTopic();
    $subscribed = $this->createAwkwardUser();
    $this->createSubscriptionRow($subscribed, $topic, SubscriptionInterface::STATUS_SUBSCRIBED);
    $this->createSubscriptionRow($subscribed, $other_topic, SubscriptionInterface::STATUS_SUBSCRIBED);
    $pending = $this->createAwkwardUser();
    $this->createSubscriptionRow($pending, $topic, SubscriptionInterface::STATUS_PENDING);
    $unsubscribed = $this->createAwkwardUser();
    $this->createSubscriptionRow($unsubscribed, $topic, SubscriptionInterface::STATUS_UNSUBSCRIBED);
    $without_rows = $this->createAwkwardUser();
    $uids = [
      (int) $subscribed->id(),
      (int) $pending->id(),
      (int) $unsubscribed->id(),
      (int) $without_rows->id(),
    ];

    $chosen = [(int) $subscribed->id(), (int) $pending->id()];
    $this->assertSame($chosen, $this->filteredUids(TRUE, $uids));
    $not_chosen = [(int) $unsubscribed->id(), (int) $without_rows->id()];
    $this->assertSame($not_chosen, $this->filteredUids(FALSE, $uids));
  }

  /**
   * Runs an unsaved view of users with the filter, limited to some users.
   *
   * @param bool $value
   *   The value of the filter.
   * @param int[] $uids
   *   The users the result is limited to.
   *
   * @return int[]
   *   The IDs of the users in the result, in ascending order.
   */
  protected function filteredUids(bool $value, array $uids): array {

    $view = View::create([
      'id' => 'lettermint_campaign_test_' . strtolower($this->randomMachineName()),
      'base_table' => 'users_field_data',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_plugin' => 'default',
          'display_options' => [
            'arguments' => [
              'uid' => [
                'id' => 'uid',
                'table' => 'users_field_data',
                'field' => 'uid',
                'plugin_id' => 'numeric',
                'break_phrase' => TRUE,
              ],
            ],
            'filters' => [
              'lettermint_campaign_subscribed' => [
                'id' => 'lettermint_campaign_subscribed',
                'table' => 'users_field_data',
                'field' => 'lettermint_campaign_subscribed',
                'plugin_id' => 'lettermint_campaign_subscribed',
                'value' => $value ? '1' : '0',
              ],
            ],
          ],
        ],
      ],
    ]);
    $executable = Views::executableFactory()->get($view);
    $executable->setDisplay('default');
    $executable->setArguments([implode('+', $uids)]);
    $executable->execute();

    $result = [];
    foreach ($executable->result as $row) {
      $result[] = (int) $row->_entity?->id();
    }
    sort($result);
    return $result;
  }

}
