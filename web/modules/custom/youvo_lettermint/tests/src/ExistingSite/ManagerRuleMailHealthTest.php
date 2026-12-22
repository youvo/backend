<?php

namespace Drupal\Tests\youvo_lettermint\ExistingSite;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\creatives\Entity\Creative;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint\Entity\LettermintRouteInterface;
use Drupal\lettermint\Service\LettermintSync;
use Drupal\manager\Plugin\ManagerRule\ManagerRuleInterface;
use Drupal\organizations\Entity\Organization;
use Drupal\projects\Entity\Project;
use Drupal\projects\ProjectInterface;
use Drupal\projects\ProjectState;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the manager rule that warns about organization mails that bounce.
 */
#[Group('youvo_lettermint')]
class ManagerRuleMailHealthTest extends ExistingSiteBase {

  use StringTranslationTrait;

  /**
   * The IDs of the suppressions the test stored.
   *
   * @var string[]
   */
  protected array $suppressionIds = [];

  /**
   * Removes the suppressions of the test.
   */
  protected function tearDown(): void {
    $mirror = $this->container->get('lettermint.suppression_mirror');
    foreach ($this->suppressionIds as $suppression_id) {
      $mirror->remove($suppression_id);
    }
    parent::tearDown();
  }

  /**
   * A suppressed address applies, and the text names the reason.
   */
  public function testSuppressed(): void {

    $email = $this->randomAddress();
    $project = $this->createProject($email);
    $rule = $this->rule();
    $this->assertFalse($rule->applies($project));

    $this->suppress($email);

    $this->assertTrue($rule->applies($project));
    $text = (string) $rule->build($project)['content']['text'];
    $this->assertStringContainsString('hard_bounce', $text);
    $intro = $this->t('Mails to the organization do not arrive: @problem', [
      '@problem' => '',
    ]);
    $this->assertStringContainsString(trim((string) $intro), $text);
  }

  /**
   * A suppression that blocks only newsletters does not apply.
   */
  public function testNewsletterSuppression(): void {

    $state = $this->container->get('state');
    $route_ids = $state->get(LettermintSync::ROUTE_IDS_STATE);
    $transactional = LettermintRoute::loadDefault();
    $this->assertNotNull($transactional);
    $newsletter = LettermintRoute::create([
      'id' => 'test-health-' . mb_strtolower($this->randomMachineName()),
      'label' => 'Test newsletter',
      'route_type' => LettermintRouteInterface::ROUTE_TYPE_BROADCAST,
    ]);
    $newsletter->save();
    $this->markEntityForCleanup($newsletter);
    $synced_ids = [
      $transactional->id() => 'test-transactional',
      $newsletter->id() => 'test-newsletter',
    ];
    $email = $this->randomAddress();
    $project = $this->createProject($email);
    $rule = $this->rule();
    try {
      $state->set(LettermintSync::ROUTE_IDS_STATE, $synced_ids);

      $this->suppress($email, [
        'scope' => 'route',
        'route_id' => 'test-newsletter',
        'applies_to' => 'broadcast',
        'reason' => 'unsubscribe',
      ]);
      $this->suppress($email, [
        'scope' => 'route',
        'route_id' => 'test-newsletter',
        'applies_to' => 'all',
        'reason' => 'spam_complaint',
      ]);
      $this->assertFalse($rule->applies($project));

      // Without a sync, no route ID is known.
      $state->set(LettermintSync::ROUTE_IDS_STATE, []);
      $this->assertTrue($rule->applies($project));
      $state->set(LettermintSync::ROUTE_IDS_STATE, $synced_ids);

      $this->suppress($email, [
        'scope' => 'route',
        'route_id' => 'test-transactional',
        'applies_to' => 'all',
      ]);
      $this->assertTrue($rule->applies($project));
    }
    finally {
      if ($route_ids === NULL) {
        $state->delete(LettermintSync::ROUTE_IDS_STATE);
      }
      else {
        $state->set(LettermintSync::ROUTE_IDS_STATE, $route_ids);
      }
    }
  }

  /**
   * A hard bounce applies until a newer mail was delivered.
   *
   * A newer mail without a delivery status yet, such as a queued one, does not
   * clear it.
   */
  public function testHardBouncedMessage(): void {

    $email = $this->randomAddress();
    $project = $this->createProject($email);
    $created = time();
    $this->createMessage($email, 'hard_bounced', $created);
    $rule = $this->rule();

    $this->assertTrue($rule->applies($project));

    $this->createMessage($email, NULL, $created + 1);

    $this->assertTrue($rule->applies($project));

    $this->createMessage($email, 'delivered', $created + 2);

    $this->assertFalse($rule->applies($project));
  }

  /**
   * A delivered mail does not apply.
   */
  public function testHealthy(): void {

    $email = $this->randomAddress();
    $project = $this->createProject($email);
    $this->createMessage($email, 'delivered', time());

    $this->assertFalse($this->rule()->applies($project));
  }

  /**
   * The address is matched regardless of its case.
   */
  public function testMixedCaseAddress(): void {

    $local_part = 'Jane.X+' . $this->randomMachineName();
    $email = $local_part . '@Example.org';
    $project = $this->createProject($email);
    $rule = $this->rule();
    $this->assertFalse($rule->applies($project));

    $this->suppress(mb_strtolower($email));
    $this->assertTrue($rule->applies($project));

    $other_email = 'Jane.Y+' . $this->randomMachineName() . '@Example.org';
    $other_project = $this->createProject($other_email);
    $this->assertFalse($rule->applies($other_project));
    $this->createMessage(mb_strtolower($other_email), 'hard_bounced', time());
    $this->assertTrue($rule->applies($other_project));
  }

  /**
   * Gets the manager rule.
   */
  protected function rule(): ManagerRuleInterface {
    return $this->container
      ->get('plugin.manager.manager_rules')
      ->createInstance('mail_health');
  }

  /**
   * Gets an address no real row can match.
   */
  protected function randomAddress(): string {
    return mb_strtolower($this->randomMachineName() . '@example.org');
  }

  /**
   * Stores a suppression of an address, by default a hard bounce.
   *
   * @param string $email
   *   The address.
   * @param array<string, string> $values
   *   Values that replace the defaults.
   */
  protected function suppress(string $email, array $values = []): void {
    $suppression_id = 'test-' . $this->randomMachineName();
    $this->suppressionIds[] = $suppression_id;
    $this->container->get('lettermint.suppression_mirror')->upsert($values + [
      'id' => $suppression_id,
      'type' => 'email',
      'value' => $email,
      'reason' => 'hard_bounce',
    ]);
  }

  /**
   * Creates a Lettermint message to an address.
   */
  protected function createMessage(string $email, ?string $delivery_status, int $created): void {
    $message = LettermintMessage::create([
      'email' => $email,
      'delivery_status' => $delivery_status,
      'created' => $created,
    ]);
    $message->save();
    $this->markEntityForCleanup($message);
  }

  /**
   * Creates a project of an organization with the given address.
   */
  protected function createProject(string $email): ProjectInterface {

    $manager = Creative::create([
      'name' => $this->randomMachineName(),
      'mail' => $this->randomMachineName() . '@example.com',
      'status' => 1,
    ]);
    $manager->addRole('creative');
    $manager->addRole('manager');
    $manager->save();
    $this->markEntityForCleanup($manager);

    $organization = Organization::create([
      'name' => $this->randomMachineName(),
      'mail' => $email,
      'field_manager' => $manager,
      'status' => 1,
    ]);
    $organization->addRole('organization');
    $organization->save();
    $this->markEntityForCleanup($organization);

    $project = Project::create([
      'uid' => $organization->id(),
      'title' => $this->randomMachineName(),
      'field_lifecycle' => ProjectState::Draft->value,
    ]);
    $project->save();
    // The project goes first: its result is deleted with it.
    $this->markEntityForCleanup($project);
    $this->markEntityForCleanup($project->getResult());

    return $project;
  }

}
