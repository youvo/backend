<?php

namespace Drupal\Tests\youvo_lettermint\ExistingSite;

use Drupal\Component\Uuid\Uuid;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\mailer\Mailer\ProjectTransitionMailerInterface;
use Drupal\mailer\Mailer\YouvoUserMailerInterface;
use Drupal\projects\ProjectState;
use Drupal\Tests\mailer\ExistingSite\MailerExistingSiteTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that a correspondence entry and its Lettermint message share a UUID.
 */
#[Group('youvo_lettermint')]
class CorrespondenceMessageTest extends MailerExistingSiteTestBase {

  /**
   * A project mail and its correspondence entry share the message UUID.
   */
  public function testSharedUuid(): void {

    $project = $this->createMailableProject(ProjectState::Draft);
    $mailer = $this->container->get(ProjectTransitionMailerInterface::class);
    $this->assertTrue($mailer->submit($project));

    $entries = $this->loadEntriesBySubtype($project);
    $entry = $entries['mailer.project_transition.submit_organization'][0];
    $message = $this->loadMessage((string) $entry->uuid());
    $this->assertNotNull($message);
    $this->assertSame('mailer-project_transition-submit_organization', $message->getTag('mail'));
    $this->assertContains($entry->uuid(), array_column($this->interceptedMails, 'lettermint_message'));
  }

  /**
   * A mail without a project gets a message with its own UUID.
   */
  public function testMailWithoutProject(): void {

    $mailer = $this->container->get(YouvoUserMailerInterface::class);
    $creative = $this->createCreative();
    $this->assertTrue($mailer->registerCreative($creative, 'https://example.org/one-time'));
    $this->assertTrue($mailer->registerCreative($creative, 'https://example.org/one-time'));

    $uuids = array_column($this->interceptedMails, 'lettermint_message');
    $this->assertCount(2, $uuids);
    $this->assertNotSame($uuids[0], $uuids[1]);
    foreach ($uuids as $uuid) {
      $this->assertTrue(Uuid::isValid((string) $uuid));
      $this->assertNotNull($this->loadMessage((string) $uuid));
    }
    $this->assertSame(0, $this->countEntriesTo($creative->getEmail()));
  }

  /**
   * Loads a Lettermint message by its UUID.
   */
  protected function loadMessage(string $uuid): ?LettermintMessageInterface {
    /** @var \Drupal\lettermint\Entity\LettermintMessageInterface|null $message */
    $message = $this->container
      ->get('entity.repository')
      ->loadEntityByUuid('lettermint_message', $uuid);
    return $message;
  }

}
