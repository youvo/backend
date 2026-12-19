<?php

namespace Drupal\Tests\lettermint_symfony_mailer\ExistingSite;

use Drupal\Core\Form\FormState;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint\Event\LettermintWebhook;
use Drupal\lettermint_checks\CheckStatus;
use Drupal\lettermint_checks\Form\CheckRunForm;
use Drupal\lettermint_checks\Plugin\LettermintCheckScenario\LettermintCheckScenarioInterface;
use Drupal\mailer_transport\Entity\Transport;
use Drupal\symfony_mailer\EmailInterface;
use Drupal\symfony_mailer\MailerPlusInterface;
use Drupal\symfony_mailer\Processor\CallbackEmailProcessor;
use Drupal\Tests\lettermint_checks\Traits\CheckRunTestTrait;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the transactional check scenarios through symfony_mailer.
 */
#[Group('lettermint_symfony_mailer')]
class TransactionalScenariosTest extends ExistingSiteBase {

  use CheckRunTestTrait;
  use StringTranslationTrait;

  /**
   * The default transport override from before the test, if any.
   */
  protected ?string $originalTransportOverride;

  /**
   * Makes a Lettermint null transport the default and configures webhooks.
   *
   * The null transport ignores its host, so nothing leaves the site. The
   * default transport is overridden in this process only, like settings.php
   * does, so the site's config stays unchanged.
   */
  protected function setUp(): void {

    parent::setUp();

    $this->setWebhookSecret('whsec_test');
    $settings = Settings::getAll();
    $settings['lettermint']['team_token'] = 'test-team-token';
    $settings['lettermint']['webhook_id'] = 'test-webhook';
    new Settings($settings);

    $transport = Transport::create([
      'id' => 'test_lettermint_' . mb_strtolower($this->randomMachineName()),
      'label' => 'Test Lettermint',
      'plugin' => 'dsn',
      'configuration' => ['dsn' => 'null://smtp.lettermint.co'],
    ]);
    $transport->save();
    $this->markEntityForCleanup($transport);
    $this->originalTransportOverride = $GLOBALS['config']['mailer_transport.settings']['default_transport'] ?? NULL;
    $this->overrideDefaultTransport((string) $transport->id());
  }

  /**
   * Restores the default transport and removes runs and queue items.
   */
  protected function tearDown(): void {
    $this->overrideDefaultTransport($this->originalTransportOverride);
    $this->cleanupRuns();
    parent::tearDown();
  }

  /**
   * Tests that a check mail gives a test message with the run's tags.
   *
   * A normal mail sent meanwhile stays untagged and not test.
   */
  public function testCheckMailIsTaggedTest(): void {

    $subjects = [];
    $mailer = $this->container->get(MailerPlusInterface::class);
    $mailer->addProcessor(new CallbackEmailProcessor(
      id: 'lettermint_checks_test_subject',
      postSend: static function (EmailInterface $email) use (&$subjects): void {
        $subjects[$email->getTag()] = $email->getSubject();
      },
    ));

    $run_id = $this->start('transactional_delivered');
    $messages = $this->runMessages($run_id);
    $this->assertCount(1, $messages);
    $message = $messages[0];
    $this->assertTrue($message->isTest());
    $this->assertSame($run_id, $message->getTag('check'));
    $this->assertSame('transactional_delivered', $message->getTag('check_scenario'));
    $default_route_id = LettermintRoute::loadDefault()?->id();
    $this->assertSame($default_route_id, $message->getRouteId());
    $this->assertSame(LettermintCheckScenarioInterface::OK, $message->getEmail());
    $subject = $subjects['lettermint_checks.check.delivery'] ?? NULL;
    $this->assertSame('[Check] Lettermint delivery check', $subject);

    $address = 'check.plain+' . mb_strtolower($this->randomMachineName()) . '@example.org';
    $email = $mailer->newEmail('lettermint_checks.test');
    $email->setTo($address);
    $email->addCallback(static function (EmailInterface $email): void {
      $email->setSubject('Lettermint test')
        ->setBody(['#markup' => 'A test mail.']);
    });
    $this->assertTrue($email->send());

    $plain_ids = \Drupal::entityQuery('lettermint_message')
      ->accessCheck(FALSE)
      ->condition('email', $address)
      ->execute();
    $plain_messages = LettermintMessage::loadMultiple($plain_ids);
    $this->assertCount(1, $plain_messages);
    $plain = reset($plain_messages);
    $this->markEntityForCleanup($plain);
    $this->assertFalse($plain->isTest());
    $this->assertNull($plain->getTag('check'));
    $this->assertNull($plain->getTag('check_scenario'));
  }

  /**
   * Tests that each scenario passes with the webhooks Lettermint sends.
   *
   * The hard bounce passes with both outcomes: the bounce and suppression of
   * a first run, and "suppressed" once an earlier run suppressed the address.
   */
  public function testScenariosPass(): void {

    $created = LettermintWebhook::MessageCreated;
    $delivered = LettermintWebhook::MessageDelivered;
    $hard_bounced = LettermintWebhook::MessageHardBounced;

    $run_id = $this->start('transactional_delivered');
    $message = $this->runMessages($run_id)[0];
    $data = ['message_id' => 'lm-' . $this->randomMachineName()];
    $this->deliver($created, $message, $data);
    $this->assertStatus(CheckStatus::Waiting, $run_id);
    $this->deliver($delivered, $message, $data);
    $this->assertStatus(CheckStatus::Passed, $run_id);

    $run_id = $this->start('transactional_hard_bounce');
    $message = $this->runMessages($run_id)[0];
    $this->deliver($hard_bounced, $message);
    $this->assertStatus(CheckStatus::Waiting, $run_id);
    $this->deliverSuppression(LettermintCheckScenarioInterface::HARD_BOUNCE);
    $this->assertStatus(CheckStatus::Passed, $run_id);

    $run_id = $this->start('transactional_hard_bounce');
    $message = $this->runMessages($run_id)[0];
    $this->deliver(LettermintWebhook::MessageSuppressed, $message);
    $this->assertStatus(CheckStatus::Passed, $run_id);

    $run_id = $this->start('transactional_soft_bounce');
    $message = $this->runMessages($run_id)[0];
    $this->deliver(LettermintWebhook::MessageSoftBounced, $message);
    $this->assertStatus(CheckStatus::Passed, $run_id);

    $run_id = $this->start('transactional_out_of_band_bounce');
    $message = $this->runMessages($run_id)[0];
    $this->deliver($delivered, $message);
    $this->assertStatus(CheckStatus::Waiting, $run_id);
    $this->deliver($hard_bounced, $message);
    $this->assertStatus(CheckStatus::Passed, $run_id);
  }

  /**
   * Tests that the requirements list a default transport of another host.
   */
  public function testRequiresLettermintTransport(): void {

    $scenario = $this->scenario('transactional_delivered');
    $this->assertSame([], $scenario->requirements());

    $this->overrideDefaultTransport('sendmail');
    $requirements = array_map('strval', $scenario->requirements());
    $no_transport = $this->t('The check mail does not go through a Lettermint transport.');
    $this->assertContains((string) $no_transport, $requirements);
  }

  /**
   * Tests that the Run button of the checks page starts a run it then shows.
   *
   * The form is submitted in this process, which has the test's transport
   * and settings; the page is fetched over HTTP.
   */
  public function testRunButtonStartsRun(): void {

    $before = array_column($this->checkRuns()->recent(100), 'id');
    $form_state = new FormState();
    $form_state->setValues([
      'run_transactional_delivered' => (string) $this->t('Run'),
    ]);
    \Drupal::formBuilder()->submitForm(CheckRunForm::class, $form_state);
    $this->assertSame([], $form_state->getErrors());

    $new_runs = [];
    foreach ($this->checkRuns()->recent(100) as $run) {
      if (!in_array($run['id'], $before, TRUE)) {
        $new_runs[] = $run;
      }
    }
    $this->assertCount(1, $new_runs);
    $this->runIds[] = $new_runs[0]['id'];
    $this->assertSame('transactional_delivered', $new_runs[0]['scenario']);
    foreach ($this->runMessages($new_runs[0]['id']) as $message) {
      $this->markEntityForCleanup($message);
    }

    $this->drupalLogin($this->createUser(['run lettermint checks']));
    $this->drupalGet('admin/config/services/lettermint/checks');
    $label = $this->t('Transactional: delivered');
    $xpath = '//details[contains(., "' . $label . '")]';
    $text = $this->assertSession()->elementExists('xpath', $xpath)->getText();
    $this->assertStringContainsString(LettermintCheckScenarioInterface::OK, $text);
  }

  /**
   * Starts a run of a scenario and marks its messages for cleanup.
   *
   * @return string
   *   The run ID.
   */
  protected function start(string $plugin_id): string {
    $run_id = $this->checkRuns()->start($this->scenario($plugin_id), []);
    $this->runIds[] = $run_id;
    foreach ($this->runMessages($run_id) as $message) {
      $this->markEntityForCleanup($message);
    }
    return $run_id;
  }

  /**
   * Creates a scenario.
   */
  protected function scenario(string $plugin_id): LettermintCheckScenarioInterface {
    return \Drupal::service('plugin.manager.lettermint_check_scenario')
      ->createInstance($plugin_id);
  }

  /**
   * Overrides the default transport in this process, or removes the override.
   */
  protected function overrideDefaultTransport(?string $transport_id): void {
    if ($transport_id === NULL) {
      unset($GLOBALS['config']['mailer_transport.settings']['default_transport']);
    }
    else {
      $GLOBALS['config']['mailer_transport.settings']['default_transport'] = $transport_id;
    }
    \Drupal::configFactory()->reset('mailer_transport.settings');
  }

}
