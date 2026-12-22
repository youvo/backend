<?php

namespace Drupal\lettermint_dev\Controller;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Link;
use Drupal\Core\Pager\PagerManagerInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint_dev\Form\ClearRequestsForm;
use Drupal\lettermint_dev\Form\ReplayForm;
use Drupal\lettermint_dev\Service\RequestLog;
use Drupal\lettermint_dev\Service\RowSnapshots;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Shows the logged webhook deliveries and how the site processed them.
 */
class WebhookDeliveriesController implements ContainerInjectionInterface {

  use StringTranslationTrait;

  /**
   * The rows on a page of the list.
   */
  const int PAGE_SIZE = 50;

  public function __construct(
    protected DateFormatterInterface $dateFormatter,
    protected FormBuilderInterface $formBuilder,
    protected PagerManagerInterface $pagerManager,
    protected RequestLog $requestLog,
    protected RowSnapshots $rowSnapshots,
  ) {}

  /**
   * Creates the controller.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('date.formatter'),
      $container->get('form_builder'),
      $container->get('pager.manager'),
      $container->get('lettermint_dev.request_log'),
      $container->get('lettermint_dev.row_snapshots'),
    );
  }

  /**
   * Allows the pages only with the development gate on.
   *
   * The permission is a separate route requirement.
   */
  public function access(): AccessResultInterface {
    return AccessResult::allowedIf(Settings::get('lettermint_dev') === TRUE)
      ->setCacheMaxAge(0);
  }

  /**
   * Builds the list of the logged deliveries, newest first.
   */
  public function list(): array {

    $total = $this->requestLog->count();
    $pager = $this->pagerManager->createPager($total, static::PAGE_SIZE);
    $offset = $pager->getCurrentPage() * static::PAGE_SIZE;
    $requests = $this->requestLog->list(static::PAGE_SIZE, $offset);
    $rows = [];
    foreach ($requests as $id => $request) {
      $rows[] = [
        ['data' => $this->requestLink($id, (int) $request['created'])],
        $request['event_type'] ?? '—',
        ['data' => $this->statusBadge((int) $request['status'])],
        ['data' => $this->verdictText($request['verdict'])],
        $request['source'],
        match (TRUE) {
          $request['trace'] === NULL => $this->t('no'),
          !empty($request['trace']['failed']) => $this->t('failed'),
          default => $this->t('yes'),
        },
      ];
    }

    $build['clear'] = $this->formBuilder->getForm(ClearRequestsForm::class);
    $build['refresh'] = Link::createFromRoute(
      $this->t('Refresh'),
      'lettermint_dev.webhooks',
    )->toRenderable();
    $build['table'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Time'),
        $this->t('Event type'),
        $this->t('Status'),
        $this->t('Verdict'),
        $this->t('Source'),
        $this->t('Processed'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No webhook deliveries logged yet.'),
    ];
    $build['pager'] = ['#type' => 'pager'];
    return $build;
  }

  /**
   * Builds the Request tab: the verdict, the headers and the body.
   */
  public function request(int $request_id): array {

    $request = $this->loadRequest($request_id);
    $verdict = $request['verdict'];
    $accepted = $verdict['accepted'] ?? NULL;
    $duplicate = $verdict['duplicate'] ?? NULL;
    $stored_event_id = $verdict['stored_event_id'] ?? NULL;
    $signature_text = $this->signatureText($verdict['signature'] ?? NULL);
    $accepted_text = $accepted === NULL ? '—' : $this->yesNo($accepted);
    $duplicate_text = $duplicate === NULL ? '—' : $this->yesNo($duplicate);

    $build['replay'] = $this->formBuilder
      ->getForm(ReplayForm::class, $request_id);
    $build['edit'] = Link::createFromRoute(
      $this->t('Edit and replay'),
      'lettermint_dev.webhooks.compose',
      [],
      ['query' => ['request' => $request_id]],
    )->toRenderable();
    $build['verdict'] = [
      '#type' => 'table',
      '#caption' => $this->t('Verdict'),
      '#header' => [$this->t('Check'), $this->t('Result')],
      '#rows' => [
        [$this->t('Signature'), $signature_text],
        [$this->t('Listened for'), $accepted_text],
        [$this->t('Duplicate'), $duplicate_text],
        [$this->t('Stored event ID'), $stored_event_id === NULL ? '—' : (string) $stored_event_id],
      ],
    ];
    $yes = $this->t('yes');
    if (!empty($verdict['test'])) {
      $build['verdict']['#rows'][] = [$this->t('Test delivery'), $yes];
    }
    if (!empty($verdict['paused'])) {
      $build['verdict']['#rows'][] = [$this->t('Receiving paused'), $yes];
    }
    if (!empty($verdict['body_too_large'])) {
      $build['verdict']['#rows'][] = [$this->t('Body too large'), $yes];
    }

    $header_rows = [];
    foreach ($request['headers'] as $name => $value) {
      $header_rows[] = [$name, (string) $value];
    }
    $build['headers'] = [
      '#type' => 'table',
      '#caption' => $this->t('Headers'),
      '#header' => [$this->t('Name'), $this->t('Value')],
      '#rows' => $header_rows,
      '#empty' => $this->t('No headers.'),
    ];

    $body = Json::decode($request['body']);
    $build['body'] = [
      '#type' => 'item',
      '#title' => $this->t('Body'),
      'pre' => [
        '#prefix' => '<pre>',
        '#plain_text' => is_array($body) ? static::prettyJson($body) : $request['body'],
        '#suffix' => '</pre>',
      ],
    ];
    return $build;
  }

  /**
   * Builds the Processing tab: the event and the listeners that handled it.
   */
  public function processing(int $request_id): array {

    $request = $this->loadRequest($request_id);
    $trace = $request['trace'];
    if ($trace === NULL) {
      return ['#markup' => $this->t('Not processed yet.')];
    }

    $listener_rows = [];
    foreach ($trace['listeners'] as $index => $listener) {
      $exception = $listener['exception'];
      $listener_rows[] = [
        $index + 1,
        $listener['name'],
        $listener['duration_ms'],
        $exception === NULL ? '—' : $exception['class'] . ': ' . $exception['message'],
      ];
    }

    if (!empty($trace['failed'])) {
      $build['failed'] = [
        '#markup' => $this->t('Failed: the event stays unprocessed and is retried.'),
      ];
    }
    $build['event'] = [
      '#type' => 'table',
      '#header' => [$this->t('Field'), $this->t('Value')],
      '#rows' => [
        [$this->t('Event class'), $trace['event_class']],
        [$this->t('Message entity ID'), (string) ($trace['message_id'] ?? '—')],
        [$this->t('Link ID'), (string) ($trace['link_id'] ?? '—')],
      ],
    ];
    $build['listeners'] = [
      '#type' => 'table',
      '#caption' => $this->t('Listeners'),
      '#header' => [
        '#',
        $this->t('Name'),
        $this->t('Milliseconds'),
        $this->t('Exception'),
      ],
      '#rows' => $listener_rows,
      '#empty' => $this->t('No listeners were called.'),
    ];
    return $build;
  }

  /**
   * Builds the Diff tab: the fields of the Lettermint rows the event changed.
   */
  public function diff(int $request_id): array {

    $request = $this->loadRequest($request_id);
    $snapshots = $request['snapshots'];
    if ($snapshots === NULL) {
      return ['#markup' => $this->t('Not processed yet.')];
    }

    $build = [];
    ['before' => $before, 'after' => $after] = $snapshots;
    $diff = $this->rowSnapshots->diff($before, $after);
    foreach ($diff as $row_key => $fields) {
      $field_rows = [];
      foreach ($fields as $field => $change) {
        $field_rows[] = [
          $field,
          $this->valueCell($change['before']),
          $this->valueCell($change['after']),
        ];
      }
      $build[$row_key] = [
        '#type' => 'details',
        '#title' => $row_key,
        '#open' => TRUE,
        'table' => [
          '#type' => 'table',
          '#header' => [
            $this->t('Field'),
            $this->t('Before'),
            $this->t('After'),
          ],
          '#rows' => $field_rows,
        ],
      ];
    }
    return $build ?: ['#markup' => $this->t('No changes.')];
  }

  /**
   * Pretty-prints a value as JSON.
   *
   * Exception to the Json::encode() rule: this is display only, and
   * Json::encode() has no pretty-print flag.
   */
  public static function prettyJson(mixed $value): string {
    return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
  }

  /* Load and format. */

  /**
   * Loads a logged delivery.
   *
   * @return array<string, mixed>
   *   The row with decoded JSON columns.
   */
  protected function loadRequest(int $request_id): array {
    return $this->requestLog->load($request_id)
      ?? throw new NotFoundHttpException();
  }

  /**
   * Builds a table cell for a value of the diff.
   *
   * @return array<string, mixed>|string
   *   NULL as a dash, strings as they are and other values as JSON.
   */
  protected function valueCell(mixed $value): array|string {
    if ($value === NULL) {
      return '—';
    }
    if (is_string($value)) {
      return $value;
    }
    return [
      'data' => [
        '#prefix' => '<pre>',
        '#plain_text' => static::prettyJson($value),
        '#suffix' => '</pre>',
      ],
    ];
  }

  /**
   * Builds the link of a delivery, labeled with its time.
   *
   * @return array<string, mixed>
   *   The link render array.
   */
  protected function requestLink(int $request_id, int $created): array {
    return Link::createFromRoute(
      $this->dateFormatter->format($created, 'short'),
      'lettermint_dev.webhooks.request',
      ['request_id' => $request_id],
    )->toRenderable();
  }

  /**
   * Builds the badge of a response status.
   *
   * @return array<string, mixed>
   *   A Gin status badge: success for 2xx, warning for 4xx, danger otherwise.
   */
  protected function statusBadge(int $status): array {
    $level = match (TRUE) {
      $status < 300 => 'success',
      $status < 500 => 'warning',
      default => 'danger',
    };
    return [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#attributes' => ['class' => ['gin-status', 'gin-status--' . $level]],
      '#value' => (string) $status,
    ];
  }

  /**
   * Summarizes a verdict in a few words.
   */
  protected function verdictText(array $verdict): TranslatableMarkup {
    $signature = $verdict['signature'] ?? NULL;
    return match (TRUE) {
      !empty($verdict['body_too_large']) => $this->t('body too large'),
      $signature === NULL => $this->t('no secret'),
      !$signature['valid'] => $this->t('signature invalid: @reason', ['@reason' => $signature['reason']]),
      !empty($verdict['test']) => $this->t('test delivery'),
      !empty($verdict['paused']) => $this->t('receiving paused'),
      ($verdict['accepted'] ?? TRUE) === FALSE => $this->t('not listened for'),
      !empty($verdict['duplicate']) => $this->t('duplicate'),
      ($verdict['stored_event_id'] ?? NULL) !== NULL => $this->t('stored'),
      default => $this->t('not stored'),
    };
  }

  /**
   * Describes the signature check of a verdict.
   *
   * @param array{valid: bool, reason: string|null}|null $signature
   *   The signature check, or NULL without a webhook secret.
   */
  protected function signatureText(?array $signature): TranslatableMarkup {
    return match (TRUE) {
      $signature === NULL => $this->t('No webhook secret configured'),
      $signature['valid'] => $this->t('Valid'),
      default => $this->t('Invalid: @reason', ['@reason' => $signature['reason']]),
    };
  }

  /**
   * Gets "yes" or "no".
   */
  protected function yesNo(bool $value): TranslatableMarkup {
    return $value ? $this->t('yes') : $this->t('no');
  }

}
