<?php

namespace Drupal\lettermint_campaign\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Hook implementations that offer the subscriptions to views of users.
 *
 * Only invoked when Views is installed.
 */
class SubscriptionViewsHooks {

  use StringTranslationTrait;

  /**
   * Implements hook_views_data_alter().
   *
   * Filters users by whether they chose a topic: a subscribed or pending
   * subscription to it.
   */
  #[Hook('views_data_alter')]
  public function viewsDataAlter(array &$data): void {
    $data['users_field_data']['lettermint_campaign_subscribed'] = [
      'title' => $this->t('Subscribed to a topic'),
      'help' => $this->t('Whether the user subscribed to a topic or awaits the confirmation.'),
      'real field' => 'uid',
      'filter' => [
        'id' => 'lettermint_campaign_subscribed',
        'real field' => 'uid',
        'type' => 'yes-no',
      ],
    ];
  }

}
