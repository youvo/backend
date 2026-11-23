<?php

namespace Drupal\mailer\Mailer;

use Drupal\symfony_mailer\Component\ComponentMailerInterface;

/**
 * Mails about the Lettermint integration.
 *
 * These mails do not belong to a project and are not recorded as
 * correspondence.
 */
interface LettermintMailerInterface extends ComponentMailerInterface {

  /**
   * Notifies the site mail address that the webhook health changed.
   *
   * @param string[] $problems
   *   The problems of the latest check, empty when they were resolved.
   *
   * @return bool
   *   TRUE if the mail was sent.
   */
  public function notifyWebhookHealth(array $problems): bool;

}
