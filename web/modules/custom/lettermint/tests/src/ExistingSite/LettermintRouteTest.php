<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use Drupal\lettermint\Entity\LettermintRoute;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the Lettermint route config entity.
 */
#[Group('lettermint')]
class LettermintRouteTest extends ExistingSiteBase {

  /**
   * Tests the route types and the single default route.
   */
  public function testDefaultRoute(): void {

    $outgoing = LettermintRoute::create([
      'id' => 'test-outgoing',
      'label' => 'Test outgoing',
      'route_type' => LettermintRoute::ROUTE_TYPE_TRANSACTIONAL,
      'track_opens' => FALSE,
      'track_clicks' => FALSE,
      'default' => TRUE,
    ]);
    $outgoing->save();
    $this->markEntityForCleanup($outgoing);

    $news = LettermintRoute::create([
      'id' => 'test-news',
      'label' => 'Test news',
      'route_type' => LettermintRoute::ROUTE_TYPE_BROADCAST,
      'track_opens' => TRUE,
      'track_clicks' => TRUE,
      'default' => FALSE,
    ]);
    $news->save();
    $this->markEntityForCleanup($news);

    $this->assertFalse($news->isTransactional());
    $this->assertTrue($news->tracksClicks());
    $this->assertTrue($outgoing->isDefault());

    $second = LettermintRoute::create([
      'id' => 'test-outgoing-2',
      'label' => 'Test outgoing 2',
      'route_type' => LettermintRoute::ROUTE_TYPE_TRANSACTIONAL,
      'default' => TRUE,
    ]);
    // Make sure the route is removed if the save unexpectedly succeeds.
    $this->markEntityForCleanup($second);
    $this->expectException(\LogicException::class);
    $second->save();
  }

}
