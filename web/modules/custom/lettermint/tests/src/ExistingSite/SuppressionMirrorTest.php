<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use Drupal\lettermint\Entity\LettermintEventInterface;
use Drupal\lettermint\Entity\LettermintSuppressionInterface;
use Drupal\Tests\lettermint\Traits\LettermintWebhookTrait;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the mirror of the Lettermint suppressions.
 */
#[Group('lettermint')]
class SuppressionMirrorTest extends ExistingSiteBase {

  use LettermintWebhookTrait;

  /**
   * The time of the suppression events.
   */
  const string TIMESTAMP = '2026-07-29T08:15:30.000000Z';

  /**
   * The suppression IDs the test used.
   *
   * @var string[]
   */
  protected array $suppressionIds = [];

  /**
   * Deletes the suppressions the test used.
   */
  protected function tearDown(): void {

    if (!empty($this->suppressionIds)) {
      $storage = \Drupal::entityTypeManager()->getStorage('lettermint_suppression');
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('suppression_id', $this->suppressionIds, 'IN')
        ->execute();
      $storage->delete($storage->loadMultiple($ids));
    }

    parent::tearDown();
  }

  /**
   * Tests that upsert() stores, updates and remove() deletes a suppression.
   */
  public function testUpsertAndRemove(): void {

    $mirror = \Drupal::service('lettermint.suppression_mirror');
    $suppression_id = $this->suppressionId();
    $data = [
      'id' => $suppression_id,
      'type' => 'email',
      'value' => 'Jane@Example.org',
      'scope' => 'team',
      'route_id' => NULL,
      'applies_to' => 'all',
      'reason' => 'hard_bounce',
      'created_at' => '2026-11-08T10:00:00Z',
    ];
    $suppression = $mirror->upsert($data);

    $stored = $this->load($suppression_id);
    $this->assertNotNull($stored);
    $this->assertSame($suppression->id(), $stored->id());
    $this->assertSame('email', $stored->getType());
    $this->assertSame('jane@example.org', $stored->getValue());
    $this->assertSame('team', $stored->getScope());
    $this->assertNull($stored->getRouteId());
    $this->assertSame('all', $stored->getAppliesTo());
    $this->assertSame('hard_bounce', $stored->getReason());
    $this->assertSame(strtotime('2026-11-08T10:00:00Z'), $stored->getCreatedAt());

    $mirror->upsert(['reason' => 'manual'] + $data);
    $this->assertSame(1, $this->countStored($suppression_id));
    $this->assertSame('manual', $this->load($suppression_id)?->getReason());

    $mirror->remove($suppression_id);
    $this->assertSame(0, $this->countStored($suppression_id));
    $mirror->remove('sup-unknown-' . $this->randomMachineName());
  }

  /**
   * Tests that forEmail() finds the address and domain suppressions.
   */
  public function testForEmail(): void {

    $mirror = \Drupal::service('lettermint.suppression_mirror');
    $domain = mb_strtolower($this->randomMachineName()) . '.example.org';
    $email = $mirror->upsert([
      'id' => $this->suppressionId(),
      'type' => 'email',
      'value' => 'jane@' . $domain,
      'scope' => 'team',
      'applies_to' => 'all',
      'reason' => 'hard_bounce',
      'created_at' => '2026-11-08T10:00:00Z',
    ]);
    $domain_row = $mirror->upsert([
      'id' => $this->suppressionId(),
      'type' => 'domain',
      'value' => $domain,
      'scope' => 'team',
      'applies_to' => 'all',
      'reason' => 'manual',
      'created_at' => '2026-11-08T10:00:00Z',
    ]);

    $found = [];
    foreach ($mirror->forEmail('JANE@' . $domain) as $suppression) {
      $found[] = $suppression->id();
    }
    sort($found);
    $expected = [$email->id(), $domain_row->id()];
    sort($expected);
    $this->assertSame($expected, $found);
    $this->assertSame([], $mirror->forEmail('other@test.dev'));
  }

  /**
   * Tests that the suppression webhooks keep the mirror up to date.
   *
   * The webhooks carry the scope and the route in the envelope context, and
   * the creation time as the envelope time.
   */
  public function testWebhookKeepsMirror(): void {

    $suppression_id = $this->suppressionId();
    $data = [
      'suppression_id' => $suppression_id,
      'type' => 'email',
      'value' => 'Webhook@Example.org',
      'reason' => 'spam_complaint',
      'applies_to' => 'broadcast',
    ];
    $processor = \Drupal::service('lettermint.event_processor');

    $added = $this->store('suppression.added', $data);
    $this->assertSame('Webhook@Example.org', $added->get('recipient')->value);
    $this->assertSame(strtotime(static::TIMESTAMP), $added->getOccurredAt());
    $processor->process($added);
    $stored = $this->load($suppression_id);
    $this->assertNotNull($stored);
    $this->assertSame('email', $stored->getType());
    $this->assertSame('webhook@example.org', $stored->getValue());
    $this->assertSame('route', $stored->getScope());
    $this->assertSame('route-test', $stored->getRouteId());
    $this->assertSame('broadcast', $stored->getAppliesTo());
    $this->assertSame('spam_complaint', $stored->getReason());
    $this->assertSame(strtotime(static::TIMESTAMP), $stored->getCreatedAt());

    $processor->process($this->store('suppression.removed', $data));
    $this->assertSame(0, $this->countStored($suppression_id));

    // A domain suppression names no recipient.
    $domain = $this->store('suppression.added', [
      'suppression_id' => $this->suppressionId(),
      'type' => 'domain',
      'value' => 'example.org',
    ] + $data);
    $this->assertNull($domain->get('recipient')->value);
  }

  /**
   * Tests the access to suppressions.
   */
  public function testAccess(): void {

    $suppression = \Drupal::service('lettermint.suppression_mirror')->upsert([
      'id' => $this->suppressionId(),
      'type' => 'email',
      'value' => 'access@example.org',
    ]);

    $viewer = $this->createUser(['view lettermint messages']);
    $this->assertTrue($suppression->access('view', $viewer));
    $this->assertFalse($suppression->access('update', $viewer));
    $this->assertFalse($suppression->access('delete', $viewer));

    $other = $this->createUser();
    $this->assertFalse($suppression->access('view', $other));
  }

  /**
   * Creates a random suppression ID and registers it for cleanup.
   */
  protected function suppressionId(): string {
    $suppression_id = 'sup-' . $this->randomMachineName(16);
    $this->suppressionIds[] = $suppression_id;
    return $suppression_id;
  }

  /**
   * Loads the stored suppression of a suppression ID.
   */
  protected function load(string $suppression_id): ?LettermintSuppressionInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('lettermint_suppression');
    $storage->resetCache();
    $suppressions = $storage->loadByProperties(['suppression_id' => $suppression_id]);
    $suppression = reset($suppressions);
    return $suppression instanceof LettermintSuppressionInterface ? $suppression : NULL;
  }

  /**
   * Counts the stored suppressions of a suppression ID.
   */
  protected function countStored(string $suppression_id): int {
    $query = \Drupal::entityTypeManager()
      ->getStorage('lettermint_suppression')
      ->getQuery();
    return (int) $query->accessCheck(FALSE)
      ->condition('suppression_id', $suppression_id)
      ->count()
      ->execute();
  }

  /**
   * Stores a route suppression event of a type and marks it for cleanup.
   *
   * @param string $type
   *   The event type.
   * @param array<string, mixed> $data
   *   The event data.
   *
   * @return \Drupal\lettermint\Entity\LettermintEventInterface
   *   The stored event.
   */
  protected function store(string $type, array $data): LettermintEventInterface {
    $envelope = [
      'timestamp' => static::TIMESTAMP,
      'context' => [
        'scope' => 'route',
        'team_id' => 'team-test',
        'project_id' => 'project-test',
        'route_id' => 'route-test',
      ],
    ] + $this->envelope($type, $data);
    $stored_event = \Drupal::service('lettermint.event_store')->storeOnce($envelope);
    $this->assertNotNull($stored_event);
    $this->markEntityForCleanup($stored_event);
    return $stored_event;
  }

}
