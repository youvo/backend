<?php

namespace Drupal\Tests\youvo_lettermint\ExistingSite;

use Drupal\creatives\Entity\Creative;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint\Entity\LettermintRouteInterface;
use Drupal\lettermint\Service\TrackingPolicy;
use Drupal\lettermint_campaign\Entity\Campaign;
use Drupal\organizations\Entity\Organization;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the mail tracking consent and the segment tag of campaign messages.
 */
#[Group('youvo_lettermint')]
class CampaignHooksTest extends ExistingSiteBase {

  /**
   * A withdrawn consent switches tracking off, a given or empty one doesn't.
   */
  public function testTrackingConsent(): void {

    $route = $this->createRoute(TRUE);
    $policy = $this->policy();
    $tracked = ['opens' => TRUE, 'clicks' => TRUE];
    $untracked = ['opens' => FALSE, 'clicks' => FALSE];

    $withdrawn = $this->createCreative(['field_mail_tracking' => FALSE]);
    $message = $this->createMessage($route, $withdrawn);
    $this->assertSame($untracked, $policy->decide($message));

    $consented = $this->createCreative(['field_mail_tracking' => TRUE]);
    $message = $this->createMessage($route, $consented);
    $this->assertSame($tracked, $policy->decide($message));

    // Users from before the field have no value, and count as consented.
    $unset = $this->createCreative(['field_mail_tracking' => []]);
    $this->assertTrue($unset->get('field_mail_tracking')->isEmpty());
    $message = $this->createMessage($route, $unset);
    $this->assertSame($tracked, $policy->decide($message));

    // Organizations withdraw their consent the same way.
    $organization = $this->createOrganization('organization');
    $message = $this->createMessage($route, $organization);
    $this->assertSame($tracked, $policy->decide($message));
    $organization->set('field_mail_tracking', FALSE)->save();
    $this->assertSame($untracked, $policy->decide($message));

    $message = LettermintMessage::create([
      'message_type' => LettermintRouteInterface::ROUTE_TYPE_BROADCAST,
      'route' => $route->id(),
    ]);
    $this->assertSame($tracked, $policy->decide($message));
  }

  /**
   * The consent never switches tracking on.
   */
  public function testTrackingNeverSwitchedOn(): void {
    $consented = $this->createCreative(['field_mail_tracking' => TRUE]);
    $message = $this->createMessage($this->createRoute(FALSE), $consented);
    $expected = ['opens' => FALSE, 'clicks' => FALSE];
    $this->assertSame($expected, $this->policy()->decide($message));
  }

  /**
   * A consent withdrawn after sending stops the tracking of sent messages.
   */
  public function testTrackingWithdrawnLater(): void {

    $creative = $this->createCreative(['field_mail_tracking' => TRUE]);
    $message = $this->createMessage($this->createRoute(TRUE), $creative);
    $policy = $this->policy();
    $message->setTracking($policy->decide($message));
    $this->assertSame(['opens' => TRUE, 'clicks' => TRUE], $policy->stillTracked($message));

    $creative->set('field_mail_tracking', FALSE)->save();

    $this->assertSame(['opens' => FALSE, 'clicks' => FALSE], $policy->stillTracked($message));
  }

  /**
   * Creatives, organizations and prospects get their segment, staff none.
   */
  public function testSegment(): void {

    $creative = $this->createCreative();
    $this->assertSame('creative', $this->segment($creative));

    $prospect = $this->createOrganization('prospect');
    $this->assertSame('prospect', $this->segment($prospect));

    $organization = $this->createOrganization('organization');
    $this->assertSame('organization', $this->segment($organization));

    $staff = $this->createUser([], NULL, FALSE, [
      'mail' => $this->randomAddress(),
      'roles' => ['supervisor'],
    ]);
    $this->assertNull($this->segment($staff));
  }

  /**
   * Gets the tracking policy.
   */
  protected function policy(): TrackingPolicy {
    return $this->container->get('lettermint.tracking_policy');
  }

  /**
   * Gets the segment tag the campaign hook gives a message to the user.
   */
  protected function segment(UserInterface $user): ?string {
    $message = LettermintMessage::create([
      'message_type' => LettermintRouteInterface::ROUTE_TYPE_BROADCAST,
      'user' => $user->id(),
    ]);
    $campaign = Campaign::create();
    $this->container
      ->get('module_handler')
      ->alter('lettermint_campaign_recipient', $message, $campaign, $user);
    return $message->getTag('segment');
  }

  /**
   * Creates a broadcast route that tracks opens and clicks, or neither.
   */
  protected function createRoute(bool $tracked): LettermintRouteInterface {
    $route = LettermintRoute::create([
      'id' => 'test-' . mb_strtolower($this->randomMachineName()),
      'label' => $this->randomMachineName(),
      'route_type' => LettermintRouteInterface::ROUTE_TYPE_BROADCAST,
      'track_opens' => $tracked,
      'track_clicks' => $tracked,
    ]);
    $route->save();
    $this->markEntityForCleanup($route);
    return $route;
  }

  /**
   * Creates an unsaved broadcast message of the route to the user.
   */
  protected function createMessage(LettermintRouteInterface $route, UserInterface $user): LettermintMessageInterface {
    return LettermintMessage::create([
      'message_type' => LettermintRouteInterface::ROUTE_TYPE_BROADCAST,
      'route' => $route->id(),
      'user' => $user->id(),
    ]);
  }

  /**
   * Creates a creative.
   */
  protected function createCreative(array $values = []): Creative {
    $creative = Creative::create($values + [
      'name' => $this->randomMachineName(),
      'mail' => $this->randomAddress(),
      'status' => 1,
    ]);
    $creative->addRole('creative');
    $creative->save();
    $this->markEntityForCleanup($creative);
    return $creative;
  }

  /**
   * Creates an organization with the role.
   */
  protected function createOrganization(string $role): Organization {
    $organization = Organization::create([
      'type' => 'organization',
      'name' => $this->randomMachineName(),
      'mail' => $this->randomAddress(),
      'status' => 1,
    ]);
    $organization->addRole($role);
    $organization->save();
    $this->markEntityForCleanup($organization);
    return $organization;
  }

  /**
   * Gets an address no real row can match.
   */
  protected function randomAddress(): string {
    return mb_strtolower($this->randomMachineName() . '@example.org');
  }

}
