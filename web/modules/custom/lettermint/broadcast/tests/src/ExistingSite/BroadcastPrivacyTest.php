<?php

namespace Drupal\Tests\lettermint_broadcast\ExistingSite;

use Drupal\Tests\lettermint_broadcast\Traits\BroadcastTestTrait;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests that stored broadcast payloads go with their recipient's account.
 */
#[Group('lettermint_broadcast')]
class BroadcastPrivacyTest extends ExistingSiteBase {

  use BroadcastTestTrait;

  /**
   * Deletes the stored payloads of the test's messages.
   */
  protected function tearDown(): void {
    $this->deleteBroadcastPayloads();
    parent::tearDown();
  }

  /**
   * Tests that deleting a user deletes only that user's stored payloads.
   */
  public function testUserDeletionDeletesPayloads(): void {

    $deleted_email = 'Deleted.User+' . $this->randomMachineName() . '@Example.org';
    $deleted_user = $this->createUser([], NULL, FALSE, ['mail' => $deleted_email]);
    $kept_email = 'Kept.User+' . $this->randomMachineName() . '@Example.org';
    $kept_user = $this->createUser([], NULL, FALSE, ['mail' => $kept_email]);
    $deleted_message = $this->createMessage([
      'user' => $deleted_user->id(),
      'email' => $deleted_email,
    ]);
    $kept_message = $this->createMessage([
      'user' => $kept_user->id(),
      'email' => $kept_email,
    ]);
    $this->storePayload($deleted_message);
    $this->storePayload($kept_message);

    // The user is deleted here, so the cleanup must not delete it again.
    $deleted_user->delete();
    $this->cleanupEntities = array_filter($this->cleanupEntities, static fn ($entity) => $entity !== $deleted_user);

    $this->assertSame([$kept_message->uuid()], array_keys($this->storedPayloads()));
    $stored_message = $this->reloadMessage($kept_message);
    $this->assertSame($kept_email, $stored_message->getEmail());
  }

}
