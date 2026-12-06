<?php

namespace Drupal\Tests\lettermint_campaign\ExistingSite;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint_campaign\Entity\Topic;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the topic config entity.
 */
#[Group('lettermint_campaign')]
class TopicTest extends ExistingSiteBase {

  /**
   * The suffix that makes the IDs of this test unique.
   */
  protected string $suffix;

  /**
   * The broadcast route.
   */
  protected LettermintRoute $broadcastRoute;

  /**
   * The transactional route.
   */
  protected LettermintRoute $transactionalRoute;

  /**
   * The topics created by the test.
   *
   * @var \Drupal\lettermint_campaign\Entity\TopicInterface[]
   */
  protected array $topics = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->suffix = strtolower($this->randomMachineName(8));
    $this->broadcastRoute = LettermintRoute::create([
      'id' => 'test-topic-bc-' . $this->suffix,
      'label' => 'Test topic broadcast',
      'route_type' => LettermintRoute::ROUTE_TYPE_BROADCAST,
    ]);
    $this->broadcastRoute->save();
    $this->transactionalRoute = LettermintRoute::create([
      'id' => 'test-topic-tx-' . $this->suffix,
      'label' => 'Test topic transactional',
      'route_type' => LettermintRoute::ROUTE_TYPE_TRANSACTIONAL,
    ]);
    $this->transactionalRoute->save();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->topics as $topic) {
      $topic->delete();
    }
    $this->broadcastRoute->delete();
    $this->transactionalRoute->delete();
    parent::tearDown();
  }

  /**
   * Tests the consent version.
   */
  public function testConsentVersion(): void {

    $topic = $this->createTopic(['consent_text' => 'I agree.']);
    $this->assertSame(1, $topic->getConsentVersion());
    $this->assertTrue($topic->needsDoubleOptIn());

    $topic->set('label', 'Renamed')->save();
    $topic = Topic::load($topic->id());
    $this->assertSame(1, $topic->getConsentVersion());

    $topic->set('consent_text', 'I agree to more.')->save();
    $this->assertSame(2, Topic::load($topic->id())->getConsentVersion());
  }

  /**
   * Tests that a topic needs an existing broadcast route and a valid ID.
   */
  public function testInvalidTopicsThrow(): void {

    $transactional = ['route' => $this->transactionalRoute->id()];
    $missing = ['route' => 'test-topic-missing-' . $this->suffix];
    $invalid_id = ['id' => 'Not Valid-' . $this->suffix];
    foreach ([$transactional, $missing, $invalid_id] as $values) {
      try {
        $this->createTopic($values);
        $this->fail('The topic was saved.');
      }
      catch (\InvalidArgumentException) {
        $this->addToAssertionCount(1);
      }
    }
  }

  /**
   * Tests the sender string.
   */
  public function testGetFrom(): void {

    $topic = $this->createTopic([
      'from_name' => 'O\'Neil "News"',
      'from_address' => 'news@example.org',
    ]);
    $this->assertSame('"O\'Neil \\"News\\"" <news@example.org>', $topic->getFrom());

    $topic = $this->createTopic(['from_name' => '', 'from_address' => 'news@example.org']);
    $this->assertSame('news@example.org', $topic->getFrom());
  }

  /**
   * Tests who may view, subscribe to and edit a topic.
   */
  public function testAccess(): void {

    $topic = $this->createTopic();
    $user = $this->createUser();
    $admin = $this->createUser(['administer lettermint topics']);
    $anonymous = new AnonymousUserSession();

    foreach (['view', 'subscribe'] as $operation) {
      $this->assertTrue($topic->access($operation, $user), $operation);
      $this->assertFalse($topic->access($operation, $anonymous), $operation);
    }
    $this->assertFalse($topic->access('update', $user));
    $this->assertFalse($topic->access('delete', $user));
    $this->assertTrue($topic->access('update', $admin));
    $this->assertTrue($topic->access('delete', $admin));
  }

  /**
   * Creates and saves a topic on the broadcast route.
   *
   * @param array<string, mixed> $values
   *   Values that override the defaults.
   */
  protected function createTopic(array $values = []): TopicInterface {
    $topic = Topic::create($values + [
      'id' => 'test_topic_' . strtolower($this->randomMachineName(8)),
      'label' => 'Test topic',
      'route' => $this->broadcastRoute->id(),
      'from_name' => 'Test',
      'from_address' => 'test@example.org',
    ]);
    $topic->save();
    $this->topics[] = $topic;
    return $topic;
  }

}
