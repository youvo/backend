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
  }

}
