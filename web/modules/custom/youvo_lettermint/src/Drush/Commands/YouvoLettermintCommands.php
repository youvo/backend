<?php

namespace Drupal\youvo_lettermint\Drush\Commands;

use Drupal\youvo_lettermint\Service\NewsletterMigration;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Drush commands of the youvo Lettermint module.
 */
class YouvoLettermintCommands extends DrushCommands {

  public function __construct(
    protected NewsletterMigration $newsletterMigration,
  ) {
    parent::__construct();
  }

  /**
   * Creates the commands with their services.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('youvo_lettermint.newsletter_migration'),
    );
  }

  /**
   * Imports the stored newsletter choice as subscriptions to the newsletter.
   *
   * Runs once after the config import that moved the newsletter choice to
   * the subscriptions. Users who already have a subscription are skipped, so
   * it can run again.
   */
  #[CLI\Command(name: 'youvo-lettermint:migrate-newsletter')]
  #[CLI\Option(name: 'uids', description: 'Only these user IDs, comma-separated.')]
  #[CLI\Usage(name: 'drush youvo-lettermint:migrate-newsletter', description: 'Import all users with the newsletter checked.')]
  public function migrateNewsletter(array $options = ['uids' => NULL]): void {

    $uids = NULL;
    if ($options['uids'] !== NULL) {
      $uids = array_map('intval', explode(',', (string) $options['uids']));
    }

    $counts = $this->newsletterMigration->migrate($uids);
    $message = dt('Imported @imported, skipped @skipped with a subscription.', [
      '@imported' => $counts['imported'],
      '@skipped' => $counts['skipped'],
    ]);
    $this->logger()->success($message);
  }

}
