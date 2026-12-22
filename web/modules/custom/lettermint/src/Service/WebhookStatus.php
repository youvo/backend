<?php

namespace Drupal\lettermint\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Tells whether the webhook receives events and whether it is healthy.
 *
 * The settings form and the status report show the same states, so both read
 * them here.
 */
class WebhookStatus {

  use StringTranslationTrait;

  /**
   * The state key of the latest test delivery.
   */
  const string TEST_STATE = 'lettermint.webhook_test';

  public function __construct(
    protected LettermintClientFactory $clientFactory,
    protected DateFormatterInterface $dateFormatter,
    protected EventStore $eventStore,
    protected StateInterface $state,
    protected TimeInterface $time,
    protected WebhookHealth $webhookHealth,
  ) {}

  /**
   * Records a test delivery, which proves that receiving works.
   *
   * Test deliveries are not stored as events; only the latest one is kept.
   *
   * @param array<string, mixed> $data
   *   The data of the webhook.test envelope.
   */
  public function recordTest(array $data): void {
    $this->state->set(static::TEST_STATE, [
      'received_at' => $this->time->getRequestTime(),
      'webhook_id' => is_string($data['webhook_id'] ?? NULL) ? $data['webhook_id'] : NULL,
      'webhook_name' => is_string($data['webhook_name'] ?? NULL) ? $data['webhook_name'] : NULL,
    ]);
  }

  /**
   * Gets whether and when webhook events arrive.
   *
   * Without a secret every request is answered with 503, so nothing arrives.
   * A stored event or a test delivery proves that receiving works: its
   * signature matched the secret. The newer of both is shown. Whether events
   * are overdue is for the health check to say.
   *
   * @return array{label: \Drupal\Core\StringTranslation\TranslatableMarkup, severity: \Drupal\Core\Extension\Requirement\RequirementSeverity, checked: ?\Drupal\Core\StringTranslation\TranslatableMarkup, problems: string[]}
   *   The label and the severity of the state; no check time or problems.
   */
  public function receiving(): array {

    if ($this->clientFactory->getWebhookSecret() === NULL) {
      return $this->buildState($this->t('Secret missing'), RequirementSeverity::Warning);
    }

    $received_at = $this->eventStore->lastReceivedAt();
    $tested_at = $this->state->get(static::TEST_STATE)['received_at'] ?? NULL;
    if ($received_at === NULL && $tested_at === NULL) {
      return $this->buildState($this->t('Waiting for events'), RequirementSeverity::Info);
    }

    if ($received_at === NULL || ($tested_at !== NULL && $tested_at > $received_at)) {
      $label = $this->t('Test received @ago ago', [
        '@ago' => $this->ago($tested_at),
      ]);
      return $this->buildState($label, RequirementSeverity::OK);
    }

    $label = $this->t('Last event @ago ago', [
      '@ago' => $this->ago($received_at),
    ]);
    return $this->buildState($label, RequirementSeverity::OK);
  }

  /**
   * Gets the result of the latest webhook health check.
   *
   * The check needs the team token and the webhook ID. A test delivery from
   * another webhook adds a problem: the webhook ID in settings.php is wrong.
   *
   * @return array{label: \Drupal\Core\StringTranslation\TranslatableMarkup, severity: \Drupal\Core\Extension\Requirement\RequirementSeverity, checked: ?\Drupal\Core\StringTranslation\TranslatableMarkup, problems: string[]}
   *   The label and the severity of the state, when the latest check ran and
   *   the problems it found.
   */
  public function health(): array {

    $health = $this->latestCheckState();
    $webhook_id = $this->clientFactory->getWebhookId();
    $test = $this->state->get(static::TEST_STATE);
    if ($webhook_id === NULL || !isset($test['webhook_id']) || $test['webhook_id'] === $webhook_id) {
      return $health;
    }

    $problems = $health['problems'];
    $problems[] = (string) $this->t('The latest test came from the webhook @name (@id), but settings.php has the webhook ID @configured.', [
      '@name' => $test['webhook_name'] ?? '?',
      '@id' => $test['webhook_id'],
      '@configured' => $webhook_id,
    ]);
    $label = count($problems) === 1
      ? $this->t('Webhook ID mismatch')
      : $this->formatPlural(count($problems), '1 health problem', '@count health problems');
    $severity = $health['severity'] === RequirementSeverity::Error
      ? RequirementSeverity::Error
      : RequirementSeverity::Warning;

    return $this->buildState($label, $severity, $health['checked'], $problems);
  }

  /**
   * Checks whether the health check can run.
   *
   * It needs the team token and the webhook ID.
   */
  public function canCheckHealth(): bool {
    return $this->clientFactory->hasTeamToken()
      && $this->clientFactory->getWebhookId() !== NULL;
  }

  /**
   * Gets the state of the latest health check, without the test delivery.
   *
   * @return array{label: \Drupal\Core\StringTranslation\TranslatableMarkup, severity: \Drupal\Core\Extension\Requirement\RequirementSeverity, checked: ?\Drupal\Core\StringTranslation\TranslatableMarkup, problems: string[]}
   *   The state.
   */
  protected function latestCheckState(): array {

    if (!$this->canCheckHealth()) {
      return $this->buildState($this->t('Health check off'), RequirementSeverity::Warning);
    }

    $result = $this->webhookHealth->lastResult();
    if ($result === NULL) {
      return $this->buildState($this->t('Waiting for health check'), RequirementSeverity::Info);
    }

    $checked = $this->t('Checked @ago ago', [
      '@ago' => $this->ago($result['checked_at']),
    ]);
    if ($result['problems']) {
      $label = $this->formatPlural(count($result['problems']), '1 health problem', '@count health problems');
      return $this->buildState($label, RequirementSeverity::Error, $checked, $result['problems']);
    }

    return $this->buildState($this->t('Healthy'), RequirementSeverity::OK, $checked);
  }

  /**
   * Builds a state.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The label.
   * @param \Drupal\Core\Extension\Requirement\RequirementSeverity $severity
   *   The severity.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $checked
   *   When the latest health check ran, if it did.
   * @param string[] $problems
   *   The problems of the latest health check.
   *
   * @return array{label: \Drupal\Core\StringTranslation\TranslatableMarkup, severity: \Drupal\Core\Extension\Requirement\RequirementSeverity, checked: ?\Drupal\Core\StringTranslation\TranslatableMarkup, problems: string[]}
   *   The state.
   */
  protected function buildState(TranslatableMarkup $label, RequirementSeverity $severity, ?TranslatableMarkup $checked = NULL, array $problems = []): array {
    return [
      'label' => $label,
      'severity' => $severity,
      'checked' => $checked,
      'problems' => $problems,
    ];
  }

  /**
   * Formats the time since a timestamp, e.g. "2 hours".
   */
  protected function ago(int $time): string {
    return $this->dateFormatter->formatTimeDiffSince($time, ['granularity' => 1]);
  }

}
