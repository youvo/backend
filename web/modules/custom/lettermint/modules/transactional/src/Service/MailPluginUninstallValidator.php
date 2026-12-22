<?php

namespace Drupal\lettermint_transactional\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Extension\ConfigImportModuleUninstallValidatorInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint_transactional\Plugin\Mail\LettermintMail;

/**
 * Refuses to uninstall the module while the site sends mail with its plugin.
 *
 * Without the module, the mail manager can't find the Lettermint mail plugin
 * and no mail of the site goes out.
 */
class MailPluginUninstallValidator implements ConfigImportModuleUninstallValidatorInterface {

  use StringTranslationTrait;

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Checks the mail interfaces the mail manager uses, overrides included.
   */
  public function validate($module): array {
    if ($module !== 'lettermint_transactional') {
      return [];
    }
    $interfaces = $this->configFactory->get('system.mail')->get('interface');
    return $this->reasons($interfaces ?? []);
  }

  /**
   * Checks the mail interfaces of the config that is about to be imported.
   *
   * An import may switch the mail interfaces away from the plugin in the same
   * step as it uninstalls the module.
   */
  public function validateConfigImport(string $module, StorageInterface $source_storage): array {
    if ($module !== 'lettermint_transactional') {
      return [];
    }
    $mail_config = $source_storage->read('system.mail');
    return $this->reasons($mail_config['interface'] ?? []);
  }

  /**
   * Builds the reason for the mail interfaces that use the plugin.
   *
   * @param array<string, string> $interfaces
   *   The mail plugin IDs, keyed by mail interface.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup[]
   *   The reason, or nothing when no interface uses the plugin.
   */
  protected function reasons(array $interfaces): array {
    $names = array_keys($interfaces, LettermintMail::PLUGIN_ID, TRUE);
    if (!$names) {
      return [];
    }
    return [
      $this->t('The Lettermint mail plugin sends the mails of %interfaces; choose another mail plugin for them in the system.mail configuration first', [
        '%interfaces' => implode(', ', $names),
      ]),
    ];
  }

}
