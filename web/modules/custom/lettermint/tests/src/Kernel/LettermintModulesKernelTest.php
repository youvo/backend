<?php

namespace Drupal\Tests\lettermint\Kernel;

use Drupal\KernelTests\KernelTestBase;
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
  }

}
