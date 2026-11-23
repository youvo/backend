<?php

namespace Drupal\Tests\logbook\ExistingSite;

use Drupal\Component\Serialization\Json;
use Drupal\correspondence\CorrespondenceInterface;
use Drupal\correspondence\Entity\Correspondence;
use Drupal\creatives\Entity\Creative;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\logbook\Entity\Log;
use Drupal\logbook\LogInterface;
use Drupal\organizations\Entity\Organization;
use Drupal\projects\Entity\Project;
use Drupal\projects\ProjectInterface;
use Drupal\projects\ProjectState;
use Drupal\Tests\lettermint\Traits\LettermintWebhookTrait;
use Drupal\Tests\youvo\Traits\MailInterceptTrait;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the log of a project mail that was not delivered.
 *
 * Doesn't extend MailerExistingSiteTestBase, which removes the logbook
 * listeners.
 */
#[Group('logbook')]
class LogbookMailBounceTest extends ExistingSiteBase {

  use LettermintWebhookTrait;
  use MailInterceptTrait;

  const string RECIPIENT = 'Bounce.Test+X@Example.org';
  const string BOUNCE_REASON = 'Mailbox Quota Exceeded For Secret Reason';

  /**
   * Whether the log pattern was enabled before the test.
   */
  protected ?bool $patternWasEnabled = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->interceptMails();
  }

  /**
   * Restores the log pattern.
   */
  protected function tearDown(): void {
    if ($this->patternWasEnabled !== NULL) {
      $this->setPatternStatus($this->patternWasEnabled);
    }
    parent::tearDown();
  }

  /**
   * A hard bounce of a project mail writes one log without personal data.
   */
  public function testHardBounceLogs(): void {

    $project = $this->createProject(ProjectState::Draft);
    $entry = $this->createMailEntry($project);
    $this->createMessage($entry);

    $this->bounce('message.hard_bounced', $entry->uuid());

    $logs = $this->logs($project);
    $this->assertCount(1, $logs);
    $organization = $project->getOwner();
    $this->assertSame((int) $organization->id(), (int) $logs[0]->getOrganization()?->id());
    $this->assertSame((int) $organization->getManager()->id(), (int) $logs[0]->getManager()?->id());
    $this->assertSame([
      'correspondence' => $entry->uuid(),
      'subtype' => 'mailer.test.bounce',
      'delivery_status' => 'hard_bounced',
    ], $logs[0]->getMisc());
    $this->assertStringContainsString('„Betreff Bounce“', (string) $logs[0]->get('markup')->value);

    $dump = mb_strtolower(Json::encode($logs[0]->toArray()));
    $this->assertStringNotContainsString(mb_strtolower(static::RECIPIENT), $dump);
    $this->assertStringNotContainsString('bounce.test', $dump);
    $this->assertStringNotContainsString(mb_strtolower(static::BOUNCE_REASON), $dump);
  }

  /**
   * The status in the log follows the event type.
   */
  public function testStatusFollowsEventType(): void {

    $project = $this->createProject(ProjectState::Draft);
    $entry = $this->createMailEntry($project);
    $this->createMessage($entry);

    $this->bounce('message.policy_rejected', $entry->uuid());

    $logs = $this->logs($project);
    $this->assertCount(1, $logs);
    $this->assertSame('policy_rejected', $logs[0]->getMisc()['delivery_status']);
  }

  /**
   * A bounce without a correspondence entry or a message writes no log.
   */
  public function testMailWithoutCorrespondence(): void {

    $project = $this->createProject(ProjectState::Draft);
    $entry = $this->createMailEntry($project);
    $count_before = $this->countLogs();

    // No message at all.
    $this->bounce('message.hard_bounced', $entry->uuid());
    // A message whose UUID matches no entry.
    $message = LettermintMessage::create(['delivery_status' => 'hard_bounced']);
    $message->save();
    $this->markEntityForCleanup($message);
    $this->bounce('message.hard_bounced', $message->uuid());

    $this->assertSame([], $this->logs($project));
    $this->assertSame($count_before, $this->countLogs());
  }

  /**
   * A disabled pattern writes no log.
   */
  public function testDisabledPattern(): void {

    $project = $this->createProject(ProjectState::Draft);
    $entry = $this->createMailEntry($project);
    $this->createMessage($entry);

    $this->patternWasEnabled = $this->setPatternStatus(FALSE);
    $this->bounce('message.hard_bounced', $entry->uuid());

    $this->assertSame([], $this->logs($project));
  }

  /**
   * Sets the status of the log pattern.
   *
   * @return bool
   *   The status before.
   */
  protected function setPatternStatus(bool $status): bool {
    /** @var \Drupal\logbook\LogPatternInterface $pattern */
    $pattern = $this->container
      ->get('entity_type.manager')
      ->getStorage('log_pattern')
      ->load('mail_bounce');
    $before = $pattern->status();
    $pattern->setStatus($status)->save();
    return $before;
  }

  /**
   * Creates a project of an organization with a manager.
   */
  protected function createProject(ProjectState $state): ProjectInterface {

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
      'mail' => $this->randomMachineName() . '@example.org',
      'field_manager' => $manager,
      'status' => 1,
    ]);
    $organization->addRole('organization');
    $organization->save();
    $this->markEntityForCleanup($organization);

    $project = Project::create([
      'uid' => $organization->id(),
      'title' => $this->randomMachineName(),
      'field_lifecycle' => $state->value,
    ]);
    $project->save();
    // The project goes first: its correspondence is deleted with it.
    $this->markEntityForCleanup($project);
    $this->markEntityForCleanup($project->getResult());

    return $project;
  }

  /**
   * Creates a mail entry of a project.
   */
  protected function createMailEntry(ProjectInterface $project): CorrespondenceInterface {
    $entry = Correspondence::create([
      'type' => 'mail',
      'project' => $project->id(),
      'subject' => 'Betreff Bounce',
      'body' => ['value' => '<p>Hi</p>', 'format' => 'email_html'],
      'subtype' => 'mailer.test.bounce',
      'origin' => 'automatic',
      'result' => 'sent',
    ]);
    $entry->save();
    $this->markEntityForCleanup($entry);
    return $entry;
  }

  /**
   * Creates the Lettermint message of an entry, with the entry's UUID.
   */
  protected function createMessage(CorrespondenceInterface $entry): void {
    $message = LettermintMessage::create([
      'uuid' => $entry->uuid(),
      'email' => static::RECIPIENT,
      'message_type' => 'transactional',
    ]);
    $message->save();
    $this->markEntityForCleanup($message);
  }

  /**
   * Stores a bounce webhook of a message and processes it.
   */
  protected function bounce(string $type, string $uuid): void {
    $envelope = $this->envelope($type, [
      'recipient' => static::RECIPIENT,
      'metadata' => ['message' => $uuid],
      'response' => ['content' => static::BOUNCE_REASON],
    ]);
    $stored_event = $this->container
      ->get('lettermint.event_store')
      ->storeOnce($envelope);
    $this->markEntityForCleanup($stored_event);
    $this->container->get('lettermint.event_processor')->process($stored_event);
  }

  /**
   * Counts all mail bounce logs of the site.
   */
  protected function countLogs(): int {
    return (int) $this->container
      ->get('entity_type.manager')
      ->getStorage('log')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'mail_bounce')
      ->count()
      ->execute();
  }

  /**
   * Gets the mail bounce logs of a project.
   *
   * @return \Drupal\logbook\LogInterface[]
   *   The logs.
   */
  protected function logs(ProjectInterface $project): array {
    $ids = $this->container
      ->get('entity_type.manager')
      ->getStorage('log')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'mail_bounce')
      ->condition('project', $project->id())
      ->execute();
    $logs = Log::loadMultiple($ids);
    array_walk($logs, fn (LogInterface $log) => $this->markEntityForCleanup($log));
    return array_values($logs);
  }

}
