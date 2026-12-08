<?php

namespace Drupal\lettermint_checks\Service;

use Drupal\Core\Language\LanguageDefault;
use Drupal\Core\Mail\MailManagerInterface;

/**
 * Sends the check mail through Drupal's mail manager.
 *
 * CheckMailHooks::mail() words the mail, which goes out in the default
 * language of the site.
 */
class CheckMailer implements CheckMailerInterface {

  public function __construct(
    protected LanguageDefault $languageDefault,
    protected MailManagerInterface $mailManager,
  ) {}

  /**
   * Sends the check mail of a run to an address.
   */
  public function sendCheck(string $to, string $run_id, string $scenario_id): bool {
    $params = ['check' => $run_id, 'check_scenario' => $scenario_id];
    $langcode = $this->languageDefault->get()->getId();
    $result = $this->mailManager
      ->mail('lettermint_checks', static::KEY, $to, $langcode, $params);
    return (bool) $result['result'];
  }

}
