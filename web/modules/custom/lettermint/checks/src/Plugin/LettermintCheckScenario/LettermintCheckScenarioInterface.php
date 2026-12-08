<?php

namespace Drupal\lettermint_checks\Plugin\LettermintCheckScenario;

use Drupal\Component\Plugin\PluginInspectionInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_checks\CheckExpectation;

/**
 * Sends the test messages of a check and says what each should reach.
 *
 * The check runner calls requirements(), then checks the addresses of
 * recipients(), and only then send(). It stores the expectation of each
 * message when the run starts, so evaluating a run needs no plugin.
 */
interface LettermintCheckScenarioInterface extends PluginInspectionInterface {

  /**
   * The Lettermint test address that is delivered.
   */
  const string OK = 'ok@lettermint.dev';

  /**
   * The Lettermint test address that soft bounces.
   */
  const string SOFT_BOUNCE = 'softbounce@lettermint.dev';

  /**
   * The Lettermint test address that hard bounces.
   */
  const string HARD_BOUNCE = 'hardbounce@lettermint.dev';

  /**
   * The Lettermint test address that is delivered, then complains.
   */
  const string SPAM_COMPLAINT = 'spamcomplaint@lettermint.dev';

  /**
   * The Lettermint test address that bounces out of band.
   */
  const string DSN = 'dsn@lettermint.dev';

  /**
   * The Lettermint test addresses.
   */
  const array TEST_ADDRESSES = [
    self::OK,
    self::SOFT_BOUNCE,
    self::HARD_BOUNCE,
    self::SPAM_COMPLAINT,
    self::DSN,
  ];

  /**
   * Gets the human-readable name of the scenario.
   */
  public function label(): string;

  /**
   * Checks whether staff take steps by hand, so the run never passes or fails.
   */
  public function isManual(): bool;

  /**
   * Lists what's missing to run the scenario.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   The missing requirements; empty when the scenario can run.
   */
  public function requirements(): array;

  /**
   * Lists the addresses send() will send to.
   *
   * @param array<string, mixed> $options
   *   The options of the run, such as a route or a staff recipient.
   *
   * @return string[]
   *   The recipient addresses.
   */
  public function recipients(array $options): array;

  /**
   * Creates and sends the messages of a run.
   *
   * Sends only to the addresses of recipients(). Each message is flagged
   * test and tagged "check" with the run ID and "check_scenario" with the
   * plugin ID.
   *
   * @param string $run_id
   *   The run ID.
   * @param array<string, mixed> $options
   *   The options of the run, such as a route or a staff recipient.
   *
   * @return int[]
   *   The IDs of the created messages.
   */
  public function send(string $run_id, array $options): array;

  /**
   * Gets the expected outcome of a message the scenario sent.
   *
   * The expectation must be met for the message to pass.
   */
  public function expectation(LettermintMessageInterface $message): CheckExpectation;

}
