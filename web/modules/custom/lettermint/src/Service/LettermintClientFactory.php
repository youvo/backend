<?php

namespace Drupal\lettermint\Service;

use Drupal\Core\Site\Settings;
use GuzzleHttp\ClientInterface;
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
   * The webhook ID given at runtime, if any.
   */
  protected ?string $webhookId = NULL;

  /**
   * The project ID given at runtime, if any.
   */
  protected ?string $projectId = NULL;

  /**
   * The HTTP client given at runtime for the SDK clients, if any.
   */
  protected ?ClientInterface $httpClient = NULL;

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
      $this->client = new Lettermint(
        sendingToken: $sending_token,
        teamToken: $team_token,
        httpClient: $this->httpClient,
      );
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
      $this->syncClient = new Lettermint(
        teamToken: $sync_token,
        httpClient: $this->httpClient,
      );
    }
    return $this->syncClient;
  }

  /**
   * Checks whether a team token is set, which the team API needs.
   *
   * The client of get() may hold only a sending token.
   */
  public function hasTeamToken(): bool {
    return $this->getSetting('team_token') !== NULL;
  }

  /**
   * Checks whether a sending token is set, which sending needs.
   */
  public function hasSendingToken(): bool {
    return $this->getSetting('sending_token') !== NULL;
  }

  /**
   * Uses a sync token given at runtime, e.g. typed into a drush prompt.
   *
   * The token then never has to be stored on the server.
   */
  public function useSyncToken(string $token): void {
    $this->syncClient = new Lettermint(
      teamToken: $token,
      httpClient: $this->httpClient,
    );
  }

  /**
   * Uses an HTTP client for every SDK client built from now on.
   *
   * A test seam: tests pass a client on a Guzzle mock handler, so that no
   * request reaches Lettermint. The cached clients are dropped.
   */
  public function useHttpClient(ClientInterface $client): void {
    $this->httpClient = $client;
    $this->client = NULL;
    $this->syncClient = NULL;
  }

  /**
   * Gets the webhook secret.
   */
  public function getWebhookSecret(): ?string {
    return $this->getSetting('webhook_secret');
  }

  /**
   * Gets the ID of the webhook that posts to this site.
   */
  public function getWebhookId(): ?string {
    return $this->webhookId ?? $this->getSetting('webhook_id');
  }

  /**
   * Uses a webhook ID given at runtime, e.g. typed into a drush prompt.
   */
  public function useWebhookId(string $webhook_id): void {
    $this->webhookId = $webhook_id;
  }

  /**
   * Gets the ID of the Lettermint project of this site.
   */
  public function getProjectId(): ?string {
    return $this->projectId ?? $this->getSetting('project_id');
  }

  /**
   * Uses a project ID given at runtime, e.g. typed into a drush prompt.
   */
  public function useProjectId(string $project_id): void {
    $this->projectId = $project_id;
  }

  /**
   * Gets the recipients that check scenarios may send to.
   *
   * @return string[]
   *   The recipient addresses.
   */
  public function getCheckRecipients(): array {
    $recipients = Settings::get('lettermint', [])['check_recipients'] ?? [];
    return is_array($recipients) ? array_values($recipients) : [];
  }

  /**
   * Gets a string setting, normalizing empty values to NULL.
   *
   * The function getenv() returns FALSE for an unset variable.
   */
  protected function getSetting(string $key): ?string {
    $value = Settings::get('lettermint', [])[$key] ?? NULL;
    return is_string($value) && $value !== '' ? $value : NULL;
  }

}
