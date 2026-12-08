<?php

namespace Drupal\lettermint_checks\Plugin\LettermintCheckScenario;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint_checks\CheckExpectation;
use Drupal\lettermint_checks\Mailer\CheckMailer;
use Drupal\lettermint_transactional\Service\TransactionalMessages;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sends a check mail to Lettermint test addresses, like any mail of the site.
 *
 * The mail goes through the default transport and route like every mail of
 * the site; the message alter of this module flags and tags its message.
 */
abstract class TransactionalScenarioBase extends LettermintCheckScenarioBase {

  /**
   * Constructs the scenario.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\lettermint_checks\Mailer\CheckMailer $checkMailer
   *   The check mailer.
   * @param \Drupal\lettermint\Service\LettermintClientFactory $clientFactory
   *   The client factory, for the settings.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\lettermint_transactional\Service\TransactionalMessages $transactionalMessages
   *   The transactional messages, for the transport check.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected CheckMailer $checkMailer,
    LettermintClientFactory $clientFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TransactionalMessages $transactionalMessages,
  ) {
    parent::__construct(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $clientFactory,
    );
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
      $container->get('lettermint_checks.check_mailer'),
      $container->get('lettermint.client_factory'),
      $container->get('entity_type.manager'),
      $container->get('lettermint_transactional.messages'),
    );
  }

  /**
   * Lists what's missing for the webhooks and for tracking the mail.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   The missing requirements; empty when the scenario can run.
   */
  public function requirements(): array {
    $missing = $this->webhookRequirements();
    if (!$this->transactionalMessages->defaultTransportIsLettermint()) {
      $missing[] = new TranslatableMarkup('The default mail transport is not a Lettermint one.');
    }
    if (LettermintRoute::loadDefault() === NULL) {
      $missing[] = new TranslatableMarkup('No default transactional route exists.');
    }
    return $missing;
  }

  /**
   * Lists the one test address of the scenario.
   *
   * @param array<string, mixed> $options
   *   The options of the run.
   *
   * @return string[]
   *   The recipient address.
   */
  public function recipients(array $options): array {
    return [$this->recipient()];
  }

  /**
   * Sends the check mail to each recipient and finds the saved messages.
   *
   * A mail that wasn't tracked left no message, so the run fails at once.
   *
   * @param string $run_id
   *   The run ID.
   * @param array<string, mixed> $options
   *   The options of the run.
   *
   * @return int[]
   *   The IDs of the saved messages.
   */
  public function send(string $run_id, array $options): array {

    $recipients = $this->recipients($options);
    foreach ($recipients as $email) {
      $this->checkMailer->sendCheck($email, $run_id, $this->getPluginId());
    }

    $ids = $this->entityTypeManager
      ->getStorage('lettermint_message')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('tags.name', 'check')
      ->condition('tags.value', $run_id)
      ->condition('email', $recipients, 'IN')
      ->execute();
    return array_values(array_map(static fn ($id) => (int) $id, $ids));
  }

  /**
   * Gets the expected outcome of the message's test address.
   */
  public function expectation(LettermintMessageInterface $message): CheckExpectation {
    return $this->testAddressExpectation((string) $message->getEmail());
  }

  /**
   * Gets the test address the scenario sends to.
   */
  abstract protected function recipient(): string;

}
