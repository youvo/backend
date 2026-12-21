<?php

namespace Drupal\Tests\lettermint_checks\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint_checks\Plugin\LettermintCheckScenario\LettermintCheckScenarioInterface;
use Drupal\lettermint_checks\Service\CheckRuns;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the addresses check runs may send to.
 */
#[CoversClass(CheckRuns::class)]
#[Group('lettermint_checks')]
class CheckRecipientsTest extends UnitTestCase {

  /**
   * Tests that the staff inboxes are lowercased, without test addresses.
   */
  public function testStaffInboxes(): void {

    $check_runs = $this->checkRuns('Staff.Member@Example.org', [
      'Check.Inbox+1@Example.org',
      'OK@lettermint.dev',
      'staff.member@example.org',
    ]);
    $inboxes = ['staff.member@example.org', 'check.inbox+1@example.org'];
    $this->assertSame($inboxes, $check_runs->staffInboxes());

    $test_addresses = LettermintCheckScenarioInterface::TEST_ADDRESSES;
    $allowed = [...$test_addresses, ...$inboxes];
    $this->assertSame($allowed, $check_runs->allowedRecipients());
  }

  /**
   * Tests that a user without an address adds no inbox.
   */
  public function testNoUserAddress(): void {
    $check_runs = $this->checkRuns(NULL, []);
    $this->assertSame([], $check_runs->staffInboxes());
  }

  /**
   * Creates the check runs for a user address and check recipients.
   *
   * @param string|null $user_email
   *   The current user's address.
   * @param string[] $check_recipients
   *   The check recipients of the settings.
   */
  protected function checkRuns(?string $user_email, array $check_recipients): CheckRuns {
    $client_factory = $this->createMock(LettermintClientFactory::class);
    $client_factory->method('getCheckRecipients')
      ->willReturn($check_recipients);
    $current_user = $this->createMock(AccountProxyInterface::class);
    $current_user->method('getEmail')->willReturn($user_email);
    return new CheckRuns(
      $client_factory,
      $current_user,
      $this->createMock(EntityTypeManagerInterface::class),
      $this->createMock(KeyValueExpirableFactoryInterface::class),
      $this->createMock(LockBackendInterface::class),
      $this->createMock(TimeInterface::class),
      $this->createMock(UuidInterface::class),
    );
  }

}
