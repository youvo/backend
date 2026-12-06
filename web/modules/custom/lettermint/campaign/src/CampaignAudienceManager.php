<?php

namespace Drupal\lettermint_campaign;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\lettermint_campaign\Attribute\CampaignAudience;
use Drupal\lettermint_campaign\Plugin\CampaignAudience\CampaignAudienceInterface;

/**
 * Provides the campaign audience plugin manager.
 */
class CampaignAudienceManager extends DefaultPluginManager {

  public function __construct(
    \Traversable $namespaces,
    CacheBackendInterface $cache_backend,
    ModuleHandlerInterface $module_handler,
  ) {
    parent::__construct(
      'Plugin/CampaignAudience',
      $namespaces,
      $module_handler,
      CampaignAudienceInterface::class,
      CampaignAudience::class
    );
    $this->alterInfo('lettermint_campaign_audience_info');
    $this->setCacheBackend(
      $cache_backend,
      'lettermint_campaign_audience_plugins'
    );
  }

}
