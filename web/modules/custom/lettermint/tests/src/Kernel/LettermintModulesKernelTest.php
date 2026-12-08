<?php

namespace Drupal\Tests\lettermint\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint_broadcast\Service\BroadcastQueue;
use Drupal\symfony_mailer\Address;
use Drupal\symfony_mailer\EmailInterface;
use Drupal\symfony_mailer\MailerPlusInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the Lettermint module works without other custom modules.
 */
#[Group('lettermint')]
#[RunTestsInSeparateProcesses]
class LettermintModulesKernelTest extends KernelTestBase {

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
    'mailer_transport',
    'symfony_mailer',
    'lettermint',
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
      'lettermint_symfony_mailer',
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
    $policy = $this->config('mailer_policy.mailer_policy.lettermint_campaign.subscription');
    $this->assertFalse($policy->isNew());

    // A mail through a Lettermint host is tracked. The null transport ignores
    // the host, and the transport is set before hook_mailer_build().
    $this->installConfig(['system']);
    $this->config('system.site')->set('mail', 'site@example.org')->save();
    $email = $this->container
      ->get(MailerPlusInterface::class)
      ->newEmail('lettermint_transactional.kernel');
    $email->setTo(new Address('kernel.mail@example.org'));
    $email->addCallback(static function (EmailInterface $email): void {
      $email->setTransport('null://smtp.lettermint.co')
        ->setSubject('Kernel test')
        ->setBody(['#markup' => 'A test mail.']);
    }, weight: 100);
    $this->assertTrue($email->send());
    $tracked_messages = LettermintMessage::loadMultiple();
    $this->assertCount(1, $tracked_messages);
    $tracked_message = reset($tracked_messages);
    $this->assertSame(LettermintMessageInterface::STATUS_ACCEPTED, $tracked_message->getStatus());
    $this->assertSame('kernel.mail@example.org', $tracked_message->getEmail());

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

}
