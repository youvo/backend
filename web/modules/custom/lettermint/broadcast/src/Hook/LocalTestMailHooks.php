<?php

namespace Drupal\lettermint_broadcast\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\Markup;

/**
 * Hook implementations that fill the local test mail of a broadcast.
 */
class LocalTestMailHooks {

  /**
   * Implements hook_mail().
   *
   * Sets the sender, subject and body of the mail (key "local_test") from the
   * params. The body is the plain text when the message has one, otherwise
   * the HTML as markup: core's mail plugins turn markup into plain text, and
   * its SMTP plugin only markup.
   */
  #[Hook('mail')]
  public function mail(string $key, array &$message, array $params): void {
    $message['from'] = $params['from'];
    $message['headers']['From'] = $params['from'];
    $message['subject'] = $params['subject'];
    $message['body'][] = $params['text'] ?? Markup::create($params['html']);
  }

}
