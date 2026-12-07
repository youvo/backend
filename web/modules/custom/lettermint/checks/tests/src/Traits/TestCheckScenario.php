<?php

namespace Drupal\Tests\lettermint_checks\Traits;

use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_checks\CheckExpectation;
use Drupal\lettermint_checks\Plugin\LettermintCheckScenario\LettermintCheckScenarioBase;

/**
 * A check scenario that saves broadcast messages without sending them.
 *
 * Not a discovered plugin: tests create it with its configuration:
 * - recipients: the addresses to create messages for;
 * - route: the route of the messages;
 * - key_prefix: the prefix of the idempotency keys;
 * - expectations: the expectation per address in lower case;
 * - requirements: (optional) the missing requirements.
 */
class TestCheckScenario extends LettermintCheckScenarioBase {

  /**
   * Lists what's missing to run the scenario, as configured.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   The missing requirements.
   */
  public function requirements(): array {
    return $this->configuration['requirements'] ?? [];
  }

  /**
   * Lists the configured recipients.
   *
   * @param array<string, mixed> $options
   *   The options of the run.
   *
   * @return string[]
   *   The recipient addresses.
   */
  public function recipients(array $options): array {
    return $this->configuration['recipients'];
  }

  /**
   * Saves a test broadcast message per recipient, tagged with the run.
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
    $message_ids = [];
    foreach ($this->recipients($options) as $email) {
      $message = LettermintMessage::create([
        'message_type' => 'broadcast',
        'route' => $this->configuration['route'],
        'email' => $email,
        'idempotency_key' => $this->configuration['key_prefix'] . $email,
        'test' => TRUE,
      ]);
      $message->addTag('check', $run_id);
      $message->addTag('check_scenario', $this->getPluginId());
      $message->save();
      $message_ids[] = (int) $message->id();
    }
    return $message_ids;
  }

  /**
   * Gets the configured expectation of the message's address.
   */
  public function expectation(LettermintMessageInterface $message): CheckExpectation {
    $email = mb_strtolower((string) $message->getEmail());
    return $this->configuration['expectations'][$email];
  }

}
