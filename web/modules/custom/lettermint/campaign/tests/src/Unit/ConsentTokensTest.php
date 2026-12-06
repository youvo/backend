<?php

namespace Drupal\Tests\lettermint_campaign\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Service\ConsentTokens;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the signed tokens of the preference and confirm links.
 */
#[CoversClass(ConsentTokens::class)]
#[Group('lettermint_campaign')]
class ConsentTokensTest extends UnitTestCase {

  /**
   * The time the tokens are signed at.
   */
  const int NOW = 1800000000;

  /**
   * Tests that each token verifies for its own purpose until it expires.
   */
  public function testRoundTrip(): void {

    $tokens = $this->tokens(static::NOW);
    $preferences = $tokens->preferences($this->account(42));
    $confirmation = $tokens->confirmation($this->subscription(7));

    $this->assertSame(42, $tokens->verifyPreferences($preferences));
    $this->assertSame(7, $tokens->verifyConfirmation($confirmation));
    $this->assertSame(static::NOW, $tokens->confirmationIssuedAt($confirmation));
    $this->assertNull($tokens->confirmationIssuedAt($preferences));
    $this->assertStringStartsWith('42.' . (static::NOW + ConsentTokens::PREFERENCES_LIFETIME) . '.', $preferences);
    $this->assertStringStartsWith('7.' . (static::NOW + ConsentTokens::CONFIRMATION_LIFETIME) . '.', $confirmation);

    // Valid up to the expiry, and not a second later.
    $at_expiry = $this->tokens(static::NOW + ConsentTokens::CONFIRMATION_LIFETIME);
    $this->assertSame(7, $at_expiry->verifyConfirmation($confirmation));
    $expired = $this->tokens(static::NOW + ConsentTokens::CONFIRMATION_LIFETIME + 1);
    $this->assertNull($expired->verifyConfirmation($confirmation));
    $this->assertNull($expired->confirmationIssuedAt($confirmation));
    $this->assertSame(42, $expired->verifyPreferences($preferences));
    $expired = $this->tokens(static::NOW + ConsentTokens::PREFERENCES_LIFETIME + 1);
    $this->assertNull($expired->verifyPreferences($preferences));
  }

  /**
   * Tests that a token of one purpose is refused for the other.
   */
  public function testCrossPurposeRefused(): void {
    $tokens = $this->tokens(static::NOW);
    $preferences = $tokens->preferences($this->account(42));
    $confirmation = $tokens->confirmation($this->subscription(42));
    $this->assertNull($tokens->verifyConfirmation($preferences));
    $this->assertNull($tokens->verifyPreferences($confirmation));
  }

  /**
   * Tests that a changed ID, expiry or signature is refused.
   */
  public function testTamperedRefused(): void {

    $tokens = $this->tokens(static::NOW);
    [$id, $expires, $hmac] = explode('.', $tokens->confirmation($this->subscription(7)));

    $tampered = [
      'id' => "8.$expires.$hmac",
      'leading zero' => "07.$expires.$hmac",
      'expiry' => $id . '.' . ((int) $expires + 1) . ".$hmac",
      'signature' => "$id.$expires." . strrev($hmac),
      'short signature' => "$id.$expires." . substr($hmac, 1),
    ];
    foreach ($tampered as $label => $token) {
      $this->assertNull($tokens->verifyConfirmation($token), $label);
    }

    // Another salt signs differently.
    $other_salt = new ConsentTokens('other-salt', $this->time(static::NOW));
    $this->assertNull($other_salt->verifyConfirmation("$id.$expires.$hmac"));
  }

  /**
   * Tests that malformed strings are refused.
   */
  public function testMalformedRefused(): void {
    $tokens = $this->tokens(static::NOW);
    $malformed = [
      '',
      'a.b',
      'a.b.c',
      '1.2',
      '1.2.3.4',
      '-1.1900000000.abc',
      '0.1900000000.abc',
      '1.1e9.abc',
      ' 1.1900000000.abc',
    ];
    foreach ($malformed as $token) {
      $this->assertNull($tokens->verifyConfirmation($token), $token);
      $this->assertNull($tokens->verifyPreferences($token), $token);
    }
  }

  /**
   * Builds the tokens service at a fixed time.
   */
  protected function tokens(int $now): ConsentTokens {
    return new ConsentTokens('test-salt', $this->time($now));
  }

  /**
   * Builds a clock that returns a fixed time.
   */
  protected function time(int $now): TimeInterface {
    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn($now);
    return $time;
  }

  /**
   * Builds an account with an ID.
   */
  protected function account(int $uid): AccountInterface {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn($uid);
    return $account;
  }

  /**
   * Builds a subscription with an ID.
   */
  protected function subscription(int $id): SubscriptionInterface {
    $subscription = $this->createMock(SubscriptionInterface::class);
    $subscription->method('id')->willReturn($id);
    return $subscription;
  }

}
