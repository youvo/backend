<?php

namespace Drupal\Tests\lettermint_campaign\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\PrivateKey;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Site\Settings;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Service\ConsentTokens;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the signed tokens of the preference, confirm and unsubscribe links.
 */
#[CoversClass(ConsentTokens::class)]
#[Group('lettermint_campaign')]
class ConsentTokensTest extends UnitTestCase {

  /**
   * The time the tokens are signed at.
   */
  const int NOW = 1800000000;

  /**
   * The address the confirmation tokens are signed for.
   */
  const string EMAIL = "O'Neil+Test@Example.com";

  /**
   * The site's hash salt in the tests.
   */
  const string HASH_SALT = 'test-salt';

  /**
   * The site's private key in the tests.
   */
  const string PRIVATE_KEY = 'test-private-key';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    new Settings(['hash_salt' => static::HASH_SALT]);
  }

  /**
   * Tests that each token verifies for its own purpose until it expires.
   */
  public function testRoundTrip(): void {

    $tokens = $this->tokens(static::NOW);
    $preferences = $tokens->preferencesToken($this->account(42));
    $confirmation = $tokens->confirmationToken($this->subscription(7), static::EMAIL);

    $this->assertSame(42, $tokens->verifyPreferences($preferences, static::EMAIL));
    $this->assertSame(7, $tokens->verifyConfirmation($confirmation, static::EMAIL));
    $this->assertSame(static::NOW, $tokens->confirmationIssuedAt($confirmation, static::EMAIL));
    $this->assertNull($tokens->confirmationIssuedAt($preferences, static::EMAIL));
    $this->assertStringStartsWith('42.' . (static::NOW + ConsentTokens::PREFERENCES_LIFETIME) . '.', $preferences);
    $this->assertStringStartsWith('7.' . (static::NOW + ConsentTokens::CONFIRMATION_LIFETIME) . '.', $confirmation);

    // Valid up to the expiry, and not a second later.
    $at_expiry = $this->tokens(static::NOW + ConsentTokens::CONFIRMATION_LIFETIME);
    $this->assertSame(7, $at_expiry->verifyConfirmation($confirmation, static::EMAIL));
    $expired = $this->tokens(static::NOW + ConsentTokens::CONFIRMATION_LIFETIME + 1);
    $this->assertNull($expired->verifyConfirmation($confirmation, static::EMAIL));
    $this->assertNull($expired->confirmationIssuedAt($confirmation, static::EMAIL));
    $this->assertSame(42, $expired->verifyPreferences($preferences, static::EMAIL));
    $expired = $this->tokens(static::NOW + ConsentTokens::PREFERENCES_LIFETIME + 1);
    $this->assertNull($expired->verifyPreferences($preferences, static::EMAIL));
  }

  /**
   * Tests that a confirmation token is valid only for its address.
   *
   * Both sides are lowercased, so the case of the address doesn't matter.
   */
  public function testConfirmationBoundToAddress(): void {

    $tokens = $this->tokens(static::NOW);
    $confirmation = $tokens->confirmationToken($this->subscription(7), static::EMAIL);

    $this->assertSame(7, $tokens->verifyConfirmation($confirmation, "o'neil+test@example.com"));
    $this->assertSame(7, $tokens->verifyConfirmation($confirmation, "O'NEIL+TEST@EXAMPLE.COM"));
    $this->assertNull($tokens->verifyConfirmation($confirmation, 'other@example.com'));
    $this->assertNull($tokens->confirmationIssuedAt($confirmation, 'other@example.com'));
    $this->assertNull($tokens->verifyConfirmation($confirmation, ''));
    $this->assertSame(7, $tokens->unverifiedId($confirmation));

    // Signing with another case gives the same token.
    $upper = $tokens->confirmationToken($this->subscription(7), mb_strtoupper(static::EMAIL));
    $this->assertSame($confirmation, $upper);
    $this->assertStringNotContainsStringIgnoringCase('example', $confirmation);
  }

  /**
   * Tests that a preference token is valid only for the user's address.
   *
   * A forwarded mail stops opening the preferences once the user changes the
   * address.
   */
  public function testPreferencesBoundToAddress(): void {

    $tokens = $this->tokens(static::NOW);
    $preferences = $tokens->preferencesToken($this->account(42));

    $this->assertSame(42, $tokens->verifyPreferences($preferences, mb_strtolower(static::EMAIL)));
    $this->assertNull($tokens->verifyPreferences($preferences, 'other@example.com'));
    $this->assertNull($tokens->verifyPreferences($preferences, ''));
    $this->assertSame(42, $tokens->unverifiedId($preferences));
    $this->assertStringNotContainsStringIgnoringCase('example', $preferences);

    // A user without an address gets a token only for no address.
    $no_address = $tokens->preferencesToken($this->account(43, NULL));
    $this->assertSame(43, $tokens->verifyPreferences($no_address, ''));
    $this->assertNull($tokens->verifyPreferences($no_address, static::EMAIL));
  }

  /**
   * Tests that an unsubscribe token is valid for its topic for ten years.
   */
  public function testUnsubscribeBoundToTopic(): void {

    $tokens = $this->tokens(static::NOW);
    $unsubscribe = $tokens->unsubscribeToken($this->account(42), $this->topic('news'));
    $expires = static::NOW + ConsentTokens::UNSUBSCRIBE_LIFETIME;
    $this->assertStringStartsWith('42.' . $expires . '.', $unsubscribe);
    $this->assertSame(42, $tokens->verifyUnsubscribe($unsubscribe, 'news'));
    $this->assertNull($tokens->verifyUnsubscribe($unsubscribe, 'news_other'));
    $this->assertNull($tokens->verifyUnsubscribe($unsubscribe, ''));

    // Valid up to the expiry, ten years on, and not a second later.
    $at_expiry = $this->tokens($expires);
    $this->assertSame(42, $at_expiry->verifyUnsubscribe($unsubscribe, 'news'));
    $expired = $this->tokens($expires + 1);
    $this->assertNull($expired->verifyUnsubscribe($unsubscribe, 'news'));

    [$id, $expires, $hmac] = explode('.', $unsubscribe);
    $tampered = [
      'id' => "43.$expires.$hmac",
      'expiry' => $id . '.' . ((int) $expires + 1) . ".$hmac",
      'signature' => "$id.$expires." . strrev($hmac),
    ];
    foreach ($tampered as $label => $token) {
      $this->assertNull($tokens->verifyUnsubscribe($token, 'news'), $label);
    }
  }

  /**
   * Tests that a token of one purpose is refused for the others.
   */
  public function testCrossPurposeRefused(): void {

    $tokens = $this->tokens(static::NOW);
    $preferences = $tokens->preferencesToken($this->account(42));
    $confirmation = $tokens->confirmationToken($this->subscription(42), static::EMAIL);
    $unsubscribe = $tokens->unsubscribeToken($this->account(42), $this->topic('news'));

    $this->assertNull($tokens->verifyConfirmation($preferences, static::EMAIL));
    $this->assertNull($tokens->verifyPreferences($confirmation, static::EMAIL));
    $this->assertNull($tokens->verifyUnsubscribe($preferences, 'news'));
    $this->assertNull($tokens->verifyUnsubscribe($confirmation, 'news'));
    $this->assertNull($tokens->verifyPreferences($unsubscribe, static::EMAIL));
    $this->assertNull($tokens->verifyConfirmation($unsubscribe, 'news'));
  }

  /**
   * Tests that a changed ID, expiry or signature is refused.
   */
  public function testTamperedRefused(): void {

    $tokens = $this->tokens(static::NOW);
    [$id, $expires, $hmac] = explode('.', $tokens->confirmationToken($this->subscription(7), static::EMAIL));

    $tampered = [
      'id' => "8.$expires.$hmac",
      'leading zero' => "07.$expires.$hmac",
      'expiry' => $id . '.' . ((int) $expires + 1) . ".$hmac",
      'signature' => "$id.$expires." . strrev($hmac),
      'short signature' => "$id.$expires." . substr($hmac, 1),
    ];
    foreach ($tampered as $label => $token) {
      $this->assertNull($tokens->verifyConfirmation($token, static::EMAIL), $label);
    }

    // Another private key or hash salt signs differently.
    $other_key = $this->tokens(static::NOW, 'other-private-key');
    $this->assertNull($other_key->verifyConfirmation("$id.$expires.$hmac", static::EMAIL));
    new Settings(['hash_salt' => 'other-salt']);
    $this->assertNull($tokens->verifyConfirmation("$id.$expires.$hmac", static::EMAIL));
    new Settings(['hash_salt' => static::HASH_SALT]);
    $this->assertSame(7, $tokens->verifyConfirmation("$id.$expires.$hmac", static::EMAIL));
  }

  /**
   * Tests that tokens signed with the bare hash salt are refused.
   *
   * Before the private key was part of the key, the HMAC was a hex SHA-256
   * keyed with the hash salt alone.
   */
  public function testOldKeyRefused(): void {

    $tokens = $this->tokens(static::NOW);
    $expires = static::NOW + ConsentTokens::PREFERENCES_LIFETIME;
    $old_hmac = hash_hmac('sha256', "preferences:42:$expires", static::HASH_SALT);
    $this->assertNull($tokens->verifyPreferences("42.$expires.$old_hmac", static::EMAIL));

    $data = "preferences:42:$expires:" . mb_strtolower(static::EMAIL);
    $old_hmac = hash_hmac('sha256', $data, static::HASH_SALT);
    $this->assertNull($tokens->verifyPreferences("42.$expires.$old_hmac", static::EMAIL));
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
      $this->assertNull($tokens->verifyConfirmation($token, static::EMAIL), $token);
      $this->assertNull($tokens->verifyPreferences($token, static::EMAIL), $token);
      $this->assertNull($tokens->verifyUnsubscribe($token, 'news'), $token);
      $this->assertNull($tokens->unverifiedId($token), $token);
    }
  }

  /**
   * Builds the tokens service at a fixed time.
   */
  protected function tokens(int $now, string $private_key = self::PRIVATE_KEY): ConsentTokens {
    $key = $this->createMock(PrivateKey::class);
    $key->method('get')->willReturn($private_key);
    return new ConsentTokens(
      $this->createMock(LanguageManagerInterface::class),
      $key,
      $this->time($now),
    );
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
   * Builds an account with an ID and an address.
   */
  protected function account(int $uid, ?string $email = self::EMAIL): AccountInterface {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn($uid);
    $account->method('getEmail')->willReturn($email);
    return $account;
  }

  /**
   * Builds a topic with an ID.
   */
  protected function topic(string $id): TopicInterface {
    $topic = $this->createMock(TopicInterface::class);
    $topic->method('id')->willReturn($id);
    return $topic;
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
