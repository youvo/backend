<?php

namespace Drupal\lettermint_campaign\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Site\Settings;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;

/**
 * Signs and verifies the tokens of the preference and confirm links.
 *
 * A token is "{id}.{expires}.{hmac}". The HMAC covers the purpose, the ID and
 * the expiry, so a token can't be changed or used for the other purpose. A
 * token carries an ID, never an address.
 */
class ConsentTokens {

  /**
   * The purpose of a preference link, which names a user.
   */
  const string PURPOSE_PREFERENCES = 'preferences';

  /**
   * The purpose of a confirm link, which names a subscription.
   */
  const string PURPOSE_CONFIRMATION = 'confirmation';

  /**
   * The seconds a preference link is valid: a year, for old newsletters.
   */
  const int PREFERENCES_LIFETIME = 31536000;

  /**
   * The seconds a confirm link is valid: seven days.
   */
  const int CONFIRMATION_LIFETIME = 604800;

  public function __construct(
    protected string $salt,
    protected TimeInterface $time,
  ) {}

  /**
   * Creates the service with the site's hash salt.
   */
  public static function fromSettings(TimeInterface $time): static {
    return new static(Settings::getHashSalt(), $time);
  }

  /**
   * Signs the preference token of a user.
   */
  public function preferences(AccountInterface $account): string {
    $id = (int) $account->id();
    return $this->sign(static::PURPOSE_PREFERENCES, $id, static::PREFERENCES_LIFETIME);
  }

  /**
   * Signs the confirmation token of a subscription.
   */
  public function confirmation(SubscriptionInterface $subscription): string {
    $id = (int) $subscription->id();
    return $this->sign(static::PURPOSE_CONFIRMATION, $id, static::CONFIRMATION_LIFETIME);
  }

  /**
   * Gets the user ID of a valid preference token.
   *
   * @return int|null
   *   The user ID, or NULL for a malformed, changed or expired token.
   */
  public function verifyPreferences(string $token): ?int {
    return $this->verify(static::PURPOSE_PREFERENCES, $token)['id'] ?? NULL;
  }

  /**
   * Gets the subscription ID of a valid confirmation token.
   *
   * @return int|null
   *   The subscription ID, or NULL for a malformed, changed or expired token.
   */
  public function verifyConfirmation(string $token): ?int {
    return $this->verify(static::PURPOSE_CONFIRMATION, $token)['id'] ?? NULL;
  }

  /**
   * Gets the time a valid confirmation token was signed.
   *
   * A token signed before the subscription's current subscribe time belongs
   * to an earlier pending round and is refused by the confirm page.
   *
   * @return int|null
   *   The time, or NULL for a malformed, changed or expired token.
   */
  public function confirmationIssuedAt(string $token): ?int {
    $verified = $this->verify(static::PURPOSE_CONFIRMATION, $token);
    if ($verified === NULL) {
      return NULL;
    }
    return $verified['expires'] - static::CONFIRMATION_LIFETIME;
  }

  /**
   * Signs a token for an ID and purpose.
   */
  protected function sign(string $purpose, int $id, int $lifetime): string {
    $expires = (string) ($this->time->getCurrentTime() + $lifetime);
    return $id . '.' . $expires . '.' . $this->hmac($purpose, (string) $id, $expires);
  }

  /**
   * Gets the ID and the expiry of a valid token for a purpose.
   *
   * The HMAC is computed over the parts as given, so only the canonical form
   * of an ID verifies: "07" is not "7".
   *
   * @return array{id: int, expires: int}|null
   *   The ID and the expiry, or NULL for an invalid token.
   */
  protected function verify(string $purpose, string $token): ?array {

    $parts = explode('.', $token);
    if (count($parts) !== 3) {
      return NULL;
    }
    [$id, $expires, $hmac] = $parts;
    if (!ctype_digit($id) || !ctype_digit($expires) || (int) $id === 0) {
      return NULL;
    }

    if (!hash_equals($this->hmac($purpose, $id, $expires), $hmac)) {
      return NULL;
    }
    if ((int) $expires < $this->time->getCurrentTime()) {
      return NULL;
    }
    return ['id' => (int) $id, 'expires' => (int) $expires];
  }

  /**
   * Computes the HMAC of a purpose, an ID and an expiry.
   */
  protected function hmac(string $purpose, string $id, string $expires): string {
    return hash_hmac('sha256', "$purpose:$id:$expires", $this->salt);
  }

}
