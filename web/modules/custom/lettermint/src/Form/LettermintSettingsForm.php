<?php

namespace Drupal\lettermint\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\lettermint\Event\LettermintWebhook;
use Drupal\lettermint\Event\LettermintWebhookGroup;
use Drupal\lettermint\Service\WebhookConfig;
use Drupal\lettermint\Service\WebhookHealth;
use Drupal\lettermint\Service\WebhookStatus;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Configures which Lettermint webhook requests the site accepts and processes.
 */
class LettermintSettingsForm extends ConfigFormBase {

  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    protected TimeInterface $time,
    protected WebhookConfig $webhookConfig,
    protected WebhookHealth $webhookHealth,
    protected WebhookStatus $webhookStatus,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

  /**
   * Creates the form.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('datetime.time'),
      $container->get('lettermint.webhook_config'),
      $container->get('lettermint.webhook_health'),
      $container->get('lettermint.webhook_status'),
    );
  }

  /**
   * Gets the form ID.
   */
  public function getFormId(): string {
    return 'lettermint_settings';
  }

  /**
   * Builds the form: the setup status, the webhook switches and the events.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {

    $config = $this->config('lettermint.settings');

    $form['setup'] = $this->buildSetup();

    $form['webhook'] = [
      '#type' => 'details',
      '#title' => $this->t('Webhook'),
      '#open' => TRUE,
      '#tree' => TRUE,
    ];
    $form['webhook']['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Accept webhook requests'),
      '#default_value' => $config->get('webhook.enabled'),
    ];
    $form['webhook']['processing'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Process webhook events'),
      '#description' => $this->t('Switch this off during deploys and migrations to store incoming events without dispatching them.'),
      '#default_value' => $config->get('webhook.processing'),
    ];

    $form['webhook']['events'] = $this->buildEvents();

    return parent::buildForm($form, $form_state);
  }

  /**
   * Saves the settings, with the required and checked events as a sorted list.
   *
   * Required events are disabled checkboxes, so they are not submitted.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {

    $values = $form_state->getValue('webhook');
    $events = array_keys($this->webhookConfig->requiredEvents());
    foreach ($values['events'] as $checked) {
      $events = array_merge($events, array_keys(array_filter($checked)));
    }
    $events = array_unique($events);
    sort($events);
    $this->config('lettermint.settings')
      ->set('webhook.enabled', (bool) $values['enabled'])
      ->set('webhook.processing', (bool) $values['processing'])
      ->set('webhook.events', $events)
      ->save();

    parent::submitForm($form, $form_state);
  }

  /**
   * Runs the webhook health check now, as cron does every hour.
   */
  public function runHealthCheck(array &$form, FormStateInterface $form_state): void {

    $result = $this->webhookHealth->run($this->time->getRequestTime());
    if ($result === NULL) {
      $this->messenger()->addError($this->t('The health check needs a team token and a webhook ID.'));
      return;
    }

    $count = count($result['problems']);
    if ($count === 0) {
      $this->messenger()->addStatus($this->t('The health check found no problems.'));
      return;
    }
    $message = $this->formatPlural($count, 'The health check found 1 problem.', 'The health check found @count problems.');
    $this->messenger()->addWarning($message);
  }

  /**
   * Builds the event checkboxes, grouped, with their purpose.
   *
   * Each event says what it tells and whether a module requires it. Required
   * events are always on, so only optional events can be switched off.
   */
  protected function buildEvents(): array {

    $required = $this->webhookConfig->requiredEvents();
    $selected = $this->webhookConfig->getEvents();

    $events = [
      '#type' => 'item',
      '#title' => $this->t('Webhook events'),
      '#description' => $this->t('Required events keep this module working. The others are optional: the module turns every received event into a Drupal event, so extensions can react to it.'),
      '#description_display' => 'before',
    ];
    foreach (LettermintWebhookGroup::cases() as $group) {
      $events[$group->name] = [
        '#type' => 'checkboxes',
        '#title' => $group->label(),
        '#options' => [],
        '#default_value' => [],
      ];
    }

    foreach (LettermintWebhook::cases() as $webhook) {
      $description = $webhook->description();
      if (isset($required[$webhook->value])) {
        $description = $this->t('@description (required)', [
          '@description' => $description,
        ]);
      }
      $group = $webhook->group()->name;
      $events[$group]['#options'][$webhook->value] = $webhook->value;
      $events[$group][$webhook->value]['#description'] = $description;
      $events[$group][$webhook->value]['#disabled'] = isset($required[$webhook->value]);
      if (in_array($webhook->value, $selected, TRUE)) {
        $events[$group]['#default_value'][] = $webhook->value;
      }
    }

    return $events;
  }

  /**
   * Builds the instructions for creating the webhook in Lettermint.
   *
   * The secret and the webhook ID live in settings.php, never in config, so
   * the form only says whether they are set.
   */
  protected function buildSetup(): array {

    $url = $this->webhookConfig->getUrl();

    // In the order and the words of the webhook form in Lettermint.
    $settings = [
      [$this->t('Name'), $this->config('system.site')->get('name')],
      [$this->t('Endpoint URL'), $url],
      [$this->t('Applies to'), $this->t('The project of this site')],
      [$this->t('Enabled'), $this->t('On')],
      [$this->t('Include machine events'), $this->t('Off')],
      [$this->t('Events'), $this->t('The webhook events checked below')],
      [$this->t('Delivery mode'), $this->t('Live')],
    ];

    $steps = [
      [
        '1',
        $this->t('In the Lettermint dashboard, open Webhooks and create a webhook with the settings above. Lettermint only delivers to public HTTPS URLs.'),
      ],
      [
        '2',
        $this->t('Copy its signing secret and ID into <code>@webhook_secret</code> and <code>@webhook_id</code> in settings.php. The ID is the UUID in the URL path of the webhook page in the dashboard.', [
          '@webhook_secret' => "\$settings['lettermint']['webhook_secret']",
          '@webhook_id' => "\$settings['lettermint']['webhook_id']",
        ]),
      ],
      [
        '3',
        $this->t('For the health check, the suppression sync and lifting an unsubscribe once someone confirms a new subscription, open Manage team, then API tokens, and click Create API token. Turn on Webhooks: Read, Suppressions: Read and Write, and leave everything else off. Copy the token into <code>@team_token</code>.', [
          '@team_token' => "\$settings['lettermint']['team_token']",
        ]),
      ],
      [
        '4',
        $this->t('Click Send test event. The site answers the test without storing it.'),
      ],
    ];

    // The status badges float right in the summary, with core's align-right
    // utility, so they show while the details are closed.
    $receiving = $this->webhookStatus->receiving();
    $health = $this->webhookStatus->health();
    $problems = $health['problems'];
    $badges = $this->statusBadge($receiving) . ' ' . $this->statusBadge($health);
    $title = Markup::create($this->t('Setup') . '<span class="align-right">' . $badges . '</span>');
    // Open until both receiving and health are confirmed, so the steps and
    // the health check button are at hand while setting up.
    $all_good = $receiving['severity'] === RequirementSeverity::OK
      && $health['severity'] === RequirementSeverity::OK;

    return [
      '#type' => 'details',
      '#title' => $title,
      '#open' => !$all_good,
      'problems' => [
        '#type' => 'item',
        '#title' => $this->t('Problems'),
        '#access' => (bool) $problems,
        'list' => [
          '#theme' => 'item_list',
          '#items' => $problems,
        ],
      ],
      'settings' => [
        '#type' => 'table',
        '#header' => [$this->t('Setting'), $this->t('Value')],
        '#rows' => $settings,
      ],
      'steps' => [
        '#type' => 'item',
        '#title' => $this->t('Steps'),
        'table' => [
          '#type' => 'table',
          '#rows' => $steps,
        ],
      ],
      'run_health_check' => [
        '#type' => 'submit',
        '#value' => $this->t('Run health check'),
        '#submit' => ['::runHealthCheck'],
        '#limit_validation_errors' => [],
        '#access' => $this->webhookStatus->canCheckHealth(),
      ],
    ];
  }

  /**
   * Renders a webhook state as a status badge of the Gin admin theme.
   *
   * @param array{label: \Drupal\Core\StringTranslation\TranslatableMarkup, severity: \Drupal\Core\Extension\Requirement\RequirementSeverity, checked: ?\Drupal\Core\StringTranslation\TranslatableMarkup} $state
   *   The state from the webhook status service.
   */
  protected function statusBadge(array $state): string {

    $modifier = match ($state['severity']) {
      RequirementSeverity::OK => ' gin-status--success',
      RequirementSeverity::Warning => ' gin-status--warning',
      RequirementSeverity::Error => ' gin-status--danger',
      default => '',
    };
    $title = $state['checked'] ? ' title="' . Html::escape((string) $state['checked']) . '"' : '';

    return '<span class="gin-status' . $modifier . '"' . $title . '>' . $state['label'] . '</span>';
  }

  /**
   * Gets the names of the editable config objects.
   */
  protected function getEditableConfigNames(): array {
    return ['lettermint.settings'];
  }

}
