<?php

namespace Drupal\Tests\lettermint_checks\ExistingSite;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint\Event\LettermintWebhook;
use Drupal\lettermint_checks\CheckExpectation;
use Drupal\lettermint_checks\Plugin\LettermintCheckScenario\LettermintCheckScenarioBase;
use Drupal\Tests\lettermint_checks\Traits\CheckRunTestTrait;
use Drupal\Tests\lettermint_checks\Traits\TestCheckScenario;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the access to the checks page and the runs it shows.
 */
#[Group('lettermint_checks')]
class CheckPageTest extends ExistingSiteBase {

  use CheckRunTestTrait;
  use StringTranslationTrait;

  /**
   * The path of the checks page.
   */
  const string PATH = 'admin/config/services/lettermint/checks';

  /**
   * Removes the runs.
   */
  protected function tearDown(): void {
    $this->cleanupRuns();
    parent::tearDown();
  }

  /**
   * Tests that only users with the permission open the page.
   */
  public function testAccess(): void {

    // With an Accept header, as browsers send: without one, core's JSON:API
    // exception subscriber triggers a deprecation on the 403.
    $headers = ['Accept' => 'text/html'];
    $this->drupalGet(static::PATH, [], $headers);
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->createUser([]));
    $this->drupalGet(static::PATH, [], $headers);
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->createUser(['run lettermint checks']));
    $this->drupalGet(static::PATH);
    $this->assertSession()->statusCodeEquals(200);
  }

  /**
   * Tests that a waiting run shows with its recipient, and the page refreshes.
   */
  public function testShowsWaitingRun(): void {

    $suffix = mb_strtolower($this->randomMachineName());
    $route = LettermintRoute::create([
      'id' => 'test-check-page-' . $suffix,
      'label' => 'Test check page',
      'route_type' => LettermintRoute::ROUTE_TYPE_BROADCAST,
      'default' => FALSE,
    ]);
    $route->save();
    $this->markEntityForCleanup($route);

    $label = 'Test check ' . $suffix;
    $email = LettermintCheckScenarioBase::OK;
    $scenario = TestCheckScenario::create(
      $this->container,
      [
        'recipients' => [$email],
        'route' => $route->id(),
        'key_prefix' => 'test-check-page-' . $suffix . '-',
        'expectations' => [
          $email => CheckExpectation::events([
            LettermintWebhook::MessageDelivered,
          ]),
        ],
      ],
      'test_check_' . $suffix,
      ['id' => 'test_check_' . $suffix, 'label' => $label, 'manual' => FALSE],
    );
    $check_runs = \Drupal::service('lettermint_checks.check_runs');
    $run_id = $check_runs->start($scenario, []);
    $this->runIds[] = $run_id;
    $message_ids = array_keys($check_runs->load($run_id)['messages']);
    $messages = \Drupal::entityTypeManager()
      ->getStorage('lettermint_message')
      ->loadMultiple($message_ids);
    foreach ($messages as $message) {
      $this->markEntityForCleanup($message);
    }

    $this->drupalLogin($this->createUser(['run lettermint checks']));
    $this->drupalGet(static::PATH);
    $assert = $this->assertSession();
    $xpath = '//details[contains(., "' . $label . '")]';
    $text = $assert->elementExists('xpath', $xpath)->getText();
    $this->assertStringContainsString((string) $this->t('Waiting'), $text);
    $this->assertStringContainsString($email, $text);
    $delivered = (string) $this->t('Successfully delivered');
    $this->assertStringContainsString($delivered, $text);
    $assert->responseContains('http-equiv="refresh"');
    $assert->pageTextContains((string) $this->t('Waiting for cron'));
  }

}
