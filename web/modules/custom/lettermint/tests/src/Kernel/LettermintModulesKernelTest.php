<?php

namespace Drupal\Tests\lettermint\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintRoute;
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
   * @var string[]
   */
  protected static $modules = ['system', 'user', 'options', 'lettermint'];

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

    $route = LettermintRoute::create([
      'id' => 'outgoing',
      'label' => 'Outgoing',
      'route_type' => LettermintRoute::ROUTE_TYPE_TRANSACTIONAL,
      'default' => TRUE,
    ]);
    $route->save();
    $this->assertSame('outgoing', LettermintRoute::loadDefault()?->id());

    $this->installEntitySchema('lettermint_message');
    $this->installEntitySchema('lettermint_message_link');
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
  }

}
