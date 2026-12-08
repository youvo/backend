<?php

namespace Drupal\lettermint_checks\Service;

/**
 * Sends the mail of a transactional check to one Lettermint test address.
 *
 * The subject and body are fixed. The mail carries the run ID and the
 * scenario's plugin ID as the params "check" and "check_scenario", for the
 * tags of its message.
 */
interface CheckMailerInterface {

  /**
   * The key of the check mail, below the module lettermint_checks.
   */
  const string KEY = 'check.delivery';

  /**
   * Sends the check mail of a run to an address.
   *
   * @param string $to
   *   The test address.
   * @param string $run_id
   *   The run ID.
   * @param string $scenario_id
   *   The plugin ID of the scenario.
   *
   * @return bool
   *   Whether the mail was sent.
   */
  public function sendCheck(string $to, string $run_id, string $scenario_id): bool;

}
