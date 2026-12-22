<?php

namespace Drupal\lettermint_transactional\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\lettermint\Entity\LettermintRoute;

/**
 * Hook implementations that set up the default route.
 */
class TransactionalRouteHooks {

  /**
   * Implements hook_modules_installed().
   *
   * Makes the outgoing route the default when the site has none. The route
   * is optional config without the flag, so a site that already has a default
   * route, or its own outgoing route, keeps it. Optional config is installed
   * after hook_install(), so this runs once the whole install is done.
   */
  #[Hook('modules_installed')]
  public function modulesInstalled(array $modules, bool $is_syncing): void {

    if ($is_syncing || !in_array('lettermint_transactional', $modules, TRUE)) {
      return;
    }
    if (LettermintRoute::loadDefault() !== NULL) {
      return;
    }

    $outgoing = LettermintRoute::load('outgoing');
    if ($outgoing?->isTransactional()) {
      $outgoing->set('default', TRUE)->save();
    }
  }

}
