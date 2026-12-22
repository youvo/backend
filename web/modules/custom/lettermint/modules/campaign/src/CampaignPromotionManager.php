<?php

namespace Drupal\lettermint_campaign;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\lettermint_campaign\Attribute\CampaignPromotion;
use Drupal\lettermint_campaign\Plugin\CampaignPromotion\CampaignPromotionInterface;

/**
 * Provides the campaign promotion plugin manager.
 */
class CampaignPromotionManager extends DefaultPluginManager {

  public function __construct(
    \Traversable $namespaces,
    CacheBackendInterface $cache_backend,
    ModuleHandlerInterface $module_handler,
  ) {
    parent::__construct(
      'Plugin/CampaignPromotion',
      $namespaces,
      $module_handler,
      CampaignPromotionInterface::class,
      CampaignPromotion::class
    );
    $this->alterInfo('lettermint_campaign_promotion_info');
    $this->setCacheBackend(
      $cache_backend,
      'lettermint_campaign_promotion_plugins'
    );
  }

}
