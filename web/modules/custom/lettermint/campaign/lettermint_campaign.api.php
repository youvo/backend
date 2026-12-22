<?php

/**
 * @file
 * Hooks provided by the Lettermint Campaign module.
 */

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Decides who may use a topic.
 *
 * This is core's hook_ENTITY_TYPE_access() for the lettermint_topic entity
 * type. EntityAccessControlHandler::access() invokes it before the topic's
 * own access check, and a forbidden result of any module wins. By default
 * every authenticated user may view and subscribe to a topic.
 *
 * The operation "subscribe" is added by this module. A site uses it to decide
 * who may subscribe to a topic, for example only members of a group.
 *
 * Access is checked when a user subscribes, not when a campaign is sent. A
 * user who loses access stays subscribed and keeps receiving the topic's
 * campaigns: the site unsubscribes them through the SubscriptionManager
 * service when they lose access, for example when they leave the group.
 *
 * @param \Drupal\lettermint_campaign\Entity\TopicInterface $topic
 *   The topic.
 * @param string $operation
 *   The operation: "view", "subscribe", "update" or "delete".
 * @param \Drupal\Core\Session\AccountInterface $account
 *   The account that wants to use the topic.
 *
 * @return \Drupal\Core\Access\AccessResultInterface
 *   The access result.
 */
function hook_lettermint_topic_access(TopicInterface $topic, string $operation, AccountInterface $account): AccessResultInterface {
  if ($operation === 'subscribe' && $topic->id() === 'members') {
    return AccessResult::forbiddenIf(!$account->hasPermission('access members area'))
      ->cachePerPermissions();
  }
  return AccessResult::neutral();
}

/**
 * Alters a campaign message before it is saved.
 *
 * The recipients worker creates one queued broadcast message per recipient,
 * with the topic's route, the recipient's current address, the key
 * "campaign-{campaign}-{user}", the tracking settings and the tags "campaign"
 * and "topic". The message is saved and enqueued right after this hook. A
 * site uses it to add tags, for example a segment for the stats.
 *
 * Don't change the idempotency key, the recipient or the test flag, and don't
 * save the message.
 *
 * @param \Drupal\lettermint\Entity\LettermintMessageInterface $message
 *   The new message, not yet saved.
 * @param \Drupal\lettermint_campaign\Entity\CampaignInterface $campaign
 *   The campaign that is sending.
 * @param \Drupal\Core\Session\AccountInterface $recipient
 *   The recipient.
 */
function hook_lettermint_campaign_recipient_alter(LettermintMessageInterface $message, CampaignInterface $campaign, AccountInterface $recipient): void {
  if ($recipient->hasPermission('access members area')) {
    $message->addTag('segment', 'members');
  }
}

/**
 * Alters the definitions of the campaign audience plugins.
 *
 * Campaign audiences are CampaignAudience plugins in
 * src/Plugin/CampaignAudience of a module, with the
 * \Drupal\lettermint_campaign\Attribute\CampaignAudience attribute. They
 * implement
 * \Drupal\lettermint_campaign\Plugin\CampaignAudience\CampaignAudienceInterface
 * and list the recipients of a campaign.
 *
 * @param array<string, array<string, mixed>> $definitions
 *   The plugin definitions, keyed by plugin ID.
 */
function hook_lettermint_campaign_audience_info_alter(array &$definitions): void {
  unset($definitions['unwanted_audience']);
}

/**
 * Alters the definitions of the campaign promotion plugins.
 *
 * Campaign promotions are CampaignPromotion plugins in
 * src/Plugin/CampaignPromotion of a module, with the
 * \Drupal\lettermint_campaign\Attribute\CampaignPromotion attribute. They
 * implement
 * \Drupal\lettermint_campaign\Plugin\CampaignPromotion\CampaignPromotionInterface,
 * usually by extending CampaignPromotionBase, and pick the items a campaign
 * promotes.
 *
 * @param array<string, array<string, mixed>> $definitions
 *   The plugin definitions, keyed by plugin ID.
 */
function hook_lettermint_campaign_promotion_info_alter(array &$definitions): void {
  unset($definitions['unwanted_promotion']);
}

/**
 * Alters the site URLs a campaign's links may point to.
 *
 * The campaign form offers them as a choice when there are several, for
 * example one per domain of the Domain module. The mail's links then use the
 * chosen one, also when cron sends the mail. A URL the campaign already has
 * stays offered; one that is not an absolute http(s) URL is left out. Its
 * host must match the site's trusted_host_patterns, or rendering the mail
 * fails.
 *
 * @param array<string, string> $base_urls
 *   The labels, keyed by the scheme, host, port and base path without a
 *   trailing slash, such as https://example.com/sub. It starts with the base
 *   URL of the editor's request.
 */
function hook_lettermint_campaign_base_urls_alter(array &$base_urls): void {
  $base_urls['https://shop.example.com'] = 'Shop';
}

/**
 * @} End of "addtogroup hooks".
 */

/**
 * Mails of the Lettermint Campaign module that a site may alter.
 *
 * By default the confirmation mail of a subscription goes through Drupal's
 * mail manager, so a site changes its wording and headers in
 * hook_mail_alter() for the module "lettermint_campaign": key
 * "subscription.confirmation" for the confirmation, key
 * "subscription.reminder" for the reminder. The params carry the "topic",
 * the "confirm_url" and the "account" (the recipient's account). A site that
 * sends through another mailer replaces the
 * lettermint_campaign.confirmation_mailer service with a
 * ConfirmationMailerInterface implementation.
 */
