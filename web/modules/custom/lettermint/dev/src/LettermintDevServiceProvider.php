<?php

namespace Drupal\lettermint_dev;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceModifierInterface;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Gives the Lettermint event processor the recording dispatcher.
 *
 * Only the processor gets it; the site's event dispatcher stays untouched.
 */
class LettermintDevServiceProvider implements ServiceModifierInterface {

  /**
   * Replaces the processor's event dispatcher argument, found by service ID.
   */
  public function alter(ContainerBuilder $container): void {

    if (!$container->hasDefinition('lettermint.event_processor')) {
      return;
    }

    $definition = $container->getDefinition('lettermint.event_processor');
    foreach ($definition->getArguments() as $key => $argument) {
      if ($argument instanceof Reference && (string) $argument === 'event_dispatcher') {
        $definition->replaceArgument($key, new Reference('lettermint_dev.recording_dispatcher'));
      }
    }
  }

}
