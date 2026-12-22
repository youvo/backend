<?php

namespace Drupal\lettermint\Hook;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint\Service\WebhookConfig;

/**
 * Hook implementations for the webhook events the site requires.
 */
class WebhookConfigHooks {

  use StringTranslationTrait;

  public function __construct(
    protected WebhookConfig $webhookConfig,
  ) {}

  /**
   * Implements hook_lettermint_required_webhook_events().
   *
   * The accumulator and the suppression mirror use all of these events.
   */
  #[Hook('lettermint_required_webhook_events')]
  public function lettermintRequiredWebhookEvents(): array {
    return [
      'message.created',
      'message.delivered',
      'message.soft_bounced',
      'message.hard_bounced',
      'message.failed',
      'message.suppressed',
      'message.policy_rejected',
      'message.spam_complaint',
      'message.unsubscribed',
      'message.opened',
      'message.clicked',
      'suppression.added',
      'suppression.removed',
    ];
  }

  /**
   * Implements hook_runtime_requirements().
   *
   * Warns while receiving or processing is paused. Both are meant for
   * emergencies, deploys and migrations, not as a lasting state: events
   * refused for longer than Lettermint retries them must be retried by hand,
   * and after about 72 hours Lettermint disables the webhook and the events
   * of that time are lost.
   * Nothing is listed while all is fine.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {

    $items = [];
    if (!$this->webhookConfig->isEnabled()) {
      $items[] = $this->t('Webhook requests are refused; Lettermint retries them for about 14 hours and disables the webhook after about 72 hours, losing the events of that time. Switch receiving back on soon; <code>drush lettermint:sync</code> enables a disabled webhook again.');
    }
    if (!$this->webhookConfig->processes()) {
      $items[] = $this->t('Webhook events are stored but not processed.');
    }
    if (!$items) {
      return [];
    }

    return [
      'lettermint_webhook_events' => [
        'title' => $this->t('Lettermint webhook'),
        'value' => $this->t('Paused'),
        'description' => ['#theme' => 'item_list', '#items' => $items],
        'severity' => RequirementSeverity::Warning,
      ],
    ];
  }

}
