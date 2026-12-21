<?php

namespace Drupal\lettermint\Install\Requirements;

use Drupal\Core\Extension\InstallRequirementsInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Lettermint\Lettermint;

/**
 * Install time requirements of the Lettermint module.
 *
 * Core loads this file before the module is enabled, so it must not use any
 * class of the module. Lettermint::class only names the SDK class.
 */
class LettermintRequirements implements InstallRequirementsInterface {

  /**
   * Requires the Lettermint PHP SDK.
   */
  public static function getRequirements(): array {
    if (class_exists(Lettermint::class)) {
      return [];
    }
    return [
      'lettermint_sdk' => [
        'title' => new TranslatableMarkup('Lettermint PHP SDK'),
        'description' => new TranslatableMarkup('The Lettermint module needs the Lettermint PHP SDK. Install it with Composer: <code>composer require lettermint/lettermint-php</code>.'),
        'severity' => RequirementSeverity::Error,
      ],
    ];
  }

}
