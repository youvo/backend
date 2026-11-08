<?php

namespace Drupal\lettermint;

use Drupal\Core\Site\Settings;
use Lettermint\Lettermint;

/**
 * Builds Lettermint SDK clients from the site settings.
 */
class LettermintClientFactory {

  /**
   * The client for sending.
   */
  protected ?Lettermint $client = NULL;

  /**
   * The client for the team API.
   */
  protected ?Lettermint $syncClient = NULL;

  /**
   * Constructs a LettermintClientFactory.
   */
  public function __construct(
    protected Settings $settings,
  ) {}

  /**
   * Gets the client built from the sending and team tokens.
   */
  public function get(): ?Lettermint {
    if (!$this->client instanceof Lettermint) {
      $sending_token = $this->getSetting('sending_token');
      $team_token = $this->getSetting('team_token');
      if ($sending_token === NULL && $team_token === NULL) {
        return NULL;
      }
      $this->client = new Lettermint(sendingToken: $sending_token, teamToken: $team_token);
    }
    return $this->client;
  }

  /**
   * Gets the client built from the sync token.
   */
  public function getSync(): ?Lettermint {
    if (!$this->syncClient instanceof Lettermint) {
      $sync_token = $this->getSetting('sync_token');
      if ($sync_token === NULL) {
        return NULL;
      }
      $this->syncClient = new Lettermint(teamToken: $sync_token);
    }
    return $this->syncClient;
  }

  /**
   * Gets the webhook secret.
   */
  public function getWebhookSecret(): ?string {
    return $this->getSetting('webhook_secret');
  }

  /**
   * Gets the recipients that are checked before sending.
   *
   * @return string[]
   *   The recipient addresses.
   */
  public function getCheckRecipients(): array {
    $recipients = $this->settings->get('lettermint', [])['check_recipients'] ?? [];
    return is_array($recipients) ? array_values($recipients) : [];
  }

  /**
   * Gets a string setting, normalizing empty values to NULL.
   *
   * The function getenv() returns FALSE for an unset variable.
   */
  protected function getSetting(string $key): ?string {
    $value = $this->settings->get('lettermint', [])[$key] ?? NULL;
    return is_string($value) && $value !== '' ? $value : NULL;
  }

}
