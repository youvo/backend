<?php

namespace Drupal\lettermint_checks\Mailer;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\symfony_mailer\Attribute\MailerInfo;
use Drupal\symfony_mailer\Component\ComponentMailerBase;
use Drupal\symfony_mailer\EmailInterface;

/**
 * Sends the mail of a transactional check to one Lettermint test address.
 *
 * The subject and body are fixed, so the mail needs no mailer policy. The
 * mail carries the run ID and the scenario's plugin ID as the params
 * "check" and "check_scenario", for the tags of its message.
 */
#[MailerInfo(
  base_tag: 'lettermint_checks.check',
  label: new TranslatableMarkup('Lettermint check'),
  sub_defs: [
    'delivery' => new TranslatableMarkup('Delivery check'),
  ],
)]
class CheckMailer extends ComponentMailerBase {

  /**
   * The tag of the check mail.
   */
  const string TAG = 'lettermint_checks.check.delivery';

  /**
   * Sends the check mail of a run to an address.
   */
  public function sendCheck(string $to, string $run_id, string $scenario_id): bool {
    return $this->newEmail('delivery')
      ->setParams(['check' => $run_id, 'check_scenario' => $scenario_id])
      ->setTo($to)
      ->send();
  }

  /**
   * Sets the fixed subject and body.
   */
  public function build(EmailInterface $email): void {
    $email->setSubject('[Check] Lettermint delivery check')
      ->setBody(['#markup' => '<p>This mail checks that Lettermint delivers the mails of the site and reports back. You can ignore it.</p>']);
  }

}
