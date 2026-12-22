<?php

namespace Drupal\lettermint_campaign\Hook;

use Drupal\Component\Plugin\Exception\PluginNotFoundException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintMessageLinkInterface;
use Drupal\lettermint_campaign\CampaignPromotionManager;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Plugin\CampaignPromotion\CampaignPromotionInterface;

/**
 * Hook implementations that map clicks on campaign messages to their links.
 */
class CampaignLinkHooks {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected CampaignPromotionManager $promotionManager,
  ) {}

  /**
   * Implements hook_lettermint_message_link_resolve().
   *
   * Asks each promotion of the message's campaign for the entity of the URL
   * and returns the message's first link row of that entity, whichever
   * promotion picked it. Messages of no campaign are left to other modules.
   */
  #[Hook('lettermint_message_link_resolve')]
  public function lettermintMessageLinkResolve(LettermintMessageInterface $message, string $url): ?LettermintMessageLinkInterface {

    $campaign_id = $message->getTag('campaign');
    if ($campaign_id === NULL || !ctype_digit($campaign_id)) {
      return NULL;
    }
    $campaign = $this->entityTypeManager
      ->getStorage('lettermint_campaign')
      ->load($campaign_id);
    if (!$campaign instanceof CampaignInterface) {
      return NULL;
    }

    $storage = $this->entityTypeManager->getStorage('lettermint_message_link');
    foreach ($campaign->getPromotions() as $promotion) {
      try {
        $plugin = $this->promotionManager
          ->createInstance($promotion['plugin_id'], $promotion['settings']);
      }
      catch (PluginNotFoundException) {
        continue;
      }
      if (!$plugin instanceof CampaignPromotionInterface) {
        continue;
      }
      $entity = $plugin->resolve($url);
      if ($entity === NULL) {
        continue;
      }

      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('message', $message->id())
        ->condition('target_type', $entity->getEntityTypeId())
        ->condition('target_id', (string) $entity->id())
        ->sort('position')
        ->range(0, 1)
        ->execute();
      $link = $ids === [] ? NULL : $storage->load(reset($ids));
      if ($link instanceof LettermintMessageLinkInterface) {
        return $link;
      }
    }
    return NULL;
  }

}
