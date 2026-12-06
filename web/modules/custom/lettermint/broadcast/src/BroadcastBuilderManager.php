<?php

namespace Drupal\lettermint_broadcast;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\lettermint_broadcast\Attribute\BroadcastBuilder;
use Drupal\lettermint_broadcast\Plugin\BroadcastBuilder\BroadcastBuilderInterface;

/**
 * Provides the broadcast builder plugin manager.
 */
class BroadcastBuilderManager extends DefaultPluginManager {

  public function __construct(
    \Traversable $namespaces,
    CacheBackendInterface $cache_backend,
    ModuleHandlerInterface $module_handler,
  ) {
    parent::__construct(
      'Plugin/BroadcastBuilder',
      $namespaces,
      $module_handler,
      BroadcastBuilderInterface::class,
      BroadcastBuilder::class
    );
    $this->alterInfo('lettermint_broadcast_builder_info');
    $this->setCacheBackend(
      $cache_backend,
      'lettermint_broadcast_builder_plugins'
    );
  }

}
