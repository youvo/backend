<?php

namespace Drupal\lettermint\Drush\Commands;

use Drupal\Component\Uuid\Uuid;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint\Service\LettermintSync;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Drush commands of the lettermint module.
 */
class LettermintCommands extends DrushCommands {

  public function __construct(
    protected LettermintClientFactory $clientFactory,
    protected LettermintSync $lettermintSync,
  ) {
    parent::__construct();
  }

  /**
   * Creates the commands with their services.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('lettermint.client_factory'),
      $container->get('lettermint.sync'),
    );
  }

  /**
   * Syncs the config routes and the webhook settings to Lettermint.
   *
   * Prints the plan and applies its route and webhook changes after
   * confirmation. Route type drift and remote routes without config are only
   * reported.
   */
  #[CLI\Command(name: 'lettermint:sync')]
  #[CLI\Usage(name: 'drush lettermint:sync', description: 'Show the changes and apply them after confirmation.')]
  #[CLI\Usage(name: 'drush lettermint:sync -y', description: 'Apply the changes without asking.')]
  public function sync(): int {

    $this->io()->title('Lettermint sync');
    if (!$this->requireSyncToken() || !$this->requireProjectId()) {
      return static::EXIT_FAILURE;
    }

    try {
      $changes = $this->lettermintSync->plan();
    }
    catch (\RuntimeException $e) {
      $this->io()->error($e->getMessage());
      return static::EXIT_FAILURE;
    }

    // Changes are applied; notes (drift, routes without config) are only
    // reported, because Lettermint can't change or shouldn't lose them.
    $change_rows = [];
    $note_rows = [];
    $drift = FALSE;
    foreach ($changes as $change) {
      $row = [$change['action'], $change['target'], $change['details']];
      if (in_array($change['action'], LettermintSync::APPLIED_ACTIONS, TRUE)) {
        $change_rows[] = $row;
      }
      else {
        $note_rows[] = $row;
        $drift = $drift || $change['action'] === 'route_drift';
      }
    }
    $applicable = count($change_rows);

    if ($note_rows) {
      $this->io()->section('Notes');
      $this->io()->table(['Note', 'Target', 'Details'], $note_rows);
    }

    if ($applicable === 0) {
      if ($drift) {
        $this->io()->warning('Nothing to apply, but route types differ. Lettermint cannot change a route type.');
        return static::EXIT_SUCCESS;
      }
      $this->io()->success('Nothing to apply. Lettermint matches the config.');
      return static::EXIT_SUCCESS;
    }

    $this->io()->section('Changes');
    $this->io()->table(['Change', 'Target', 'Details'], $change_rows);

    $question = sprintf('Apply %d %s to Lettermint?', $applicable, $applicable === 1 ? 'change' : 'changes');
    if (!$this->io()->confirm($question)) {
      $this->io()->warning('Nothing applied.');
      return static::EXIT_SUCCESS;
    }

    try {
      $this->lettermintSync->apply($changes);
    }
    catch (\RuntimeException $e) {
      $this->io()->error([
        $e->getMessage(),
        'Some changes may already be applied. Run the command again.',
      ]);
      return static::EXIT_FAILURE;
    }

    $this->io()->success(sprintf('Applied %d %s.', $applicable, $applicable === 1 ? 'change' : 'changes'));
    return static::EXIT_SUCCESS;
  }

  /**
   * Makes sure the sync token is available, asking for it if needed.
   *
   * The token is read from the settings, or typed into a hidden prompt, so it
   * never has to be stored on the server or show up in the shell history.
   *
   * @return bool
   *   Whether the sync token is available.
   */
  protected function requireSyncToken(): bool {

    if ($this->clientFactory->getSync() !== NULL) {
      return TRUE;
    }

    if (!$this->input()->isInteractive()) {
      $this->missingSetting('Sync token', "\$settings['lettermint']['sync_token']");
      return FALSE;
    }

    // The prompt cuts its hint to the width of the box, so the explanation
    // goes above it and the hint stays short.
    $this->io()->text('<comment>Enter a team API token with Routes and Webhooks: Read and Write.</comment>');
    $token = $this->io()->password(
      label: 'Sync token',
      placeholder: 'lm_team_…',
      required: 'The sync token is required.',
      validate: static fn (string $value): ?string => str_starts_with($value, 'lm_team_') ? NULL : 'A team API token starts with lm_team_.',
      hint: "Or set \$settings['lettermint']['sync_token'].",
    );

    $this->clientFactory->useSyncToken($token);
    return TRUE;
  }

  /**
   * Makes sure the project ID is available, asking for it if needed.
   *
   * @return bool
   *   Whether the project ID is available.
   */
  protected function requireProjectId(): bool {

    if ($this->clientFactory->getProjectId() !== NULL) {
      return TRUE;
    }

    if (!$this->input()->isInteractive()) {
      $this->missingSetting('Project ID', "\$settings['lettermint']['project_id']");
      return FALSE;
    }

    $this->io()->text('<comment>Enter the project ID, the UUID in the URL path of the project page.</comment>');
    $project_id = $this->io()->ask(
      question: 'Project ID',
      placeholder: '01a19d32-0000-0000-0000-000000000000',
      required: 'The project ID is required.',
      validate: static fn (string $value): ?string => Uuid::isValid(trim($value)) ? NULL : 'A project ID is a UUID.',
      hint: "Or set \$settings['lettermint']['project_id'].",
    );

    $this->clientFactory->useProjectId(trim($project_id));
    return TRUE;
  }

  /**
   * Reports a setting that is missing in a run without prompts.
   */
  protected function missingSetting(string $label, string $setting): void {
    $this->io()->error("$label missing. It may be set in $setting, or entered when the command runs interactively.");
  }

}
