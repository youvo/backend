<?php

namespace Drupal\Tests\lettermint_broadcast\ExistingSite;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Tests\lettermint_broadcast\Traits\BroadcastTestTrait;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the status report warning about broadcasts without a sending token.
 */
#[Group('lettermint_broadcast')]
class BroadcastRequirementsTest extends ExistingSiteBase {

  use BroadcastTestTrait;

  /**
   * Tests that waiting messages warn only while no sending token is set.
   *
   * Other queued messages of the site may exist, so the test asserts the
   * warning only with its own message and its absence only with a token.
   */
  public function testWarnsWithoutSendingToken(): void {

    $this->createMessage();

    $this->useTokens(NULL, 'lm_team_test');
    $requirement = $this->requirements()['lettermint_broadcast_sending_token'] ?? NULL;
    $this->assertIsArray($requirement);
    $this->assertSame(RequirementSeverity::Warning, $requirement['severity']);
    $this->assertStringContainsString('sending_token', (string) $requirement['description']);

    $this->useTokens('lm_sending_test');
    $this->assertArrayNotHasKey('lettermint_broadcast_sending_token', $this->requirements());
  }

  /**
   * Gets the status report entries of the module.
   *
   * @return array<string, array<string, mixed>>
   *   The requirements, keyed by name.
   */
  protected function requirements(): array {
    $requirements = [];
    \Drupal::moduleHandler()->invokeAllWith(
      'runtime_requirements',
      static function (callable $hook, string $module) use (&$requirements): void {
        if ($module === 'lettermint_broadcast') {
          $requirements += $hook();
        }
      },
    );
    return $requirements;
  }

}
