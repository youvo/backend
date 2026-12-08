<?php

namespace Drupal\lettermint_transactional;

use Drupal\Core\Session\AccountInterface;

/**
 * A mail of the site, as the mailer that sends it describes it.
 *
 * Each mailer adapter builds it from its own mail, so the transactional
 * messages and their alter hook don't depend on the mailer.
 */
class TransactionalMail {

  /**
   * Constructs the mail.
   *
   * @param string $module
   *   The module that sends the mail.
   * @param string $key
   *   The key of the mail within the module; empty when it has none.
   * @param list<string> $to
   *   The To addresses.
   * @param list<string> $cc
   *   The Cc addresses.
   * @param list<string> $bcc
   *   The Bcc addresses.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   The account of the recipient, or NULL when the mail has none.
   * @param array<string, mixed> $params
   *   The params of the mail.
   * @param string $langcode
   *   The language of the mail.
   */
  public function __construct(
    public readonly string $module,
    public readonly string $key,
    public readonly array $to,
    public readonly array $cc,
    public readonly array $bcc,
    public readonly ?AccountInterface $account,
    public readonly array $params,
    public readonly string $langcode,
  ) {}

  /**
   * Gets the ID of the mail: module and key joined by a dot.
   *
   * A mail without a key has the module as its ID.
   */
  public function mailId(): string {
    return $this->key === '' ? $this->module : $this->module . '.' . $this->key;
  }

}
