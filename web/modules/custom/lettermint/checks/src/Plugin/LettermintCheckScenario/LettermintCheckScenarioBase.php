<?php

namespace Drupal\lettermint_checks\Plugin\LettermintCheckScenario;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\DeliveryStatus;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Event\LettermintWebhook;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint_checks\CheckExpectation;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides the settings and shared parts of check scenarios.
 *
 * These are the webhook requirements and the expected outcome of each
 * Lettermint test address.
 */
abstract class LettermintCheckScenarioBase extends PluginBase implements LettermintCheckScenarioInterface, ContainerFactoryPluginInterface {

  /**
   * Constructs the scenario.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\lettermint\Service\LettermintClientFactory $clientFactory
   *   The client factory, for the settings.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected LettermintClientFactory $clientFactory,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * Creates the scenario.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('lettermint.client_factory'),
    );
  }

  /**
   * Gets the human-readable name of the scenario.
   */
  public function label(): string {
    return (string) $this->pluginDefinition['label'];
  }

  /**
   * Checks whether staff take steps by hand, so the run never passes or fails.
   */
  public function isManual(): bool {
    return (bool) ($this->pluginDefinition['manual'] ?? FALSE);
  }

  /**
   * Gets the expected outcome of a message to a Lettermint test address.
   *
   * An address suppressed by an earlier run gets "message.suppressed"
   * instead of its bounce or complaint. A scenario that sends to other
   * addresses overrides this.
   *
   * @throws \InvalidArgumentException
   *   When the address is not a Lettermint test address.
   */
  public function expectation(LettermintMessageInterface $message): CheckExpectation {

    $suppressed = [LettermintWebhook::MessageSuppressed];
    $hard_bounced = ['delivery_status' => DeliveryStatus::HardBounced->value];

    return match (mb_strtolower((string) $message->getEmail())) {
      static::OK => CheckExpectation::events([
        LettermintWebhook::MessageCreated,
        LettermintWebhook::MessageDelivered,
      ], [
        'delivery_status' => DeliveryStatus::Delivered->value,
        'message_id' => TRUE,
      ]),
      // The docs say test addresses don't count toward bounce rates, so a
      // hard bounce of one may create no suppression: suppression.added is
      // recorded when it comes, but not required. Verify live.
      static::HARD_BOUNCE => CheckExpectation::events([
        LettermintWebhook::MessageHardBounced,
      ], $hard_bounced)->orEvents($suppressed),
      static::SOFT_BOUNCE => CheckExpectation::events([
        LettermintWebhook::MessageSoftBounced,
      ]),
      // The docs list only message.hard_bounced for the out-of-band bounce;
      // a delivery before it is not required. Verify live.
      static::DSN => CheckExpectation::events([
        LettermintWebhook::MessageHardBounced,
      ], $hard_bounced)->orEvents($suppressed),
      static::SPAM_COMPLAINT => CheckExpectation::events([
        LettermintWebhook::MessageDelivered,
        LettermintWebhook::MessageSpamComplaint,
      ], ['spam_complaint_at' => TRUE])->orEvents($suppressed),
      default => throw new \InvalidArgumentException('The address is not a Lettermint test address.'),
    };
  }

  /**
   * Lists what's missing for Lettermint's webhooks to report back.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   The missing settings; empty when both are configured.
   */
  protected function webhookRequirements(): array {
    $missing = [];
    if (!$this->clientFactory->hasTeamToken()) {
      $missing[] = new TranslatableMarkup('No runtime team token is configured.');
    }
    if ($this->clientFactory->getWebhookId() === NULL) {
      $missing[] = new TranslatableMarkup('No webhook ID is configured.');
    }
    return $missing;
  }

}
