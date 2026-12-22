<?php

namespace Drupal\lettermint\Drush\Commands;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\Uuid;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint\Service\LettermintSync;
use Drupal\lettermint\Service\WebhookConfig;
use Drupal\lettermint\Service\WebhookOperations;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Drush commands of the lettermint module.
 */
class LettermintCommands extends DrushCommands {

  /**
   * The seconds of failed deliveries that --failed retries: 7 days.
   */
  const int RETRY_PERIOD = 7 * 86400;

  public function __construct(
    protected LettermintClientFactory $clientFactory,
    protected LettermintSync $lettermintSync,
    protected TimeInterface $time,
    protected WebhookConfig $webhookConfig,
    protected WebhookOperations $webhookOperations,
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
      $container->get('datetime.time'),
      $container->get('lettermint.webhook_config'),
      $container->get('lettermint.webhook_operations'),
    );
  }

  /**
   * Syncs the config routes and the webhook settings to Lettermint.
   *
   * Prints the plan and applies its route and webhook changes after
   * confirmation. Route type drift, a different default route and remote
   * routes without config are only reported.
   */
  #[CLI\Command(name: 'lettermint:sync')]
  #[CLI\Usage(name: 'drush lettermint:sync', description: 'Show the changes and apply them after confirmation.')]
  #[CLI\Usage(name: 'drush lettermint:sync -y', description: 'Apply the changes without asking.')]
  public function sync(): int {

    $this->io()->title('Lettermint sync');
    if (!$this->requireSyncToken() || !$this->requireProjectId() || !$this->requireWebhookId()) {
      return static::EXIT_FAILURE;
    }

    try {
      $changes = $this->lettermintSync->plan();
    }
    catch (\RuntimeException $e) {
      $this->io()->error($e->getMessage());
      return static::EXIT_FAILURE;
    }

    // Changes are applied; notes (drift, default route, routes without config)
    // are only reported, because sync can't change or shouldn't lose them.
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
        $drift = $drift || $change['action'] !== 'unmanaged_route';
      }
    }
    $applicable = count($change_rows);

    if ($note_rows) {
      $this->io()->section('Notes');
      $this->io()->table(['Note', 'Target', 'Details'], $note_rows);
    }

    if ($applicable === 0) {
      if ($drift) {
        $this->io()->warning('Nothing to apply, but Lettermint differs from the config in ways sync cannot change. See the notes.');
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
   * Creates the webhook that posts the events of the project to this site.
   *
   * Prints the settings and creates the webhook after confirmation. The
   * signing secret is shown only this once.
   */
  #[CLI\Command(name: 'lettermint:webhook:create')]
  #[CLI\Option(name: 'url', description: 'The URL Lettermint posts to. Defaults to the webhook URL of this site.')]
  #[CLI\Usage(name: 'drush lettermint:webhook:create --uri=https://example.org', description: 'Create the webhook for the site at this base URL.')]
  #[CLI\Usage(name: 'drush lettermint:webhook:create --url=https://example.org/lettermint/webhook', description: 'Create the webhook with another URL.')]
  public function webhookCreate(array $options = ['url' => self::REQ]): int {

    $this->io()->title('Lettermint webhook create');
    if (!$this->requireSyncToken() || !$this->requireProjectId()) {
      return static::EXIT_FAILURE;
    }

    $url = $options['url'] ?? $this->webhookConfig->getUrl();
    $this->io()->table(['Setting', 'Value'], [
      ['Endpoint URL', $url],
      ['Events', implode(', ', $this->webhookConfig->getEvents())],
      ['Delivery mode', $this->webhookConfig->getDeliveryMode()],
    ]);
    if (!$this->io()->confirm('Create this webhook at Lettermint?')) {
      $this->io()->warning('Nothing created.');
      return static::EXIT_SUCCESS;
    }

    try {
      $webhook = $this->webhookOperations->create($url);
    }
    catch (\RuntimeException $e) {
      $this->io()->error($e->getMessage());
      return static::EXIT_FAILURE;
    }

    $this->io()->section('Webhook');
    $this->io()->table(['Key', 'Value'], [
      ['ID', $webhook['id']],
      ['Secret', $webhook['secret']],
    ]);
    $this->io()->text([
      "<comment>Put the secret into \$settings['lettermint']['webhook_secret'], e.g. from the environment variable LETTERMINT_WEBHOOK_SECRET.</comment>",
      "<comment>Put the ID into \$settings['lettermint']['webhook_id'].</comment>",
    ]);
    $this->io()->success('Created the webhook. Lettermint shows the secret only this once.');
    return static::EXIT_SUCCESS;
  }

  /**
   * Retries webhook deliveries.
   */
  #[CLI\Command(name: 'lettermint:webhook:retry')]
  #[CLI\Argument(name: 'delivery_ids', description: 'The IDs of the deliveries to retry.')]
  #[CLI\Option(name: 'failed', description: 'Retry the failed deliveries of the last 7 days.')]
  #[CLI\Usage(name: 'drush lettermint:webhook:retry DELIVERY_ID', description: 'Retry one delivery.')]
  #[CLI\Usage(name: 'drush lettermint:webhook:retry --failed', description: 'Retry the failed deliveries of the last 7 days.')]
  public function webhookRetry(array $delivery_ids, array $options = ['failed' => FALSE]): int {

    $this->io()->title('Lettermint webhook retry');
    if (!$this->requireSyncToken() || !$this->requireWebhookId()) {
      return static::EXIT_FAILURE;
    }

    if (empty($delivery_ids) && !$options['failed']) {
      $this->io()->error('Give the IDs of the deliveries, or --failed.');
      return static::EXIT_FAILURE;
    }

    try {
      if ($options['failed']) {
        $since = $this->time->getRequestTime() - static::RETRY_PERIOD;
        $failed_ids = $this->webhookOperations->failedDeliveryIds($since);
        $delivery_ids = array_unique([...$delivery_ids, ...$failed_ids]);
      }
      if (empty($delivery_ids)) {
        $this->io()->success('No failed deliveries in the last 7 days.');
        return static::EXIT_SUCCESS;
      }
      $results = $this->webhookOperations->retry($delivery_ids);
    }
    catch (\RuntimeException $e) {
      $this->io()->error($e->getMessage());
      return static::EXIT_FAILURE;
    }

    $rows = [];
    $failed = 0;
    foreach ($results as $delivery_id => $result) {
      $rows[] = [$delivery_id, $result];
      if ($result !== WebhookOperations::RETRIED) {
        $failed++;
      }
    }
    $this->io()->table(['Delivery', 'Result'], $rows);

    if ($failed > 0) {
      $this->io()->error(sprintf('%d of %d retries failed.', $failed, count($results)));
      return static::EXIT_FAILURE;
    }
    $this->io()->success(sprintf('Retried %d %s.', count($results), count($results) === 1 ? 'delivery' : 'deliveries'));
    return static::EXIT_SUCCESS;
  }

  /**
   * Sends a test event to the webhook.
   */
  #[CLI\Command(name: 'lettermint:webhook:test')]
  #[CLI\Usage(name: 'drush lettermint:webhook:test', description: 'Send a test event to this site.')]
  public function webhookTest(): int {

    $this->io()->title('Lettermint webhook test');
    if (!$this->requireSyncToken() || !$this->requireWebhookId()) {
      return static::EXIT_FAILURE;
    }

    try {
      $message = $this->webhookOperations->test();
    }
    catch (\RuntimeException $e) {
      $this->io()->error($e->getMessage());
      return static::EXIT_FAILURE;
    }

    $this->io()->success([
      $message,
      'Once the test arrives, the Setup on the settings page shows "Test received …".',
    ]);
    return static::EXIT_SUCCESS;
  }

  /**
   * Pings the Lettermint API with each configured client.
   *
   * Only clients configured in the settings are pinged; nothing is asked.
   */
  #[CLI\Command(name: 'lettermint:ping')]
  #[CLI\Usage(name: 'drush lettermint:ping', description: 'Ping with the runtime and the sync client.')]
  public function ping(): int {

    $this->io()->title('Lettermint ping');
    $results = $this->webhookOperations->ping();
    if (empty($results)) {
      $this->io()->warning("No client configured. Set a token in \$settings['lettermint'].");
      return static::EXIT_SUCCESS;
    }

    $rows = [];
    $failed = 0;
    foreach ($results as $client => $ping) {
      $rows[] = [$client, $ping['result']];
      if (!$ping['ok']) {
        $failed++;
      }
    }
    $this->io()->table(['Client', 'Result'], $rows);

    if ($failed > 0) {
      $this->io()->error(sprintf('%d of %d pings failed.', $failed, count($results)));
      return static::EXIT_FAILURE;
    }
    $this->io()->success('Lettermint answered every ping.');
    return static::EXIT_SUCCESS;
  }

  /**
   * Prints the payload of a stored event as JSON, with a test recipient.
   *
   * The JSON goes to the output as it is, so it can be piped into a file.
   */
  #[CLI\Command(name: 'lettermint:export-event')]
  #[CLI\Argument(name: 'id', description: 'The ID of the stored event.')]
  #[CLI\Usage(name: 'drush lettermint:export-event 123 > event.json', description: 'Save the payload of event 123.')]
  public function exportEvent(string $id): int {

    if (!ctype_digit($id)) {
      $this->io()->error('The event ID must be a number.');
      return static::EXIT_FAILURE;
    }

    try {
      $json = $this->webhookOperations->exportEvent((int) $id);
    }
    catch (\RuntimeException $e) {
      $this->io()->error($e->getMessage());
      return static::EXIT_FAILURE;
    }

    $this->output()->writeln($json);
    return static::EXIT_SUCCESS;
  }

  /* Settings. */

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
      validate: static fn (string $value): ?string => preg_match('/\Alm_team_[0-9A-Za-z]+\z/', trim($value)) ? NULL : 'A team API token is lm_team_ followed by letters and digits.',
      hint: "Or set \$settings['lettermint']['sync_token'].",
    );

    $this->clientFactory->useSyncToken(trim($token));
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
   * Makes sure the webhook ID is available, asking for it if needed.
   *
   * @return bool
   *   Whether the webhook ID is available.
   */
  protected function requireWebhookId(): bool {

    if ($this->clientFactory->getWebhookId() !== NULL) {
      return TRUE;
    }

    if (!$this->input()->isInteractive()) {
      $this->missingSetting('Webhook ID', "\$settings['lettermint']['webhook_id']");
      return FALSE;
    }

    $this->io()->text('<comment>Enter the webhook ID, the UUID in the URL path of the webhook page.</comment>');
    $webhook_id = $this->io()->ask(
      question: 'Webhook ID',
      placeholder: '01a19d32-0000-0000-0000-000000000000',
      required: 'The webhook ID is required.',
      validate: static fn (string $value): ?string => Uuid::isValid(trim($value)) ? NULL : 'A webhook ID is a UUID.',
      hint: "Or set \$settings['lettermint']['webhook_id'].",
    );

    $this->clientFactory->useWebhookId(trim($webhook_id));
    return TRUE;
  }

  /**
   * Reports a setting that is missing in a run without prompts.
   */
  protected function missingSetting(string $label, string $setting): void {
    $this->io()->error("$label missing. It may be set in $setting, or entered when the command runs interactively.");
  }

}
