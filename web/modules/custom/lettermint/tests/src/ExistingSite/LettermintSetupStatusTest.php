<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint\Form\LettermintSettingsForm;
use Drupal\lettermint\Service\WebhookHealth;
use Drupal\lettermint\Service\WebhookStatus;
use Drupal\Tests\lettermint\Traits\LettermintWebhookTrait;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the status badges of the setup section on the settings form.
 */
#[Group('lettermint')]
class LettermintSetupStatusTest extends ExistingSiteBase {

  use LettermintWebhookTrait;
  use StringTranslationTrait;

  /**
   * The health check result before the test.
   *
   * @var array<string, mixed>|null
   */
  protected ?array $originalHealth = NULL;

  /**
   * The latest test delivery before the test.
   *
   * @var array<string, mixed>|null
   */
  protected ?array $originalTest = NULL;

  /**
   * Saves the health check result and the latest test delivery.
   *
   * The test delivery of the site may come from another webhook, so it is
   * removed for the test.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->originalHealth = \Drupal::state()->get(WebhookHealth::STATE);
    $this->originalTest = \Drupal::state()->get(WebhookStatus::TEST_STATE);
    \Drupal::state()->delete(WebhookStatus::TEST_STATE);
  }

  /**
   * Restores the health check result and the latest test delivery.
   */
  protected function tearDown(): void {
    \Drupal::state()->set(WebhookHealth::STATE, $this->originalHealth);
    \Drupal::state()->set(WebhookStatus::TEST_STATE, $this->originalTest);
    parent::tearDown();
  }

  /**
   * Tests the badges without secret and webhook ID.
   */
  public function testNotConfigured(): void {

    $this->setWebhookSecret(NULL);
    $this->setWebhookId(NULL);

    $secret_missing = (string) $this->t('Secret missing');
    $health_check_off = (string) $this->t('Health check off');
    $title = $this->setupTitle();
    $this->assertStringContainsString($secret_missing, $title);
    $this->assertStringContainsString($health_check_off, $title);
    $this->assertFalse($this->buildForm()['setup']['run_health_check']['#access']);

    // The status report shows the same states, as warnings.
    $requirements = $this->requirements();
    $this->assertSame($secret_missing, (string) $requirements['lettermint_webhook_receiving']['value']);
    $this->assertSame(RequirementSeverity::Warning, $requirements['lettermint_webhook_receiving']['severity']);
    $this->assertSame($health_check_off, (string) $requirements['lettermint_webhook_health']['value']);
    $this->assertSame(RequirementSeverity::Warning, $requirements['lettermint_webhook_health']['severity']);
  }

  /**
   * Tests the health badge for each state of the health check.
   */
  public function testHealthStates(): void {

    $this->setWebhookSecret('whsec_test');
    $this->setWebhookId('wh-test');
    $this->setTeamToken('lm_team_test');
    $state = \Drupal::state();

    $state->delete(WebhookHealth::STATE);
    $waiting = (string) $this->t('Waiting for health check');
    $this->assertStringContainsString($waiting, $this->setupTitle());
    $form = $this->buildForm();
    $this->assertTrue($form['setup']['run_health_check']['#access']);
    $this->assertTrue($form['setup']['#open']);

    $checked_at = \Drupal::time()->getRequestTime() - 600;
    $state->set(WebhookHealth::STATE, [
      'checked_at' => $checked_at,
      'problems' => [],
      'failed_deliveries' => [],
    ]);
    $title = $this->setupTitle();
    $this->assertStringContainsString('>' . $this->t('Healthy') . '<', $title);
    $checked = $this->t('Checked @ago ago', [
      '@ago' => $this->container
        ->get('date.formatter')
        ->formatTimeDiffSince($checked_at, ['granularity' => 1]),
    ]);
    $this->assertStringContainsString('title="' . $checked . '"', $title);

    $state->set(WebhookHealth::STATE, [
      'checked_at' => \Drupal::time()->getRequestTime() - 600,
      'problems' => ['Webhook disabled'],
      'failed_deliveries' => [],
    ]);
    $form = $this->buildForm();
    $one_problem = (string) $this->formatPlural(1, '1 health problem', '@count health problems');
    $this->assertStringContainsString($one_problem, (string) $form['setup']['#title']);
    $this->assertTrue($form['setup']['problems']['#access']);
    $this->assertSame(['Webhook disabled'], $form['setup']['problems']['#message_list']['warning']);

    $health = $this->requirements()['lettermint_webhook_health'];
    $this->assertSame($one_problem, (string) $health['value']);
    $this->assertSame(RequirementSeverity::Error, $health['severity']);
    $this->assertSame(['Webhook disabled'], $health['description']['#items']);
  }

  /**
   * Tests the badges after a test delivery.
   */
  public function testTestDelivery(): void {

    $this->setWebhookSecret('whsec_test');
    $this->setWebhookId('wh-test');
    $this->setTeamToken(NULL);
    $state = \Drupal::state();
    $state->delete(WebhookHealth::STATE);

    // A newer test than the latest stored event shows as the proof.
    $state->set(WebhookStatus::TEST_STATE, [
      'received_at' => time() + 60,
      'webhook_id' => 'wh-test',
      'webhook_name' => 'Test webhook',
    ]);
    // A test received in the future is 0 seconds ago.
    $date_formatter = $this->container->get('date.formatter');
    $test_received = $this->t('Test received @ago ago', [
      '@ago' => $date_formatter->formatTimeDiffSince(time() + 60),
    ]);
    $this->assertStringContainsString((string) $test_received, $this->setupTitle());

    // A test from another webhook means the configured ID is wrong.
    $state->set(WebhookStatus::TEST_STATE, [
      'received_at' => time(),
      'webhook_id' => 'wh-other',
      'webhook_name' => 'Other webhook',
    ]);
    $form = $this->buildForm();
    $mismatch = (string) $this->t('Webhook ID mismatch');
    $this->assertStringContainsString($mismatch, (string) $form['setup']['#title']);
    $this->assertTrue($form['setup']['problems']['#access']);
    $health = $this->requirements()['lettermint_webhook_health'];
    $this->assertSame(RequirementSeverity::Warning, $health['severity']);
    $this->assertStringContainsString('wh-other', (string) $health['description']['#items'][0]);

    // A health problem stays visible next to the mismatch.
    $this->setTeamToken('lm_team_test');
    $state->set(WebhookHealth::STATE, [
      'checked_at' => \Drupal::time()->getRequestTime() - 600,
      'problems' => ['Webhook disabled'],
      'failed_deliveries' => [],
    ]);
    $health = $this->requirements()['lettermint_webhook_health'];
    $two_problems = $this->formatPlural(2, '1 health problem', '@count health problems');
    $this->assertSame((string) $two_problems, (string) $health['value']);
    $this->assertSame(RequirementSeverity::Error, $health['severity']);
    $this->assertSame('Webhook disabled', $health['description']['#items'][0]);
    $this->assertStringContainsString('wh-other', (string) $health['description']['#items'][1]);
  }

  /**
   * Sets the webhook ID, or removes it with NULL.
   *
   * Call setWebhookSecret() first: it saves the settings that the trait
   * restores after the test.
   */
  protected function setWebhookId(?string $webhook_id): void {
    $settings = Settings::getAll();
    $settings['lettermint']['webhook_id'] = $webhook_id;
    new Settings($settings);
  }

  /**
   * Sets the team token, or removes it with NULL.
   *
   * Call setWebhookSecret() first: it saves the settings that the trait
   * restores after the test.
   */
  protected function setTeamToken(?string $team_token): void {
    $settings = Settings::getAll();
    $settings['lettermint']['team_token'] = $team_token;
    new Settings($settings);
  }

  /**
   * Gets the Lettermint entries of the status report.
   *
   * @return array<string, array<string, mixed>>
   *   The requirements, keyed by name.
   */
  protected function requirements(): array {
    $requirements = [];
    \Drupal::moduleHandler()->invokeAllWith(
      'runtime_requirements',
      static function (callable $hook, string $module) use (&$requirements): void {
        if ($module === 'lettermint') {
          $requirements += $hook();
        }
      },
    );
    return $requirements;
  }

  /**
   * Builds the settings form.
   *
   * @return array<string, mixed>
   *   The form.
   */
  protected function buildForm(): array {
    return \Drupal::formBuilder()->getForm(LettermintSettingsForm::class);
  }

  /**
   * Gets the title of the setup section, with its badges.
   */
  protected function setupTitle(): string {
    return (string) $this->buildForm()['setup']['#title'];
  }

}
