<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use Drupal\Core\Config\Config;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the access to the Lettermint settings form and its event checkboxes.
 */
#[Group('lettermint')]
class LettermintSettingsFormTest extends ExistingSiteBase {

  use StringTranslationTrait;

  /**
   * The settings before the test.
   *
   * @var array<string, mixed>
   */
  protected ?array $originalSettings = NULL;

  /**
   * Saves the settings.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->originalSettings = $this->getSettings()->getRawData();
  }

  /**
   * Restores the settings.
   */
  protected function tearDown(): void {
    if ($this->originalSettings !== NULL) {
      $this->getSettings()->setData($this->originalSettings)->save();
    }
    parent::tearDown();
  }

  /**
   * Tests that only administrators open the form.
   */
  public function testAccess(): void {

    // With an Accept header, as browsers send: without one, core's JSON:API
    // exception subscriber triggers a deprecation on the 403.
    $this->drupalGet('admin/config/services/lettermint', [], ['Accept' => 'text/html']);
    $this->assertSession()->statusCodeEquals(403);

    $this->drupalLogin($this->createUser(['administer lettermint']));
    $this->drupalGet('admin/config/services/lettermint');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('/lettermint/webhook');

    // The URL to copy has no language prefix, whatever the admin's language.
    $this->drupalGet('en/admin/config/services/lettermint');
    $this->assertSession()->pageTextContains('/lettermint/webhook');
    $this->assertSession()->pageTextNotContains('/en/lettermint/webhook');
  }

  /**
   * Tests that required events stay on and optional events can be switched.
   */
  public function testRequiredEventsStayOn(): void {

    $this->drupalLogin($this->createUser(['administer lettermint']));
    $this->drupalGet('admin/config/services/lettermint');
    $this->assertSession()->fieldDisabled('webhook[events][Engagement][message.opened]');
    $this->assertSession()->fieldEnabled('webhook[events][Delivery][message.sent]');

    $save = (string) $this->t('Save configuration');
    $this->submitForm(['webhook[events][Delivery][message.sent]' => TRUE], $save);
    $events = $this->getSettings()->get('webhook.events');
    $this->assertContains('message.sent', $events);
    $this->assertContains('message.opened', $events);

    // A config without the required events still sends them.
    $this->getSettings()->set('webhook.events', [])->save();
    $events = \Drupal::service('lettermint.webhook_config')->getEvents();
    $this->assertContains('message.opened', $events);
    $this->assertNotContains('message.sent', $events);
  }

  /**
   * Tests that the delivery mode of the webhook is saved.
   */
  public function testDeliveryMode(): void {

    $this->drupalLogin($this->createUser(['administer lettermint']));
    $this->drupalGet('admin/config/services/lettermint');
    $save = (string) $this->t('Save configuration');
    $this->submitForm(['webhook[delivery_mode]' => 'sandbox'], $save);

    $delivery_mode = $this->getSettings()->get('webhook.delivery_mode');
    $this->assertSame('sandbox', $delivery_mode);
    $this->assertSession()
      ->fieldValueEquals('webhook[delivery_mode]', 'sandbox');
  }

  /**
   * Gets the editable settings.
   */
  protected function getSettings(): Config {
    return \Drupal::configFactory()->getEditable('lettermint.settings');
  }

}
