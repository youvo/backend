<?php

namespace Drupal\lettermint_transactional\Hook;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Hook implementations that let the locale module import our translations.
 */
class TransactionalLocaleHooks {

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
    $path = $this->moduleExtensionList->getPath('lettermint_transactional');
    $pattern = $path . '/translations/%project.%language.po';
    $projects['lettermint_transactional']['info']['interface translation server pattern'] = $pattern;
  }

}
