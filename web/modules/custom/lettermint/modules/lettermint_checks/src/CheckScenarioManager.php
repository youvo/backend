<?php

namespace Drupal\lettermint_checks;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\lettermint_checks\Attribute\CheckScenario;
use Drupal\lettermint_checks\Plugin\CheckScenario\CheckScenarioInterface;

/**
 * Provides the check scenario plugin manager.
 */
class CheckScenarioManager extends DefaultPluginManager {

  public function __construct(
    \Traversable $namespaces,
    CacheBackendInterface $cache_backend,
    ModuleHandlerInterface $module_handler,
  ) {
    parent::__construct(
      'Plugin/CheckScenario',
      $namespaces,
      $module_handler,
      CheckScenarioInterface::class,
      CheckScenario::class
    );
    $this->alterInfo('lettermint_check_scenario_info');
    $this->setCacheBackend(
      $cache_backend,
      'lettermint_check_scenario_plugins'
    );
  }

}
