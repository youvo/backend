<?php

namespace Drupal\youvo_lettermint\Hook;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Service\SubscriptionManager;
use Drupal\user\UserInterface;
use Drupal\youvo_lettermint\Plugin\Field\LettermintNewsletterItemList;

/**
 * Hook implementations for the newsletter choice of creatives and staff.
 *
 * The choice is a computed field on the subscriptions. It replaces the stored
 * field_newsletter in JSON:API until the topics can be chosen one by one.
 */
class UserFieldHooks {

  use StringTranslationTrait;

  public function __construct(
    protected AccountInterface $currentUser,
    protected SubscriptionManager $subscriptionManager,
  ) {}

  /**
   * Implements hook_entity_bundle_field_info().
   *
   * A computed bundle field needs no storage definition. It is not read-only,
   * so JSON:API takes writes to it.
   */
  #[Hook('entity_bundle_field_info')]
  public function entityBundleFieldInfo(EntityTypeInterface $entity_type, string $bundle): array {
    if ($entity_type->id() !== 'user' || $bundle !== 'user') {
      return [];
    }
    $fields['lettermint_newsletter'] = BaseFieldDefinition::create('boolean')
      ->setLabel($this->t('Newsletter'))
      ->setDescription($this->t('Whether the user chose the newsletter topics.'))
      ->setTargetBundle('user')
      ->setComputed(TRUE)
      ->setReadOnly(FALSE)
      ->setClass(LettermintNewsletterItemList::class);
    return $fields;
  }

  /**
   * Implements hook_views_data_alter().
   *
   * Views knows no computed fields, so the filter queries the subscriptions.
   */
  #[Hook('views_data_alter')]
  public function viewsDataAlter(array &$data): void {
    $data['users_field_data']['lettermint_newsletter'] = [
      'title' => $this->t('Newsletter'),
      'help' => $this->t('Whether the user subscribed to a newsletter topic or awaits the confirmation.'),
      'real field' => 'uid',
      'filter' => [
        'id' => 'lettermint_newsletter',
        'real field' => 'uid',
        'type' => 'yes-no',
      ],
    ];
  }

  /**
   * Implements hook_ENTITY_TYPE_update() for user.
   *
   * Passes a changed newsletter choice to the subscription manager after the
   * save. Users change their own choice, staff that of others; field access
   * refuses everyone else, so other writes are ignored.
   */
  #[Hook('user_update')]
  public function userUpdate(UserInterface $user): void {

    if (!$user->hasField('lettermint_newsletter')) {
      return;
    }
    $newsletter = $user->get('lettermint_newsletter');
    if (!$newsletter instanceof LettermintNewsletterItemList || !$newsletter->isChanged()) {
      return;
    }

    $account = $this->currentUser;
    if ((int) $account->id() === (int) $user->id()) {
      $source = SubscriptionInterface::SOURCE_PROFILE;
    }
    elseif ($account->hasPermission('administer lettermint subscriptions')) {
      $source = SubscriptionInterface::SOURCE_STAFF;
    }
    else {
      return;
    }

    $newsletter->resetChanged();
    if ($newsletter->value) {
      $this->subscriptionManager->subscribeAll($user, $source);
    }
    else {
      $this->subscriptionManager->unsubscribeAll($user, $source);
    }
  }

}
