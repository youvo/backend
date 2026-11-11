<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use Drupal\Component\Serialization\Json;
use Drupal\lettermint\Entity\LettermintSuppressionInterface;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint\Service\SuppressionMirror;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Lettermint\Exceptions\ServerException;
use Lettermint\Lettermint;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the sync of the suppression mirror with Lettermint.
 */
#[Group('lettermint')]
class SuppressionSyncTest extends ExistingSiteBase {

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
   * Tests that the sync saves the remote rows and removes the stale ones.
   */
  public function testSyncSavesAndRemoves(): void {

    $stale_id = $this->suppressionId('sup-stale-');
    $known_id = $this->suppressionId();
    $new_id = $this->suppressionId();
    $this->seed($stale_id);
    $this->seed($known_id);

    $mirror = $this->mirror([
      new Response(200, [], Json::encode([
        'data' => [
          $this->remote($known_id, 'Known@Example.org'),
          $this->remote($new_id, 'new@example.org'),
        ],
        'next_cursor' => NULL,
        'per_page' => 25,
      ])),
    ]);
    $result = $mirror->sync();

    $this->assertSame(2, $result['saved']);
    $this->assertGreaterThanOrEqual(1, $result['removed']);
    $this->assertNull($this->load($stale_id));
    $this->assertSame('known@example.org', $this->load($known_id)?->getValue());
    $new = $this->load($new_id);
    $this->assertNotNull($new);
    $this->assertSame('new@example.org', $new->getValue());
    $this->assertSame('hard_bounce', $new->getReason());
  }

  /**
   * Tests that a sync failing after the first page keeps the mirror.
   */
  public function testFailedSyncKeepsMirror(): void {

    $suppression_id = $this->suppressionId();
    $first_page_id = $this->suppressionId();
    $this->seed($suppression_id);

    $mirror = $this->mirror([
      new Response(200, [], Json::encode([
        'data' => [$this->remote($first_page_id, 'first@example.org')],
        'next_cursor' => 'c2',
        'per_page' => 1,
      ])),
      new Response(500, [], Json::encode(['message' => 'Server error'])),
    ]);
    $caught = NULL;
    try {
      $mirror->sync();
    }
    catch (ServerException $e) {
      $caught = $e;
    }

    $this->assertInstanceOf(ServerException::class, $caught);
    $this->assertNotNull($this->load($first_page_id));
    $this->assertNotNull($this->load($suppression_id));
  }

  /**
   * Tests that the sync does nothing without a client.
   */
  public function testNoClient(): void {
    $factory = $this->createMock(LettermintClientFactory::class);
    $factory->method('get')->willReturn(NULL);
    $this->assertNull($this->build($factory)->sync());
  }

  /**
   * Builds the mirror on a client that answers with the given responses.
   *
   * @param \GuzzleHttp\Psr7\Response[] $responses
   *   The responses of the Lettermint API.
   */
  protected function mirror(array $responses): SuppressionMirror {
    $client = new Lettermint(
      teamToken: 'lm_team_test',
      httpClient: new Client(['handler' => HandlerStack::create(new MockHandler($responses))]),
    );
    $factory = $this->createMock(LettermintClientFactory::class);
    $factory->method('get')->willReturn($client);
    return $this->build($factory);
  }

  /**
   * Builds the mirror with a client factory and the container services.
   */
  protected function build(LettermintClientFactory $factory): SuppressionMirror {
    return new SuppressionMirror(
      \Drupal::entityTypeManager(),
      $factory,
    );
  }

  /**
   * Builds a suppression as the Lettermint API lists it.
   *
   * @return array<string, mixed>
   *   The suppression.
   */
  protected function remote(string $suppressionId, string $email): array {
    return [
      'id' => $suppressionId,
      'type' => 'email',
      'value' => $email,
      'reason' => 'hard_bounce',
      'scope' => 'team',
      'applies_to' => 'all',
      'project_id' => NULL,
      'route_id' => NULL,
      'created_at' => '2026-11-08T10:00:00Z',
    ];
  }

  /**
   * Stores a local suppression row.
   */
  protected function seed(string $suppressionId): void {
    \Drupal::service('lettermint.suppression_mirror')->upsert([
      'id' => $suppressionId,
      'type' => 'email',
      'value' => mb_strtolower($suppressionId) . '@example.org',
      'reason' => 'manual',
    ]);
  }

  /**
   * Creates a random suppression ID and registers it for cleanup.
   */
  protected function suppressionId(string $prefix = 'sup-'): string {
    $suppression_id = $prefix . $this->randomMachineName(16);
    $this->suppressionIds[] = $suppression_id;
    return $suppression_id;
  }

  /**
   * Loads the stored suppression of a suppression ID.
   */
  protected function load(string $suppressionId): ?LettermintSuppressionInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('lettermint_suppression');
    $storage->resetCache();
    $suppressions = $storage->loadByProperties(['suppression_id' => $suppressionId]);
    $suppression = reset($suppressions);
    return $suppression instanceof LettermintSuppressionInterface ? $suppression : NULL;
  }

}
