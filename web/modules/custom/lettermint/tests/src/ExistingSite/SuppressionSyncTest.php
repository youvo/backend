<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use Drupal\Component\Serialization\Json;
use Drupal\lettermint\Entity\LettermintSuppressionInterface;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint\Service\SuppressionMirror;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Lettermint\Exceptions\ServerException;
use Lettermint\Lettermint;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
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
   * The requests the mirror sent, with their responses.
   *
   * @var array<int, array{request: \Psr\Http\Message\RequestInterface}>
   */
  protected array $requests = [];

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

    // The site's own rows are listed as remote ones, so the sync keeps them.
    $site_rows = $this->siteRows();

    $stale_id = $this->suppressionId('sup-stale-');
    $known_id = $this->suppressionId();
    $new_id = $this->suppressionId();
    $this->seed($stale_id);
    $this->seed($known_id);

    $mirror = $this->mirror([
      new Response(200, [], Json::encode([
        'data' => [
          ...$site_rows,
          $this->remote($known_id, 'Known@Example.org'),
          $this->remote($new_id, 'new@example.org'),
        ],
        'next_cursor' => NULL,
        'per_page' => 25,
      ])),
    ]);
    $result = $mirror->sync();

    $this->assertSame(count($site_rows) + 2, $result['mirrored']);
    $this->assertSame(1, $result['removed']);
    $this->assertNull($this->load($stale_id));
    $this->assertSame('known@example.org', $this->load($known_id)?->getValue());
    $new = $this->load($new_id);
    $this->assertNotNull($new);
    $this->assertSame('new@example.org', $new->getValue());
    $this->assertSame('hard_bounce', $new->getReason());
  }

  /**
   * Tests that a row added by a webhook during the sync is kept.
   */
  public function testRowAddedDuringSyncIsKept(): void {

    $site_rows = $this->siteRows();
    $listed_id = $this->suppressionId();
    $added_id = $this->suppressionId();
    $body = Json::encode([
      'data' => [...$site_rows, $this->remote($listed_id, 'listed@example.org')],
      'next_cursor' => NULL,
      'per_page' => 25,
    ]);
    $mirror = $this->mirror([
      function () use ($added_id, $body): Response {
        $this->seed($added_id);
        return new Response(200, [], $body);
      },
    ]);

    $this->assertSame(0, $mirror->sync()['removed'] ?? NULL);
    $this->assertNotNull($this->load($added_id));
  }

  /**
   * Tests that the sync mirrors only the suppressions of the site's project.
   */
  public function testSyncFiltersByProject(): void {

    // The site's own rows are listed as rows of its project.
    $site_rows = $this->siteRows('project-site');

    $team_id = $this->suppressionId();
    $global_id = $this->suppressionId();
    $project_id = $this->suppressionId();
    $route_id = $this->suppressionId();
    $other_project_id = $this->suppressionId();
    $other_route_id = $this->suppressionId();
    $this->seed($other_project_id);

    $mirror = $this->mirror([
      new Response(200, [], Json::encode([
        'data' => [
          ...$site_rows,
          $this->remote($team_id, 'team@example.org'),
          ['scope' => 'global'] + $this->remote($global_id, 'global@example.org'),
          ['scope' => 'project', 'project_id' => 'project-site'] + $this->remote($project_id, 'project@example.org'),
          // A route row that names no project is kept.
          ['scope' => 'route', 'route_id' => 'route-site'] + $this->remote($route_id, 'route@example.org'),
          ['scope' => 'project', 'project_id' => 'project-other'] + $this->remote($other_project_id, 'other@example.org'),
          ['scope' => 'route', 'project_id' => 'project-other', 'route_id' => 'route-other'] + $this->remote($other_route_id, 'other-route@example.org'),
        ],
        'next_cursor' => NULL,
        'per_page' => 25,
      ])),
    ], 'project-site');
    $result = $mirror->sync();

    $this->assertSame(count($site_rows) + 4, $result['mirrored']);
    $this->assertSame(1, $result['removed']);
    $this->assertNotNull($this->load($team_id));
    $this->assertNotNull($this->load($global_id));
    $this->assertNotNull($this->load($project_id));
    $this->assertNotNull($this->load($route_id));
    $this->assertNull($this->load($other_project_id));
    $this->assertNull($this->load($other_route_id));
  }

  /**
   * Tests that an empty list keeps a filled mirror and logs a warning.
   */
  public function testEmptyListKeepsMirror(): void {

    $suppression_id = $this->suppressionId();
    $this->seed($suppression_id);

    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('warning');
    $mirror = $this->mirror([
      new Response(200, [], Json::encode([
        'data' => [],
        'next_cursor' => NULL,
        'per_page' => 25,
      ])),
    ], NULL, $logger);

    $this->assertSame(['mirrored' => 0, 'removed' => 0], $mirror->sync());
    $this->assertNotNull($this->load($suppression_id));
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

    // Every page asks for the most rows Lettermint allows.
    $this->assertCount(2, $this->requests);
    foreach ($this->requests as $transaction) {
      $query = $transaction['request']->getUri()->getQuery();
      $this->assertStringContainsString('page%5Bsize%5D=100', $query);
    }
    $second_query = $this->requests[1]['request']->getUri()->getQuery();
    $this->assertStringContainsString('page%5Bcursor%5D=c2', $second_query);
  }

  /**
   * Tests that the sync does nothing with only a sending token.
   */
  public function testNoTeamToken(): void {
    $factory = $this->createMock(LettermintClientFactory::class);
    $factory->method('get')->willReturn(new Lettermint(sendingToken: 'lm_sending_test'));
    $factory->method('hasTeamToken')->willReturn(FALSE);
    $this->assertNull($this->build($factory)->sync());
  }

  /**
   * Builds the mirror on a client that answers with the given responses.
   *
   * @param array<int, \GuzzleHttp\Psr7\Response|\Closure> $responses
   *   The responses of the Lettermint API, or closures that return one.
   * @param string|null $project_id
   *   The project ID of the site, if any.
   * @param \Psr\Log\LoggerInterface|null $logger
   *   The logger, or NULL for the site's.
   */
  protected function mirror(array $responses, ?string $project_id = NULL, ?LoggerInterface $logger = NULL): SuppressionMirror {
    $handler = HandlerStack::create(new MockHandler($responses));
    $handler->push(Middleware::history($this->requests));
    $client = new Lettermint(
      teamToken: 'lm_team_test',
      httpClient: new Client(['handler' => $handler]),
    );
    $factory = $this->createMock(LettermintClientFactory::class);
    $factory->method('get')->willReturn($client);
    $factory->method('hasTeamToken')->willReturn(TRUE);
    $factory->method('getProjectId')->willReturn($project_id);
    return $this->build($factory, $logger);
  }

  /**
   * Builds the mirror with a client factory and the container services.
   */
  protected function build(LettermintClientFactory $factory, ?LoggerInterface $logger = NULL): SuppressionMirror {
    return new SuppressionMirror(
      $factory,
      \Drupal::entityTypeManager(),
      $logger ?? \Drupal::service('logger.channel.lettermint'),
    );
  }

  /**
   * Builds a suppression as the Lettermint API lists it.
   *
   * @return array<string, mixed>
   *   The suppression.
   */
  protected function remote(string $suppression_id, string $email): array {
    return [
      'id' => $suppression_id,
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
   * Gets the stored suppressions of the site as the Lettermint API lists them.
   *
   * @param string|null $project_id
   *   The project the rows belong to.
   *
   * @return list<array<string, mixed>>
   *   The suppressions.
   */
  protected function siteRows(?string $project_id = NULL): array {

    $storage = \Drupal::entityTypeManager()->getStorage('lettermint_suppression');
    $site_rows = [];
    /** @var \Drupal\lettermint\Entity\LettermintSuppressionInterface $suppression */
    foreach ($storage->loadMultiple() as $suppression) {
      $created_at = $suppression->get('created_at')->value;
      $site_rows[] = [
        'id' => $suppression->get('suppression_id')->value,
        'type' => $suppression->get('type')->value,
        'value' => $suppression->get('value')->value,
        'reason' => $suppression->get('reason')->value,
        'scope' => $suppression->get('scope')->value,
        'applies_to' => $suppression->get('applies_to')->value,
        'project_id' => $project_id,
        'route_id' => $suppression->get('route_id')->value,
        'created_at' => $created_at === NULL ? NULL : gmdate('Y-m-d\TH:i:s\Z', (int) $created_at),
      ];
    }

    return $site_rows;
  }

  /**
   * Stores a local suppression row.
   */
  protected function seed(string $suppression_id): void {
    \Drupal::service('lettermint.suppression_mirror')->upsert([
      'id' => $suppression_id,
      'type' => 'email',
      'value' => mb_strtolower($suppression_id) . '@example.org',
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
  protected function load(string $suppression_id): ?LettermintSuppressionInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('lettermint_suppression');
    $storage->resetCache();
    $suppressions = $storage->loadByProperties(['suppression_id' => $suppression_id]);
    $suppression = reset($suppressions);
    return $suppression instanceof LettermintSuppressionInterface ? $suppression : NULL;
  }

}
