<?php

namespace Drupal\lettermint\Hook;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\lettermint\Service\WebhookStatus;

/**
 * Hook implementations that show whether the webhook works.
 */
class WebhookStatusHooks {

  use StringTranslationTrait;

  public function __construct(
    protected WebhookStatus $webhookStatus,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   *
   * Shows the same receiving and health states as the settings form, and
   * links incomplete setups to it.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {

    $receiving = $this->webhookStatus->receiving();
    $health = $this->webhookStatus->health();
    $setup = $this->t('See the setup on the <a href=":url">Lettermint settings</a> page.', [
      ':url' => Url::fromRoute('lettermint.settings')->toString(),
    ]);

    $health_requirement = [
      'title' => $this->t('Lettermint webhook health'),
      'value' => $health['label'],
      'severity' => $health['severity'],
    ];
    if ($health['problems']) {
      $health_requirement['description'] = [
        '#theme' => 'item_list',
        '#items' => $health['problems'],
      ];
    }
    elseif ($health['checked']) {
      $health_requirement['description'] = $health['checked'];
    }
    elseif ($health['severity'] === RequirementSeverity::Warning) {
      $health_requirement['description'] = $setup;
    }

    $receiving_requirement = [
      'title' => $this->t('Lettermint webhook receiving'),
      'value' => $receiving['label'],
      'severity' => $receiving['severity'],
    ];
    if ($receiving['severity'] === RequirementSeverity::Warning) {
      $receiving_requirement['description'] = $setup;
    }

    return [
      'lettermint_webhook_receiving' => $receiving_requirement,
      'lettermint_webhook_health' => $health_requirement,
    ];
  }

}
