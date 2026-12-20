<?php

namespace Drupal\lettermint_checks\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\Controller\WebhookController;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRouteInterface;
use Drupal\lettermint_broadcast\Service\BroadcastQueue;
use Drupal\lettermint_checks\CheckExpectation;
use Drupal\lettermint_checks\CheckResult;
use Drupal\lettermint_checks\CheckStatus;
use Drupal\lettermint_checks\Exception\CheckRefusedException;
use Drupal\lettermint_checks\LettermintCheckScenarioManager;
use Drupal\lettermint_checks\Plugin\LettermintCheckScenario\LettermintCheckScenarioInterface;
use Drupal\lettermint_checks\Service\CheckRuns;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Runs check scenarios and shows the recent runs with their results.
 */
class CheckRunForm extends FormBase {

  public function __construct(
    protected CheckRuns $checkRuns,
    protected DateFormatterInterface $dateFormatter,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected QueueFactory $queueFactory,
    protected LettermintCheckScenarioManager $scenarioManager,
    protected TimeInterface $time,
  ) {}

  /**
   * Creates the form.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('lettermint_checks.check_runs'),
      $container->get('date.formatter'),
      $container->get('entity_type.manager'),
      $container->get('queue'),
      $container->get('plugin.manager.lettermint_check_scenario'),
      $container->get('datetime.time'),
    );
  }

  /**
   * Gets the form ID.
   */
  public function getFormId(): string {
    return 'lettermint_checks_run';
  }

  /**
   * Builds the form: the run options, the scenarios and the recent runs.
   *
   * The page shows runs that wait for webhooks, so it is never cached.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {

    $form['#cache']['max-age'] = 0;

    $routes = $this->entityTypeManager
      ->getStorage('lettermint_route')
      ->loadByProperties([
        'route_type' => LettermintRouteInterface::ROUTE_TYPE_BROADCAST,
      ]);
    ksort($routes);
    $route_options = array_map(static fn ($route) => $route->label(), $routes);
    // Side by side in the half columns of core's admin layout.
    $form['options'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['layout-row', 'clearfix']],
      '#attached' => ['library' => ['system/admin']],
    ];
    $half = ['class' => ['layout-column', 'layout-column--half']];
    $form['options']['route_column'] = [
      '#type' => 'container',
      '#attributes' => $half,
    ];
    $form['options']['recipient_column'] = [
      '#type' => 'container',
      '#attributes' => $half,
    ];
    $form['options']['route_column']['route'] = [
      '#type' => 'select',
      '#title' => $this->t('Broadcast route'),
      '#description' => $this->t('The route the broadcast scenarios send through.'),
      '#options' => $route_options,
      '#access' => (bool) $route_options,
    ];

    $inboxes = $this->checkRuns->staffInboxes();
    $form['options']['recipient_column']['recipient'] = [
      '#type' => 'select',
      '#title' => $this->t('Staff inbox'),
      '#description' => $this->t('The inbox the manual scenarios send to: your own address or a check recipient of the settings.'),
      '#options' => array_combine($inboxes, $inboxes),
      '#access' => (bool) $inboxes,
    ];

    $form['scenarios'] = $this->buildScenarios();
    $form['runs'] = $this->buildRuns();

    return $form;
  }

  /**
   * Starts a run of the scenario whose button was clicked.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {

    $plugin_id = $form_state->getTriggeringElement()['#scenario'];
    $scenario = $this->scenarioManager->createInstance($plugin_id);
    if (!$scenario instanceof LettermintCheckScenarioInterface) {
      return;
    }
    $options = array_filter([
      'route' => $form_state->getValue('route'),
      'recipient' => $form_state->getValue('recipient'),
    ]);
    $arguments = ['%label' => $scenario->label()];

    try {
      $this->checkRuns->start($scenario, $options);
    }
    catch (CheckRefusedException) {
      $message = $this->t('The check %label did not start: it misses requirements or would send to an address that is not allowed.', $arguments);
      $this->messenger()->addError($message);
      return;
    }
    $message = $this->t('The check %label started. Its result shows below as the webhooks arrive.', $arguments);
    $this->messenger()->addStatus($message);
  }

  /* Scenarios. */

  /**
   * Builds the table of the scenarios, each with what it misses and a button.
   *
   * Requirements that every scenario misses show once above the table, so
   * the rows only list what is special to them.
   */
  protected function buildScenarios(): array {

    $definitions = $this->scenarioManager->getDefinitions();
    uasort($definitions, static fn (array $a, array $b) => [
      $a['weight'],
      (string) $a['label'],
    ] <=> [
      $b['weight'],
      (string) $b['label'],
    ]);

    $scenarios = [];
    $requirements = [];
    foreach (array_keys($definitions) as $plugin_id) {
      $scenario = $this->scenarioManager->createInstance($plugin_id);
      if ($scenario instanceof LettermintCheckScenarioInterface) {
        $scenarios[$plugin_id] = $scenario;
        $requirements[$plugin_id] = array_map('strval', $scenario->requirements());
      }
    }
    $shared = $requirements ? array_intersect(...array_values($requirements)) : [];

    $element = [
      'shared' => [
        '#theme' => 'status_messages',
        '#message_list' => ['warning' => array_values($shared)],
        '#status_headings' => [
          'warning' => $this->t('Missing requirements'),
        ],
        '#access' => (bool) $shared,
      ],
      'table' => [
        '#type' => 'table',
        '#caption' => $this->t('Scenarios'),
        '#header' => [
          $this->t('Scenario'),
          $this->t('Run'),
        ],
        '#empty' => $this->t('No check scenarios are available.'),
      ],
    ];
    foreach ($scenarios as $plugin_id => $scenario) {
      $missing = $requirements[$plugin_id];
      $own = array_values(array_diff($missing, $shared));
      $element['table'][$plugin_id] = [
        'scenario' => [
          'label' => [
            '#markup' => '<strong>' . Html::escape($scenario->label()) . '</strong>',
          ],
          'description' => [
            '#type' => 'html_tag',
            '#tag' => 'p',
            '#value' => $definitions[$plugin_id]['description'] ?? '',
          ],
          'requirements' => [
            '#theme' => 'item_list',
            '#items' => $own,
            '#access' => (bool) $own,
          ],
        ],
        'button' => [
          '#type' => 'submit',
          '#value' => $this->t('Run'),
          '#name' => 'run_' . $plugin_id,
          '#scenario' => $plugin_id,
          '#disabled' => (bool) $missing,
          '#button_type' => $missing ? 'default' : 'primary',
          '#attributes' => ['class' => ['button--small']],
        ],
      ];
    }
    return $element;
  }

  /* Runs. */

  /**
   * Builds the recent runs with their results.
   *
   * While a run waits, or a manual run is younger than the timeout, it shows
   * what still waits in the queues and refreshes the page every 15 seconds.
   */
  protected function buildRuns(): array {

    $element = [
      '#type' => 'item',
      '#title' => $this->t('Runs'),
    ];
    $runs = $this->checkRuns->recent(20);
    if (!$runs) {
      $element['empty'] = [
        '#markup' => $this->t('No check ran in the last 30 days.'),
      ];
      return $element;
    }

    $message_ids = [];
    $uids = [];
    foreach ($runs as $run) {
      $message_ids = [...$message_ids, ...array_keys($run['messages'])];
      $uids[] = $run['uid'];
    }
    $messages = $this->entityTypeManager
      ->getStorage('lettermint_message')
      ->loadMultiple($message_ids);
    $emails = [];
    foreach ($messages as $message_id => $message) {
      if ($message instanceof LettermintMessageInterface) {
        $emails[$message_id] = $message->getEmail();
      }
    }
    $users = $this->entityTypeManager->getStorage('user')->loadMultiple($uids);

    $now = $this->time->getCurrentTime();
    $waiting = FALSE;
    foreach ($runs as $run) {
      $result = $this->checkRuns->evaluate($run['id']);
      $recent_manual = $run['manual'] && $now < $run['started_at'] + CheckRuns::TIMEOUT;
      $waiting = $waiting || $result->status === CheckStatus::Waiting || $recent_manual;
      $starter = $users[$run['uid']] ?? NULL;
      $started = $this->t('Started @time by @name.', [
        '@time' => $this->dateFormatter->format($run['started_at'], 'short'),
        '@name' => $starter?->label() ?? $this->t('a deleted user'),
      ]);
      $title = Html::escape($run['label']) . '<span class="align-right">'
        . $this->statusBadge($result->status) . '</span>';
      $element[$run['id']] = [
        '#type' => 'details',
        '#title' => Markup::create($title),
        '#open' => $result->status === CheckStatus::Waiting,
        'started' => ['#markup' => '<p>' . $started . '</p>'],
        'messages' => $this->buildMessages($run, $result, $emails),
      ];
    }

    if ($waiting) {
      $element['queues'] = $this->buildQueues();
      $element['#attached']['html_head'][] = [
        [
          '#tag' => 'meta',
          '#attributes' => ['http-equiv' => 'refresh', 'content' => '15'],
        ],
        'lettermint_checks_refresh',
      ];
    }

    return $element;
  }

  /**
   * Builds the table of the messages of a run.
   *
   * @param array<string, mixed> $run
   *   The run, with the expectation of each message.
   * @param \Drupal\lettermint_checks\CheckResult $result
   *   The result of the run.
   * @param array<int, string|null> $emails
   *   The recipient of each existing message of the runs, keyed by ID.
   */
  protected function buildMessages(array $run, CheckResult $result, array $emails): array {

    $rows = [];
    foreach ($result->messages as $message_id => $evaluated) {
      $received = [];
      foreach ($evaluated['received'] as $event) {
        $received[] = $this->t('@description (@time)', [
          '@description' => $event['webhook']->description(),
          '@time' => $this->dateFormatter->format($event['time'], 'short'),
        ]);
      }
      $expectation = $run['messages'][$message_id]['expectation'];
      $rows[] = [
        $emails[$message_id] ?? $this->t('Deleted message'),
        ['data' => $this->buildExpected($expectation)],
        ['data' => ['#theme' => 'item_list', '#items' => $received]],
        $evaluated['met'] ? $this->t('Yes') : $this->t('No'),
      ];
    }

    return [
      '#type' => 'table',
      '#header' => [
        $this->t('Recipient'),
        $this->t('Expected'),
        $this->t('Received'),
        $this->t('Met'),
      ],
      '#rows' => $rows,
    ];
  }

  /**
   * Builds the list of the expected webhooks, one item per alternative.
   */
  protected function buildExpected(CheckExpectation $expectation): array {
    $items = [];
    foreach ($expectation->alternatives as $alternative) {
      $descriptions = [];
      foreach ($alternative['events'] as $webhook) {
        $descriptions[] = (string) $webhook->description();
      }
      $events = implode(', ', $descriptions);
      $items[] = $items
        ? $this->t('or @events', ['@events' => $events])
        : $events;
    }
    return ['#theme' => 'item_list', '#items' => $items];
  }

  /**
   * Builds the counts of what still waits for cron in the queues.
   */
  protected function buildQueues(): array {

    $event_count = $this->queueFactory
      ->get(WebhookController::QUEUE)
      ->numberOfItems();
    $broadcast_count = $this->queueFactory
      ->get(BroadcastQueue::QUEUE)
      ->numberOfItems();

    return [
      '#type' => 'item',
      '#title' => $this->t('Waiting for cron'),
      '#description' => $this->t('Cron sends the broadcast items and processes the webhook events. The page refreshes every 15 seconds while a run waits.'),
      '#weight' => -1,
      'list' => [
        '#theme' => 'item_list',
        '#items' => [
          $this->formatPlural(
            $event_count,
            '1 webhook event',
            '@count webhook events',
          ),
          $this->formatPlural(
            $broadcast_count,
            '1 broadcast item',
            '@count broadcast items',
          ),
        ],
      ],
    ];
  }

  /* Badges. */

  /**
   * Renders the status of a run as a status badge of the Gin admin theme.
   */
  protected function statusBadge(CheckStatus $status): string {

    $label = match ($status) {
      CheckStatus::Passed => $this->t('Passed'),
      CheckStatus::Failed => $this->t('Failed'),
      CheckStatus::Waiting => $this->t('Waiting'),
      CheckStatus::Manual => $this->t('Manual'),
    };
    $modifier = match ($status) {
      CheckStatus::Passed => 'gin-status--success',
      CheckStatus::Failed => 'gin-status--danger',
      CheckStatus::Waiting => 'gin-status--warning',
      CheckStatus::Manual => NULL,
    };

    return $this->badge($label, $modifier);
  }

  /**
   * Renders a status badge of the Gin admin theme.
   */
  protected function badge(TranslatableMarkup $label, ?string $modifier): string {
    $classes = implode(' ', array_filter(['gin-status', $modifier]));
    return '<span class="' . $classes . '">' . Html::escape((string) $label) . '</span>';
  }

}
