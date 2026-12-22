<?php

namespace Drupal\Tests\lettermint_campaign\ExistingSite;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint_campaign\UnsubscribeMode;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the campaign settings form.
 */
#[Group('lettermint_campaign')]
class CampaignSettingsFormTest extends ExistingSiteBase {

  use StringTranslationTrait;

  /**
   * The unsubscribe mode before the test.
   */
  protected ?string $originalMode = NULL;

  /**
   * Remembers the unsubscribe mode.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->originalMode = $this->storedMode();
  }

  /**
   * Restores the unsubscribe mode.
   */
  protected function tearDown(): void {
    $this->container
      ->get('config.factory')
      ->getEditable('lettermint_campaign.settings')
      ->set('unsubscribe', $this->originalMode)
      ->save();
    parent::tearDown();
  }

  /**
   * Tests that administrators switch the unsubscribe mode.
   */
  public function testSavesUnsubscribeMode(): void {

    $path = 'admin/config/services/lettermint/campaigns';
    $this->drupalGet($path, [], ['Accept' => 'text/html']);
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->createUser(['administer lettermint']));
    $save = (string) $this->t('Save configuration');
    foreach ([UnsubscribeMode::Hosted, UnsubscribeMode::Own] as $mode) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
      $this->submitForm(['unsubscribe' => $mode->value], $save);
      $this->assertSame($mode->value, $this->storedMode());
    }
  }

  /**
   * Gets the stored unsubscribe mode.
   */
  protected function storedMode(): ?string {
    $config_factory = $this->container->get('config.factory');
    $config_factory->reset('lettermint_campaign.settings');
    return $config_factory
      ->get('lettermint_campaign.settings')
      ->get('unsubscribe');
  }

}
