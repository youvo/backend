<?php

namespace Drupal\Tests\lettermint\Kernel;

use Drupal\Core\Config\MemoryStorage;
use Drupal\Core\Extension\ModuleUninstallValidatorException;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\lettermint\Controller\WebhookController;
use Drupal\lettermint\Hook\PrivacyHooks;
use Drupal\lettermint\Hook\SuppressionHooks;
use Drupal\lettermint\Service\LettermintSync;
use Drupal\lettermint\Service\WebhookHealth;
use Drupal\lettermint\Service\WebhookStatus;
use Drupal\lettermint_broadcast\Service\BroadcastPayloads;
use Drupal\lettermint_broadcast\Service\BroadcastQueue;
use Drupal\lettermint_campaign\Hook\CampaignCronHooks;
use Drupal\lettermint_campaign\Hook\SubscriptionHousekeepingHooks;
use Drupal\lettermint_campaign\Service\CampaignSender;
use Drupal\lettermint_checks\Service\CheckRuns;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests installing and uninstalling the Lettermint modules one by one.
 *
 * The modules come only from the module installer, so each one gets exactly
 * the dependencies its info file declares.
 */
#[Group('lettermint')]
#[RunTestsInSeparateProcesses]
class LettermintInstallKernelTest extends KernelTestBase {

  /**
   * The modules to enable.
   *
   * @var string[]
   */
  protected static $modules = [
    'system',
    'user',
  ];

  /**
   * Installs the user data table, which every uninstall writes to.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('user', ['users_data']);
  }

  /**
   * Tests that each module installs alone with its declared dependencies.
   */
  public function testModulesInstallAlone(): void {

    $module_installer = $this->container->get('module_installer');
    $modules = [
      'lettermint',
      'lettermint_transactional',
      'lettermint_broadcast',
      'lettermint_campaign',
      'lettermint_checks',
      'lettermint_dev',
    ];
    foreach ($modules as $module) {
      $module_installer->install([$module]);
      $installed = \Drupal::moduleHandler()->moduleExists($module);
      $this->assertTrue($installed, $module);
      // Uninstalling the base module takes all the others with it.
      $module_installer->uninstall(['lettermint']);
      $installed = \Drupal::moduleHandler()->moduleExists($module);
      $this->assertFalse($installed, $module);
    }

    // The mailer submodule comes last, because its symfony_mailer modules
    // stay installed.
    $module_installer->install(['lettermint_symfony_mailer']);
    $module_handler = \Drupal::moduleHandler();
    $expected_modules = [
      'lettermint_symfony_mailer',
      'lettermint_transactional',
      'mailer_policy',
      'symfony_mailer',
    ];
    foreach ($expected_modules as $module) {
      $this->assertTrue($module_handler->moduleExists($module), $module);
    }
  }

  /**
   * Tests uninstalling the modules.
   *
   * Uninstalling the transactional module is refused while a mail interface
   * uses its mail plugin. Uninstalling the modules leaves none of their State
   * keys, queues or key-value collections behind.
   */
  public function testUninstall(): void {

    $module_installer = $this->container->get('module_installer');
    $module_installer->install([
      'lettermint_campaign',
      'lettermint_checks',
      'lettermint_dev',
    ]);
    // The rebuilt container has the validator of the transactional module.
    $module_installer = $this->container->get('module_installer');

    // Kernel tests override system.mail in settings, so the test does too.
    $GLOBALS['config']['system.mail']['interface']['lettermint_checks'] = 'lettermint';
    $this->container->get('config.factory')->reset('system.mail');
    $reasons = $module_installer->validateUninstall(['lettermint_transactional']);
    $this->assertSame(
      'The Lettermint mail plugin sends the mails of <em class="placeholder">lettermint_checks</em>; choose another mail plugin for them in the system.mail configuration first',
      (string) $reasons['lettermint_transactional'][0],
    );
    try {
      $module_installer->uninstall(['lettermint']);
      $this->fail('The uninstall was not refused.');
    }
    catch (ModuleUninstallValidatorException) {
      // Refused, as expected.
    }
    $this->assertTrue(\Drupal::moduleHandler()->moduleExists('lettermint'));

    // A config import checks the mail interfaces it imports.
    $validator = $this->container
      ->get('lettermint_transactional.mail_plugin_uninstall_validator');
    $source_storage = new MemoryStorage();
    $source_storage->write('system.mail', [
      'interface' => [
        'default' => 'php_mail',
        'lettermint_checks' => 'lettermint',
        'lettermint_campaign' => 'lettermint',
      ],
    ]);
    $import_reasons = $validator->validateConfigImport('lettermint_transactional', $source_storage);
    $this->assertStringContainsString('lettermint_checks, lettermint_campaign', (string) $import_reasons[0]);
    $other_module = 'lettermint_checks';
    $other_reasons = $validator->validateConfigImport($other_module, $source_storage);
    $this->assertSame([], $other_reasons);
    $empty_storage = new MemoryStorage();
    $empty_reasons = $validator->validateConfigImport('lettermint_transactional', $empty_storage);
    $this->assertSame([], $empty_reasons);

    unset($GLOBALS['config']['system.mail']['interface']['lettermint_checks']);
    $this->container->get('config.factory')->reset('system.mail');
    $reasons = $module_installer->validateUninstall(['lettermint_transactional']);
    $this->assertSame([], $reasons);

    // What the modules leave behind while they run.
    $state_keys = [
      LettermintSync::ROUTE_IDS_STATE,
      PrivacyHooks::CLEANUP_STATE,
      SuppressionHooks::SYNC_STATE,
      WebhookHealth::STATE,
      WebhookStatus::TEST_STATE,
      CampaignCronHooks::CLOSE_SENT_STATE,
      SubscriptionHousekeepingHooks::DELETE_STATE,
      SubscriptionHousekeepingHooks::REMIND_STATE,
    ];
    $state = $this->container->get('state');
    foreach ($state_keys as $state_key) {
      $state->set($state_key, 1);
    }
    $queues = [
      WebhookController::QUEUE,
      BroadcastQueue::QUEUE,
      CampaignSender::QUEUE,
    ];
    $queue_factory = $this->container->get('queue');
    foreach ($queues as $queue_name) {
      $queue_factory->get($queue_name)->createItem(['item' => 1]);
    }
    $key_value = $this->container->get('keyvalue');
    $key_value->get(CampaignSender::SENDING_COLLECTION)->set('1', 'sending');
    $key_value_expirable = $this->container->get('keyvalue.expirable');
    $expirable_collections = [
      BroadcastPayloads::COLLECTION,
      CheckRuns::COLLECTION,
    ];
    foreach ($expirable_collections as $collection) {
      $expirable_store = $key_value_expirable->get($collection);
      $this->assertInstanceOf(KeyValueStoreExpirableInterface::class, $expirable_store);
      $expirable_store->setWithExpire('1', 'payload', 3600);
    }

    $module_installer->uninstall(['lettermint']);
    $this->assertFalse(\Drupal::moduleHandler()->moduleExists('lettermint'));

    // State keeps its values in the key-value collection "state".
    $state_values = $this->container
      ->get('keyvalue')
      ->get('state')
      ->getMultiple($state_keys);
    $this->assertSame([], $state_values);
    $queue_factory = $this->container->get('queue');
    foreach ($queues as $queue_name) {
      $queue = $queue_factory->get($queue_name);
      $this->assertSame(0, $queue->numberOfItems(), $queue_name);
    }
    $sending = $this->container
      ->get('keyvalue')
      ->get(CampaignSender::SENDING_COLLECTION);
    $this->assertSame([], $sending->getAll());
    $key_value_expirable = $this->container->get('keyvalue.expirable');
    foreach ($expirable_collections as $collection) {
      $expirable_store = $key_value_expirable->get($collection);
      $this->assertSame([], $expirable_store->getAll(), $collection);
    }
  }

}
