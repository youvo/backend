<?php

namespace Drupal\lettermint_checks;

/**
 * The status of a check run.
 */
enum CheckStatus: string {

  /* All expectations are met. */
  case Passed = 'passed';

  /* The run timed out, or has no expectations. */
  case Failed = 'failed';

  /* The run waits for events. */
  case Waiting = 'waiting';

  /* The run is manual: it shows what arrived and never fails. */
  case Manual = 'manual';

}
