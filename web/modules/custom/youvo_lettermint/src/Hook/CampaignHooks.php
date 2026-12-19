<?php

namespace Drupal\youvo_lettermint\Hook;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\user\UserInterface;
use Drupal\user_types\Utility\Profile;

/**
 * Hook implementations that fit Lettermint campaigns and messages to youvo.
 */
class CampaignHooks {

  /**
   * The text format of a campaign's body, the one with the editor.
   */
  const string BODY_FORMAT = 'campaign_html';

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_entity_base_field_info_alter().
   *
   * Campaign bodies are written in the editor of their own text format. The
   * transactional mails keep their format without editor, whose texts hold
   * Twig that an editor would rewrite.
   *
   * @param \Drupal\Core\Field\BaseFieldDefinition[] $fields
   *   The base field definitions of the entity type.
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   The entity type.
   */
  #[Hook('entity_base_field_info_alter')]
  public function entityBaseFieldInfoAlter(array &$fields, EntityTypeInterface $entity_type): void {
    if ($entity_type->id() === 'lettermint_campaign' && isset($fields['body'])) {
      $fields['body']->setSetting('allowed_formats', [static::BODY_FORMAT]);
    }
  }

  /**
   * Implements hook_lettermint_message_tracking_alter().
   *
   * A user who withdrew the consent to mail tracking is not tracked, in every
   * mail. Users who never chose count as tracked, so an empty field does not
   * switch tracking off.
   */
  #[Hook('lettermint_message_tracking_alter')]
  public function lettermintMessageTrackingAlter(array &$tracking, LettermintMessageInterface $message): void {

    $user_id = $message->getUserId();
    if ($user_id === NULL) {
      return;
    }

    $user = $this->entityTypeManager->getStorage('user')->load($user_id);
    if (!$user instanceof UserInterface || !$user->hasField('field_mail_tracking')) {
      return;
    }

    $mail_tracking = $user->get('field_mail_tracking');
    if (!$mail_tracking->isEmpty() && !$mail_tracking->value) {
      $tracking = ['opens' => FALSE, 'clicks' => FALSE];
    }
  }

  /**
   * Implements hook_lettermint_campaign_recipient_alter().
   *
   * Tags the message with the segment of the recipient, so the stats tell
   * creatives, organizations and prospects apart. Prospects share the bundle
   * class of organizations and staff users that of creatives, so the role
   * decides.
   */
  #[Hook('lettermint_campaign_recipient_alter')]
  public function lettermintCampaignRecipientAlter(LettermintMessageInterface $message, CampaignInterface $campaign, AccountInterface $recipient): void {

    if (Profile::isOrganization($recipient)) {
      $segment = $recipient->hasRole('prospect') ? 'prospect' : 'organization';
      $message->addTag('segment', $segment);
      return;
    }

    if (Profile::isCreative($recipient) && $recipient->hasRole('creative')) {
      $message->addTag('segment', 'creative');
    }
  }

}
