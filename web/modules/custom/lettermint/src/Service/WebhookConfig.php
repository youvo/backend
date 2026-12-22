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
   *
   * FALSE while the webhook is switched off, and for an event type the site
   * doesn't listen to.
   */
  public function accepts(string $type): bool {
    return $this->isEnabled() && in_array($type, $this->getEvents(), TRUE);
  }

  /**
   * Checks whether the site accepts webhook requests at all.
   *
   * The switch pauses receiving, and only briefly: while it is off, the
   * endpoint answers every signed event with 503 and Lettermint retries the
   * delivery for about 14 hours. Deliveries that ran out of retries are
   * failed; they can be sent again with drush lettermint:webhook:retry
   * --failed within 7 days. After about 72 hours of failures Lettermint
   * disables the webhook, and the events of that time are lost; drush
   * lettermint:sync enables it again.
   */
  public function isEnabled(): bool {
    $config = $this->configFactory->get('lettermint.settings');
    return (bool) $config->get('webhook.enabled');
  }

  /**
   * Checks whether stored events are processed.
   *
   * Unlike isEnabled(), this pauses only the processing: received events are
   * stored and queued, and processed once the switch is back on.
   */
  public function processes(): bool {
    $config = $this->configFactory->get('lettermint.settings');
    return (bool) $config->get('webhook.processing');
  }

  /**
   * Gets the delivery mode filter of the webhook.
   *
   * @return string
   *   "live", "sandbox" or "both": the events of which messages the webhook
   *   sends, as Lettermint names its delivery_mode_filter.
   */
  public function getDeliveryMode(): string {
    $config = $this->configFactory->get('lettermint.settings');
    return (string) $config->get('webhook.delivery_mode');
  }

  /**
   * Gets the event types the webhook should send.
   *
   * The events the modules require are always included, also when the config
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

    $events = array_unique([...array_keys($this->requiredEvents()), ...$configured]);
    sort($events);
    return $events;
  }

  /**
   * Gets the required event types, with the modules that require them.
   *
   * @return array<string, string[]>
   *   The module names, keyed by event type.
   */
  public function requiredEvents(): array {
    $required = [];
    $this->moduleHandler->invokeAllWith(
      'lettermint_required_webhook_events',
      static function (callable $hook, string $module) use (&$required): void {
        foreach ($hook() as $type) {
          $required[$type][] = $module;
        }
      },
    );
    return $required;
  }

}
