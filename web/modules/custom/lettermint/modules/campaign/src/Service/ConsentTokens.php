<?php

namespace Drupal\lettermint_campaign\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\PrivateKey;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\Url;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;

/**
 * Signs and verifies the tokens of the links in consent and campaign mails.
 *
 * A token is "{id}.{expires}.{hmac}". The HMAC covers the purpose, the ID and
 * the expiry, so a token can't be changed or used for another purpose. It is
 * keyed like core's CSRF tokens, with the site's private key and hash salt.
 *
 * A preference or confirmation token's HMAC also covers the lowercased
 * address of the user when it was signed, so it is valid only while the user
 * still has that address: a forwarded mail stops opening the preferences once
 * the address changes. An unsubscribe token's HMAC covers the topic ID, which
 * its URL carries next to the token, and no address: a one-click unsubscribe
 * must keep working after an address change and can only end one
 * subscription. A token carries an ID, never an address.
 */
class ConsentTokens {

  /**
   * The purpose of a preference link, which names a user.
   */
  const string PURPOSE_PREFERENCES = 'preferences';

  /**
   * The purpose of a confirmation link, which names a subscription.
   */
  const string PURPOSE_CONFIRMATION = 'confirmation';

  /**
   * The purpose of a one-click unsubscribe link, which names a user.
   */
  const string PURPOSE_UNSUBSCRIBE = 'unsubscribe';

  /**
   * The seconds a preference link is valid: a year, for old newsletters.
   */
  const int PREFERENCES_LIFETIME = 365 * 86400;

  /**
   * The seconds a confirmation link is valid: seven days.
   */
  const int CONFIRMATION_LIFETIME = 7 * 86400;

  /**
   * The seconds an unsubscribe link is valid: ten years.
   *
   * An unsubscribe link must keep working for as long as people keep the
   * mail, and it can only end one subscription of the user it names. So in
   * practice it doesn't expire; the long expiry keeps the token format.
   */
  const int UNSUBSCRIBE_LIFETIME = 3650 * 86400;

  public function __construct(
    protected LanguageManagerInterface $languageManager,
    protected PrivateKey $privateKey,
    protected TimeInterface $time,
  ) {}

  /**
   * Signs the preference token of a user for the user's current address.
   */
  public function preferencesToken(AccountInterface $account): string {
    $id = (int) $account->id();
    $email = (string) $account->getEmail();
    return $this->sign(static::PURPOSE_PREFERENCES, $id, static::PREFERENCES_LIFETIME, $email);
  }

  /**
   * Gets the absolute URL of a user's preference page, for mail footers.
   *
   * The URL is in the language of the mail, not of the process that renders
   * it, such as cron.
   */
  public function preferencesUrl(AccountInterface $account, string $langcode): string {
    $parameters = ['token' => $this->preferencesToken($account)];
    return $this->absoluteUrl('lettermint_campaign.preferences', $parameters, $langcode);
  }

  /**
   * Signs the unsubscribe token of a user for a topic.
   */
  public function unsubscribeToken(AccountInterface $account, TopicInterface $topic): string {
    $id = (int) $account->id();
    $topic_id = (string) $topic->id();
    return $this->sign(static::PURPOSE_UNSUBSCRIBE, $id, static::UNSUBSCRIBE_LIFETIME, $topic_id);
  }

  /**
   * Gets the absolute URL of a user's one-click unsubscribe from a topic.
   *
   * For the List-Unsubscribe header of campaign mails, in the language of the
   * mail.
   */
  public function unsubscribeUrl(AccountInterface $account, TopicInterface $topic, string $langcode): string {
    $parameters = [
      'topic_id' => $topic->id(),
      'token' => $this->unsubscribeToken($account, $topic),
    ];
    return $this->absoluteUrl('lettermint_campaign.unsubscribe', $parameters, $langcode);
  }

  /**
   * Signs the confirmation token of a subscription for an address.
   *
   * @param \Drupal\lettermint_campaign\Entity\SubscriptionInterface $subscription
   *   The pending subscription.
   * @param string $email
   *   The address the confirmation mail goes to.
   */
  public function confirmationToken(SubscriptionInterface $subscription, string $email): string {
    $id = (int) $subscription->id();
    return $this->sign(static::PURPOSE_CONFIRMATION, $id, static::CONFIRMATION_LIFETIME, $email);
  }

  /**
   * Gets the absolute URL of a confirm page, for the confirmation mail.
   *
   * @param \Drupal\lettermint_campaign\Entity\SubscriptionInterface $subscription
   *   The pending subscription.
   * @param string $email
   *   The address the confirmation mail goes to.
   * @param string $langcode
   *   The language of the mail.
   */
  public function confirmationUrl(SubscriptionInterface $subscription, string $email, string $langcode): string {
    $parameters = ['token' => $this->confirmationToken($subscription, $email)];
    return $this->absoluteUrl('lettermint_campaign.confirm', $parameters, $langcode);
  }

  /**
   * Gets the ID a token names, before it is verified.
   *
   * The preference and confirm pages need it to load the user or the
   * subscription, whose user's address the token is then verified against.
   *
   * @return int|null
   *   The ID, or NULL for a malformed token.
   */
  public function unverifiedId(string $token): ?int {
    $parts = $this->parse($token);
    return $parts === NULL ? NULL : (int) $parts[0];
  }

  /**
   * Gets the user ID of a valid preference token.
   *
   * @param string $token
   *   The token.
   * @param string $email
   *   The current address of the token's user; case doesn't matter.
   *
   * @return int|null
   *   The user ID, or NULL for a malformed, changed or expired token, or one
   *   signed for another address.
   */
  public function verifyPreferences(string $token, string $email): ?int {
    return $this->verify(static::PURPOSE_PREFERENCES, $token, $email)['id'] ?? NULL;
  }

  /**
   * Gets the subscription ID of a valid confirmation token.
   *
   * @param string $token
   *   The token.
   * @param string $email
   *   The current address of the subscription's user; case doesn't matter.
   *
   * @return int|null
   *   The subscription ID, or NULL for a malformed, changed or expired token,
   *   or one signed for another address.
   */
  public function verifyConfirmation(string $token, string $email): ?int {
    return $this->verify(static::PURPOSE_CONFIRMATION, $token, $email)['id'] ?? NULL;
  }

  /**
   * Gets the user ID of a valid unsubscribe token for a topic.
   *
   * @return int|null
   *   The user ID, or NULL for a malformed, changed or expired token, or one
   *   signed for another topic.
   */
  public function verifyUnsubscribe(string $token, string $topic_id): ?int {
    return $this->verify(static::PURPOSE_UNSUBSCRIBE, $token, $topic_id)['id'] ?? NULL;
  }

  /**
   * Gets the time a valid confirmation token was signed.
   *
   * A token signed before the subscription's current subscribe time belongs
   * to an earlier pending round and is refused by the confirm page.
   *
   * @param string $token
   *   The token.
   * @param string $email
   *   The current address of the subscription's user; case doesn't matter.
   *
   * @return int|null
   *   The time, or NULL for a malformed, changed or expired token, or one
   *   signed for another address.
   */
  public function confirmationIssuedAt(string $token, string $email): ?int {
    $verified = $this->verify(static::PURPOSE_CONFIRMATION, $token, $email);
    if ($verified === NULL) {
      return NULL;
    }
    return $verified['expires'] - static::CONFIRMATION_LIFETIME;
  }

  /* Tokens. */

  /**
   * Signs a token for an ID and purpose, and for an address or topic if given.
   */
  protected function sign(string $purpose, int $id, int $lifetime, ?string $bound = NULL): string {
    $expires = (string) ($this->time->getCurrentTime() + $lifetime);
    return $id . '.' . $expires . '.' . $this->hmac($purpose, (string) $id, $expires, $bound);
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
  protected function verify(string $purpose, string $token, ?string $bound = NULL): ?array {

    $parts = $this->parse($token);
    if ($parts === NULL) {
      return NULL;
    }
    [$id, $expires, $hmac] = $parts;

    if (!hash_equals($this->hmac($purpose, $id, $expires, $bound), $hmac)) {
      return NULL;
    }
    if ((int) $expires < $this->time->getCurrentTime()) {
      return NULL;
    }
    return ['id' => (int) $id, 'expires' => (int) $expires];
  }

  /**
   * Splits a well-formed token into its ID, expiry and HMAC.
   *
   * @return array{0: string, 1: string, 2: string}|null
   *   The parts as given, or NULL for a malformed token.
   */
  protected function parse(string $token): ?array {
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
      return NULL;
    }
    [$id, $expires, $hmac] = $parts;
    if (!ctype_digit($id) || !ctype_digit($expires) || (int) $id === 0) {
      return NULL;
    }
    return [$id, $expires, $hmac];
  }

  /**
   * Computes the HMAC of a purpose, an ID, an expiry and maybe a bound value.
   *
   * The bound value is an address or a topic ID. It is lowercased, so the
   * case of an address doesn't matter; topic IDs are lowercase anyway.
   */
  protected function hmac(string $purpose, string $id, string $expires, ?string $bound = NULL): string {
    $data = "$purpose:$id:$expires";
    if ($bound !== NULL) {
      $data .= ':' . mb_strtolower($bound);
    }
    $key = $this->privateKey->get() . Settings::getHashSalt();
    return Crypt::hmacBase64($data, $key);
  }

  /* URLs. */

  /**
   * Builds the absolute URL of a token route in a language.
   *
   * Without the language option the URL would get the negotiated language of
   * the process.
   *
   * @param string $route_name
   *   The route.
   * @param array<string, string> $parameters
   *   The route parameters, the token included.
   * @param string $langcode
   *   The language of the URL.
   */
  protected function absoluteUrl(string $route_name, array $parameters, string $langcode): string {
    $options = [
      'absolute' => TRUE,
      'language' => $this->languageManager->getLanguage($langcode),
    ];
    $url = Url::fromRoute($route_name, $parameters, $options);
    return $url->toString();
  }

}
