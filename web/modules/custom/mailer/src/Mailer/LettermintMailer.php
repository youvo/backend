<?php

namespace Drupal\mailer\Mailer;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\symfony_mailer\Attribute\MailerInfo;

/**
 * Mails about the Lettermint integration.
 */
#[MailerInfo(
  base_tag: "mailer.lettermint",
  label: new TranslatableMarkup("Lettermint"),
  sub_defs: [
    "webhook_health" => new TranslatableMarkup("Webhook health"),
  ],
  required_config: ["email_subject", "email_body"],
  variables: [
    'problems' => new TranslatableMarkup("Problems"),
    'resolved' => new TranslatableMarkup("Problems resolved"),
    'settings_url' => new TranslatableMarkup("Link to the settings"),
  ],
)]
class LettermintMailer extends YouvoMailerBase implements LettermintMailerInterface {

  /**
   * {@inheritdoc}
   */
  public function notifyWebhookHealth(array $problems): bool {
    $settings_url = Url::fromRoute('lettermint.settings')
      ->setAbsolute()
      ->toString();
    $email = $this->newEmail('webhook_health')
      ->setVariables([
        'problems' => ['#theme' => 'item_list', '#items' => $problems],
        'resolved' => $problems === [],
        'settings_url' => $settings_url,
      ]);
    $to = (string) $this->configFactory->get('system.site')->get('mail');
    return $this->deliver($email, NULL, 'webhook_health', $to);
  }

}
