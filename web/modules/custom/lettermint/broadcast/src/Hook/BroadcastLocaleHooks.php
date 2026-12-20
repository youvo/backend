<?php

namespace Drupal\lettermint_broadcast\Hook;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Hook implementations that let the locale module import our translations.
 */
class BroadcastLocaleHooks {

  public function __construct(
    protected ModuleExtensionList $moduleExtensionList,
  ) {}

  /**
   * Implements hook_locale_translation_projects_alter().
   *
   * Points locale at the module's own .po files. The info.yml file can only
   * hold a fixed path, which depends on where a site keeps the module.
   */
  #[Hook('locale_translation_projects_alter')]
  public function localeTranslationProjectsAlter(array &$projects): void {
    $path = $this->moduleExtensionList->getPath('lettermint_broadcast');
    $pattern = $path . '/translations/%project.%language.po';
    $projects['lettermint_broadcast']['info']['interface translation server pattern'] = $pattern;
  }

}
