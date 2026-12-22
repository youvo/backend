<?php

namespace Drupal\lettermint_campaign;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Url;
use Drupal\lettermint\Service\LettermintClientFactory;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists the campaigns, newest first, with their status as a badge.
 */
class CampaignListBuilder extends EntityListBuilder {

  public function __construct(
    EntityTypeInterface $entity_type,
    EntityStorageInterface $storage,
    protected LettermintClientFactory $clientFactory,
    protected DateFormatterInterface $dateFormatter,
  ) {
    parent::__construct($entity_type, $storage);
  }

  /**
   * Creates the list builder.
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    return new static(
      $entity_type,
      $container->get('entity_type.manager')->getStorage($entity_type->id()),
      $container->get('lettermint.client_factory'),
      $container->get('date.formatter'),
    );
  }

  /**
   * Renders the campaign table, with a warning when nothing can be sent.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public function render(): array {

    $build = parent::render();
    if ($this->clientFactory->hasSendingToken()) {
      return $build;
    }

    $build['sending_token_warning'] = [
      '#theme' => 'status_messages',
      '#message_list' => [
        'warning' => [
          $this->t('No Lettermint sending token is set. Scheduled campaigns start at their time, but their messages wait until a sending token is set in settings.php.'),
        ],
      ],
      '#status_headings' => ['warning' => $this->t('Warning message')],
      '#weight' => -100,
      // The token comes from settings.php, which no cache tag follows.
      '#cache' => ['max-age' => 0],
    ];
    return $build;
  }

  /**
   * Builds the header of the campaign table.
   */
  public function buildHeader(): array {
    $header['label'] = $this->t('Campaign');
    $header['topic'] = $this->t('Topic');
    $header['status'] = $this->t('Status');
    $header['scheduled_at'] = $this->t('Scheduled');
    $header['sent_at'] = $this->t('Sent');
    return $header + parent::buildHeader();
  }

  /**
   * Builds the row of a campaign.
   */
  public function buildRow(EntityInterface $entity): array {

    if (!$entity instanceof CampaignInterface) {
      return parent::buildRow($entity);
    }

    $topic = $entity->getTopic();
    $row['label'] = $entity->label();
    $row['topic'] = $topic?->label() ?? $entity->getTopicId();
    $row['status'] = $this->statusBadge($entity);
    $row['scheduled_at'] = $this->formatTime($entity->getScheduledAt());
    $row['sent_at'] = $this->formatTime($entity->getSentAt());
    return $row + parent::buildRow($entity);
  }

  /**
   * Adds test sends, the workflow and the stats to the operations.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The campaign.
   * @param \Drupal\Core\Cache\CacheableMetadata|null $cacheability
   *   The cacheability of the operations, which depends on their access.
   *
   * @return array<string, array<string, mixed>>
   *   The operations.
   */
  protected function getDefaultOperations(EntityInterface $entity, ?CacheableMetadata $cacheability = NULL): array {

    $cacheability ??= new CacheableMetadata();
    $operations = parent::getDefaultOperations($entity, $cacheability);
    $sending_operations = [
      'test_send' => $this->t('Send a test'),
      'schedule' => $this->t('Schedule'),
      'unschedule' => $this->t('Unschedule'),
      'cancel' => $this->t('Cancel'),
    ];
    $weight = 20;
    foreach ($sending_operations as $operation => $title) {
      $access = $entity->access($operation, return_as_object: TRUE);
      $cacheability->addCacheableDependency($access);
      if ($access->isAllowed()) {
        $url = $entity->toUrl(strtr($operation, '_', '-') . '-form');
        $operations[$operation] = [
          'title' => $title,
          'weight' => $weight,
          'url' => $this->ensureDestination($url),
        ];
      }
      $weight++;
    }

    // The stats of a campaign whose sending started.
    $cacheability->addCacheableDependency($entity);
    if (!$entity instanceof CampaignInterface || $entity->getSendingStartedAt() === NULL) {
      return $operations;
    }
    $url = Url::fromRoute('entity.lettermint_campaign.stats', [
      'lettermint_campaign' => $entity->id(),
    ]);
    $access = $url->access(NULL, TRUE);
    $cacheability->addCacheableDependency($access);
    if ($access->isAllowed()) {
      $operations['stats'] = [
        'title' => $this->t('Stats'),
        'weight' => $weight,
        'url' => $url,
      ];
    }
    return $operations;
  }

  /**
   * Gets the IDs of the campaigns, newest first.
   *
   * @return string[]
   *   The campaign IDs.
   */
  protected function getEntityIds(): array {
    $query = $this->getStorage()
      ->getQuery()
      ->accessCheck(TRUE)
      ->sort('id', 'DESC');
    if ($this->limit) {
      $query->pager($this->limit);
    }
    return $query->execute();
  }

  /**
   * Renders the status as a Gin badge.
   *
   * @return array<string, mixed>
   *   The table cell.
   */
  protected function statusBadge(CampaignInterface $campaign): array {
    $status = $campaign->getStatus();
    $modifier = match ($status) {
      CampaignInterface::STATUS_SCHEDULED,
      CampaignInterface::STATUS_SENDING => 'gin-status--warning',
      CampaignInterface::STATUS_SENT => 'gin-status--success',
      CampaignInterface::STATUS_CANCELED => 'gin-status--danger',
      default => NULL,
    };
    $labels = [
      CampaignInterface::STATUS_DRAFT => $this->t('Draft'),
      CampaignInterface::STATUS_SCHEDULED => $this->t('Scheduled'),
      CampaignInterface::STATUS_SENDING => $this->t('Sending'),
      CampaignInterface::STATUS_SENT => $this->t('Sent'),
      CampaignInterface::STATUS_CLOSED => $this->t('Closed'),
      CampaignInterface::STATUS_CANCELED => $this->t('Canceled'),
    ];
    return [
      'data' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => $labels[$status] ?? $status,
        '#attributes' => ['class' => array_filter(['gin-status', $modifier])],
      ],
    ];
  }

  /**
   * Formats a time for the table, or nothing without one.
   */
  protected function formatTime(?int $timestamp): string {
    if ($timestamp === NULL) {
      return '';
    }
    return $this->dateFormatter->format($timestamp, 'short');
  }

}
