<?php

namespace Drupal\lettermint\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint\Service\WebhookHealth;

/**
 * Hook implementations for the webhook health check.
 */
class WebhookHealthHooks {

  use StringTranslationTrait;

  /**
   * The seconds between two webhook health checks.
   */
  const int CHECK_INTERVAL = 3600;

  public function __construct(
    protected LettermintClientFactory $clientFactory,
    protected DateFormatterInterface $dateFormatter,
    protected StateInterface $state,
    protected TimeInterface $time,
    protected WebhookHealth $webhookHealth,
  ) {}

  /**
   * Implements hook_cron().
   *
   * Checks the webhook health once an hour. Without a client or a webhook ID
   * nothing is recorded, so the first cron after they are added checks.
   */
  #[Hook('cron')]
  public function cronCheckWebhookHealth(): void {

    $request_time = $this->time->getRequestTime();
    $checked_at = $this->state->get(WebhookHealth::STATE)['checked_at'] ?? NULL;
    if ($checked_at !== NULL && $request_time - $checked_at <= static::CHECK_INTERVAL) {
      return;
    }

    $since = $checked_at ?? $request_time - static::CHECK_INTERVAL;
    $result = $this->webhookHealth->check($request_time, $since);
    if ($result !== NULL) {
      $this->webhookHealth->report($result, $request_time);
    }
  }

  /**
   * Implements hook_runtime_requirements().
   *
   * Shows the result of the latest webhook health check on the status report.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {

    $requirement = ['title' => $this->t('Lettermint webhook health')];
    $health = $this->state->get(WebhookHealth::STATE);
    if ($this->clientFactory->get() === NULL || $this->clientFactory->getWebhookId() === NULL) {
      $requirement['value'] = $this->t('Not configured');
      $requirement['severity'] = RequirementSeverity::Info;
    }
    elseif ($health === NULL) {
      $requirement['value'] = $this->t('Not checked yet');
      $requirement['severity'] = RequirementSeverity::Info;
    }
    else {
      $requirement['value'] = $this->t('Checked @date', [
        '@date' => $this->dateFormatter->format($health['checked_at'], 'short'),
      ]);
      $requirement['severity'] = RequirementSeverity::OK;
      if (!empty($health['problems'])) {
        $requirement['description'] = [
          '#theme' => 'item_list',
          '#items' => $health['problems'],
        ];
        $requirement['severity'] = RequirementSeverity::Error;
      }
    }

    return ['lettermint_webhook_health' => $requirement];
  }

}
