<?php

namespace Drupal\lettermint_checks\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines the LettermintCheckScenario plugin attribute.
 *
 * A LettermintCheckScenario plugin sends test messages through the real
 * pipeline and says which webhook events and state each message should reach.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class LettermintCheckScenario extends Plugin {

  /**
   * Constructs a LettermintCheckScenario attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The human-readable name of the scenario.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $description
   *   (optional) What the scenario sends and proves.
   * @param int $weight
   *   (optional) The position on the checks page; lighter scenarios go first.
   * @param bool $manual
   *   (optional) Whether staff take steps by hand, such as opening the mail.
   *   A manual run shows what arrived and never passes or fails.
   */
  public function __construct(
    public readonly string $id,
    public readonly TranslatableMarkup $label,
    public readonly ?TranslatableMarkup $description = NULL,
    public readonly int $weight = 0,
    public readonly bool $manual = FALSE,
  ) {}

}
