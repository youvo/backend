<?php

namespace Drupal\lettermint\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Url;

/**
 * Reads which webhook events the site stores and processes.
 */
class WebhookConfig {

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected LanguageManagerInterface $languageManager,
    protected ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * Gets the absolute URL Lettermint posts the webhook events to.
   *
   * The URL never carries a language prefix, so it doesn't depend on the
   * language of the admin who copies it.
   */
  public function getUrl(): string {
    $language = $this->languageManager
      ->getLanguage(LanguageInterface::LANGCODE_NOT_APPLICABLE);
    return Url::fromRoute('lettermint.webhook', [], [
      'absolute' => TRUE,
      'language' => $language,
    ])->toString();
  }

  /**
   * Checks whether events of a type are stored.
   */
  public function accepts(string $type): bool {
    return $this->isEnabled() && in_array($type, $this->getEvents(), TRUE);
  }

  /**
   * Checks whether the site accepts webhook requests at all.
   */
  public function isEnabled(): bool {
    $config = $this->configFactory->get('lettermint.settings');
    return (bool) $config->get('webhook.enabled');
  }

  /**
   * Checks whether stored events are processed.
   */
  public function processes(): bool {
    return (bool) $this->configFactory->get('lettermint.settings')->get('webhook.processing');
  }

  /**
   * Gets the event types the webhook should send.
   *
   * The events the modules need are always included, also when the config
   * lacks them, so only optional events can be switched off.
   *
   * @return string[]
   *   The event types, sorted.
   */
  public function getEvents(): array {

    $configured = $this->configFactory
      ->get('lettermint.settings')
      ->get('webhook.events');
    $configured = is_array($configured) ? $configured : [];

    $events = array_unique([...array_keys($this->neededEvents()), ...$configured]);
    sort($events);
    return $events;
  }

  /**
   * Gets the event types the modules need, with the modules that need them.
   *
   * @return array<string, string[]>
   *   The module names, keyed by event type.
   */
  public function neededEvents(): array {
    $needed = [];
    $this->moduleHandler->invokeAllWith(
      'lettermint_needed_webhook_events',
      static function (callable $hook, string $module) use (&$needed): void {
        foreach ($hook() as $type) {
          $needed[$type][] = $module;
        }
      },
    );
    return $needed;
  }

}
