<?php

namespace Drupal\Tests\lettermint\Kernel;

use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint_broadcast\Service\BroadcastQueue;
use Drupal\lettermint_broadcast\Service\LocalTestMailer;
use Drupal\lettermint_campaign\Entity\Topic;
use Drupal\lettermint_campaign\Service\ConfirmationMailer;
use Drupal\lettermint_checks\Service\CheckMailer;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the Lettermint module works without other custom modules.
 */
#[Group('lettermint')]
#[RunTestsInSeparateProcesses]
class LettermintModulesKernelTest extends KernelTestBase {

  use AssertMailTrait;

  /**
   * The modules to enable.
   *
   * The test installs lettermint_transactional itself, so that its optional
   * config and hook_modules_installed() run like on a real site.
   *
   * @var string[]
   */
  protected static $modules = [
    'system',
    'user',
    'options',
    'filter',
    'lettermint',
    'lettermint_transactional_test',
  ];

  /**
   * Tests that the module installs alone.
   */
  public function testModulesInstallAlone(): void {

    $this->installConfig(['lettermint']);
    $events = $this->config('lettermint.settings')->get('webhook.events');
    $this->assertCount(13, $events);
    $sent = $this->container
      ->get('lettermint.webhook_config')
      ->getEvents();
    $this->assertCount(13, $sent);

    $this->installEntitySchema('user');
    $this->installEntitySchema('lettermint_message');
    $this->installEntitySchema('lettermint_message_link');
    // The module installer installs the optional outgoing route and then
    // makes it the default.
    $module_installer = $this->container->get('module_installer');
    $module_installer->install([
      'lettermint_broadcast',
      'lettermint_campaign',
      'lettermint_checks',
      'lettermint_transactional',
    ]);
    $this->assertSame('outgoing', LettermintRoute::loadDefault()?->id());
    $container = $this->container;
    $this->assertTrue($container->has('plugin.manager.lettermint_broadcast_builder'));
    $queue = $container->get('lettermint_broadcast.queue');
    $this->assertInstanceOf(BroadcastQueue::class, $queue);
    $worker_manager = $container->get('plugin.manager.queue_worker');
    $this->assertTrue($worker_manager->hasDefinition(BroadcastQueue::QUEUE));
    $entity_type_manager = \Drupal::entityTypeManager();
    $this->assertNotNull($entity_type_manager->getDefinition('lettermint_topic'));
    $this->assertNotNull($entity_type_manager->getDefinition('lettermint_subscription'));
    $this->assertNotNull($entity_type_manager->getDefinition('lettermint_campaign'));
    $audience_manager = $container->get('plugin.manager.lettermint_campaign_audience');
    $this->assertTrue($audience_manager->hasDefinition('topic_subscribers'));
    $this->assertTrue($container->has('plugin.manager.lettermint_campaign_promotion'));
    // The mails go through core's mail manager. Core's test mail collector
    // reads the wording, the Lettermint plugin tracks the transactional mail.
    $this->installConfig(['system']);
    $this->config('system.site')->set('mail', 'site@example.org')->save();
    $user = User::create([
      'name' => 'kernel_subscriber',
      'mail' => 'Kernel.Subscriber+topic@example.org',
    ]);
    $user->save();
    $topic = Topic::create([
      'id' => 'kernel_topic',
      'label' => 'News & "Updates"',
    ]);
    $confirmation_mailer = $container->get('lettermint_campaign.confirmation_mailer');
    $this->assertInstanceOf(ConfirmationMailer::class, $confirmation_mailer);
    $confirm_url = 'https://example.org/subscription/confirm/kernel-token';
    $this->assertTrue($confirmation_mailer->sendConfirmation($user, $topic, $confirm_url, FALSE));
    $this->assertTrue($confirmation_mailer->sendConfirmation($user, $topic, $confirm_url, TRUE));

    $local_test_mailer = $container->get('lettermint_broadcast.local_test_mailer');
    $this->assertInstanceOf(LocalTestMailer::class, $local_test_mailer);
    $local_test_mailer->send('Broadcast Test <broadcast@example.org>', ['a@example.org', 'b@example.org'], 'Kernel subject', '<p>The <b>HTML</b> body</p>', 'The text body');
    $local_test_mailer->send('broadcast@example.org', ['c@example.org'], 'HTML only', '<p>Only HTML</p>', NULL);

    $mails = $this->getMails();
    $this->assertCount(4, $mails);
    $this->assertSame('lettermint_campaign_confirmation', $mails[0]['id']);
    $this->assertSame('Kernel.Subscriber+topic@example.org', $mails[0]['to']);
    $this->assertSame('Please confirm your subscription to News & "Updates"', $mails[0]['subject']);
    $this->assertStringContainsString('Thank you for subscribing to News & "Updates".', $mails[0]['body']);
    $this->assertStringContainsString($confirm_url, $mails[0]['body']);
    $this->assertSame('lettermint_campaign_reminder', $mails[1]['id']);
    $this->assertSame('Reminder: please confirm your subscription to News & "Updates"', $mails[1]['subject']);
    $this->assertStringContainsString('You have not confirmed your subscription to News & "Updates" yet.', $mails[1]['body']);
    $this->assertStringContainsString($confirm_url, $mails[1]['body']);
    $this->assertSame('lettermint_broadcast_local_test', $mails[2]['id']);
    $this->assertSame('a@example.org, b@example.org', $mails[2]['to']);
    $this->assertSame('Broadcast Test <broadcast@example.org>', $mails[2]['headers']['From']);
    $this->assertSame('Kernel subject', $mails[2]['subject']);
    $this->assertStringContainsString('The text body', $mails[2]['body']);
    $this->assertStringNotContainsString('HTML', $mails[2]['body']);
    $this->assertSame('broadcast@example.org', $mails[3]['headers']['From']);
    $this->assertStringContainsString('Only HTML', $mails[3]['body']);

    // Mails through the Lettermint plugin and a Lettermint host are tracked.
    // Kernel tests override system.mail in settings, so the test does too. The
    // null transport ignores the host.
    $GLOBALS['config']['system.mail']['interface']['default'] = 'lettermint';
    $GLOBALS['config']['system.mail']['mailer_dsn']['scheme'] = 'null';
    $GLOBALS['config']['system.mail']['mailer_dsn']['host'] = 'smtp.lettermint.co';
    $this->container->get('config.factory')->reset('system.mail');
    $message = $this->container
      ->get('plugin.manager.mail')
      ->mail('lettermint_transactional_test', 'notice', 'Kernel.Mail+tag@example.org', 'en');
    $this->assertTrue($message['result']);
    $tracked_messages = LettermintMessage::loadMultiple($this->messageIds('Kernel.Mail+tag@example.org'));
    $this->assertCount(1, $tracked_messages);
    $tracked_message = reset($tracked_messages);
    $this->assertSame(LettermintMessageInterface::STATUS_ACCEPTED, $tracked_message->getStatus());

    $check_mailer = $container->get('lettermint_checks.check_mailer');
    $this->assertInstanceOf(CheckMailer::class, $check_mailer);
    $this->assertTrue($check_mailer->sendCheck('Check.Kernel+Run@Example.org', 'kernel-run', 'transactional_delivered'));
    $check_messages = LettermintMessage::loadMultiple($this->messageIds('Check.Kernel+Run@Example.org'));
    $this->assertCount(1, $check_messages);
    $check_message = reset($check_messages);
    $this->assertTrue($check_message->isTest());
    $this->assertSame('kernel-run', $check_message->getTag('check'));
    $this->assertSame('transactional_delivered', $check_message->getTag('check_scenario'));

    $message = LettermintMessage::create([
      'message_type' => 'transactional',
      'route' => 'outgoing',
    ]);
    $message->addTag('topic', 'invite');
    $message->save();
    $this->assertSame('invite', LettermintMessage::load($message->id())?->getTag('topic'));

    $this->installEntitySchema('lettermint_event');
    $envelope = [
      'id' => 'evt-kernel',
      'event' => 'message.delivered',
      'data' => ['message_id' => 'lm-kernel'],
    ];
    $store = $this->container->get('lettermint.event_store');
    $this->assertNotNull($store->storeOnce($envelope));
    $this->assertNull($store->storeOnce($envelope));
    $count = $this->container->get('entity_type.manager')->getStorage('lettermint_event')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('event_id', 'evt-kernel')
      ->count()
      ->execute();
    $this->assertSame(1, (int) $count);

    $this->installEntitySchema('lettermint_suppression');
    $mirror = $this->container->get('lettermint.suppression_mirror');
    $suppression = $mirror->upsert([
      'id' => 'sup-kernel',
      'type' => 'email',
      'value' => 'Kernel@Example.org',
    ]);
    $found = $mirror->forEmail('kernel@example.org');
    $this->assertSame([(int) $suppression->id()], array_keys($found));

    // On a site with its own default route, the install keeps that one.
    $this->installSchema('user', ['users_data']);
    $module_installer->uninstall(['lettermint_transactional']);
    LettermintRoute::load('outgoing')->delete();
    LettermintRoute::create([
      'id' => 'other',
      'label' => 'Other',
      'route_type' => LettermintRoute::ROUTE_TYPE_TRANSACTIONAL,
      'default' => TRUE,
    ])->save();
    $module_installer->install(['lettermint_transactional']);
    $this->assertSame('other', LettermintRoute::loadDefault()->id());
    $this->assertFalse(LettermintRoute::load('outgoing')->isDefault());
  }

  /**
   * Loads the IDs of the tracked messages to an address.
   *
   * @return int[]|string[]
   *   The message IDs.
   */
  protected function messageIds(string $email): array {
    return \Drupal::entityQuery('lettermint_message')
      ->accessCheck(FALSE)
      ->condition('email', $email)
      ->execute();
  }

}
