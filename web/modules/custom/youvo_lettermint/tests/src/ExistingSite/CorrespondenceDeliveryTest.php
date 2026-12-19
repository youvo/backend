<?php

namespace Drupal\Tests\youvo_lettermint\ExistingSite;

use Drupal\Core\Render\RenderContext;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\correspondence\CorrespondenceInterface;
use Drupal\correspondence\Entity\Correspondence;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\projects\ProjectState;
use Drupal\Tests\mailer\ExistingSite\MailerExistingSiteTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the delivery status of a mail in the correspondence timeline.
 */
#[Group('youvo_lettermint')]
class CorrespondenceDeliveryTest extends MailerExistingSiteTestBase {

  use StringTranslationTrait;

  /**
   * A delivered mail says so.
   */
  public function testDelivered(): void {

    $entry = $this->createMailEntry();
    $this->createMessage($entry, 'delivered');

    $html = $this->renderEntry($entry);
    $this->assertStringContainsString((string) $this->t('Delivered'), $html);
    $this->assertStringNotContainsString('logbook-timeline-failed', $html);
  }

  /**
   * A bounced mail is marked, and a local failure does not add a second badge.
   */
  public function testBounced(): void {

    $entry = $this->createMailEntry();
    $this->createMessage($entry, 'hard_bounced');

    $not_delivered = (string) $this->t('Not delivered');
    $html = $this->renderEntry($entry);
    $this->assertStringContainsString($not_delivered, $html);
    $this->assertStringContainsString('logbook-timeline-failed', $html);

    $failed_entry = $this->createMailEntry('failed');
    $this->createMessage($failed_entry, 'hard_bounced');
    $failed_html = $this->renderEntry($failed_entry);
    $this->assertSame(1, substr_count($failed_html, $not_delivered));
  }

  /**
   * A mail without a message shows no delivery status.
   */
  public function testCorrespondenceWithoutMessage(): void {
    $html = $this->renderEntry($this->createMailEntry());
    $this->assertStringNotContainsString('Delivered', $html);
    $this->assertStringNotContainsString('Not delivered', $html);
    $this->assertStringNotContainsString('Delivery delayed', $html);
  }

  /**
   * The render array carries the cache tags of the message.
   */
  public function testCacheTag(): void {

    $entry = $this->createMailEntry();
    $message = $this->createMessage($entry, 'soft_bounced');

    $build = $this->container
      ->get('entity_type.manager')
      ->getViewBuilder('correspondence')
      ->view($entry);
    $renderer = $this->container->get('renderer');
    $context = new RenderContext();
    $html = (string) $renderer->executeInRenderContext($context, static fn () => $renderer->render($build));
    $this->assertStringContainsString((string) $this->t('Delivery delayed'), $html);
    $this->assertContains($message->getCacheTags()[0], $context->pop()->getCacheTags());
  }

  /**
   * Creates a mail entry of a new project.
   */
  protected function createMailEntry(string $result = 'sent'): CorrespondenceInterface {
    $project = $this->createMailableProject(ProjectState::Draft);
    $entry = Correspondence::create([
      'type' => 'mail',
      'project' => $project->id(),
      'subject' => 'Subject',
      'body' => ['value' => '<p>Hi</p>', 'format' => 'email_html'],
      'subtype' => 'x',
      'origin' => 'automatic',
      'result' => $result,
    ]);
    $entry->save();
    $this->markEntityForCleanup($entry);
    return $entry;
  }

  /**
   * Creates a Lettermint message with the UUID of the entry.
   */
  protected function createMessage(CorrespondenceInterface $entry, string $delivery_status): LettermintMessageInterface {
    $message = LettermintMessage::create([
      'uuid' => $entry->uuid(),
      'delivery_status' => $delivery_status,
    ]);
    $message->save();
    $this->markEntityForCleanup($message);
    return $message;
  }

  /**
   * Renders an entry.
   */
  protected function renderEntry(CorrespondenceInterface $entry): string {
    $build = $this->container
      ->get('entity_type.manager')
      ->getViewBuilder('correspondence')
      ->view($entry);
    $renderer = $this->container->get('renderer');
    return (string) $renderer->renderInIsolation($build);
  }

}
