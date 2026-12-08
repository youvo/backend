<?php

namespace Drupal\lettermint_checks;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\lettermint_checks\Attribute\LettermintCheckScenario;
use Drupal\lettermint_checks\Plugin\LettermintCheckScenario\LettermintCheckScenarioInterface;

/**
 * Provides the check scenario plugin manager.
 */
class LettermintCheckScenarioManager extends DefaultPluginManager {

  public function __construct(
    \Traversable $namespaces,
    CacheBackendInterface $cache_backend,
    ModuleHandlerInterface $module_handler,
  ) {
    parent::__construct(
      'Plugin/LettermintCheckScenario',
      $namespaces,
      $module_handler,
      LettermintCheckScenarioInterface::class,
      LettermintCheckScenario::class
    );
    $this->alterInfo('lettermint_check_scenario_info');
    $this->setCacheBackend(
      $cache_backend,
      'lettermint_check_scenario_plugins'
    );
  }

}
