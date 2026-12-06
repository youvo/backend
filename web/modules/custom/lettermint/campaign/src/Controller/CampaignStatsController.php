<?php

namespace Drupal\lettermint_campaign\Controller;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Service\CampaignStats;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shows the stats of a campaign.
 *
 * Headline numbers as Gin cards, the clicks per promoted entity and, once
 * the outcome window has passed, the outcomes before and after sending.
 * The live page is cached for five minutes; a closed campaign's page shows
 * its snapshot and is cached until the campaign changes.
 */
class CampaignStatsController implements ContainerInjectionInterface {

  use StringTranslationTrait;

  /**
   * The seconds the page of a campaign that isn't closed is cached.
   */
  const int LIVE_MAX_AGE = 300;

  public function __construct(
    protected CampaignStats $campaignStats,
    protected DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * Creates the controller.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('lettermint_campaign.stats'),
      $container->get('date.formatter'),
    );
  }

  /**
   * Builds the stats page of a campaign.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public function page(CampaignInterface $lettermint_campaign): array {

    $campaign = $lettermint_campaign;
    $stats = $this->campaignStats->forCampaign($campaign);
    $closed = $campaign->getStatus() === CampaignInterface::STATUS_CLOSED;

    $build['note'] = $this->note($campaign, $closed);
    $build['delivery'] = $this->deliveryCard($stats);
    $build['engagement'] = $this->engagementCard($stats);
    $build['targets'] = $this->targetsCard($stats);
    $build['outcomes'] = $this->outcomesCard($stats);
    // The dates of the notes follow the user's time zone.
    $build['#cache'] = [
      'contexts' => ['timezone'],
      'tags' => $campaign->getCacheTags(),
      'max-age' => $closed ? Cache::PERMANENT : static::LIVE_MAX_AGE,
    ];
    return $build;
  }

  /* Cards. */

  /**
   * Builds the card of recipients, delivery, bounces and complaints.
   *
   * @param array<string, mixed> $stats
   *   The stats of the campaign.
   *
   * @return array<string, mixed>
   *   The card.
   */
  protected function deliveryCard(array $stats): array {
    $counts = $stats['counts'];
    $rates = $stats['rates'];
    $card = $this->card($this->t('Delivery'));
    $card['recipients'] = $this->number($this->t('Recipients'), (string) $counts['recipients']);
    $card['sent'] = $this->number($this->t('Accepted by Lettermint'), (string) $counts['sent']);
    $card['delivered'] = $this->number(
      $this->t('Delivered'),
      $this->countWithRate($counts['delivered'], $rates['delivery_rate']),
    );
    $card['hard_bounced'] = $this->number(
      $this->t('Hard bounces'),
      $this->countWithRate($counts['hard_bounced'], $rates['bounce_rate']),
    );
    $card['soft_bounced_pending'] = $this->number(
      $this->t('Soft bounces, pending'),
      (string) $counts['soft_bounced_pending'],
    );
    $card['not_sent'] = $this->number(
      $this->t('Failed, suppressed or rejected'),
      (string) $counts['not_sent'],
    );
    $card['complaints'] = $this->number(
      $this->t('Spam complaints'),
      $this->countWithRate($counts['complaints'], $rates['complaint_rate']),
    );
    $card['unsubscribes'] = $this->number(
      $this->t('Unsubscribes'),
      $this->countWithRate($counts['unsubscribes'], $rates['unsubscribe_rate']),
    );
    return $card;
  }

  /**
   * Builds the card of opens and clicks, each rate with its base.
   *
   * @param array<string, mixed> $stats
   *   The stats of the campaign.
   *
   * @return array<string, mixed>
   *   The card.
   */
  protected function engagementCard(array $stats): array {
    $counts = $stats['counts'];
    $rates = $stats['rates'];
    $card = $this->card($this->t('Engagement'));
    $card['opened'] = $this->number(
      $this->t('Opens'),
      $this->countWithRate($counts['opened'], $rates['open_rate']),
      $this->trackedBase($counts['open_tracked_delivered']),
    );
    $card['privacy_only'] = $this->number(
      $this->t('Privacy proxy opens, reading unknown'),
      $this->countWithRate($counts['privacy_only'], $rates['privacy_open_rate']),
      $this->trackedBase($counts['open_tracked_delivered']),
    );
    $card['clicked'] = $this->number(
      $this->t('Clicks'),
      $this->countWithRate($counts['clicked'], $rates['click_rate']),
      $this->trackedBase($counts['click_tracked_delivered']),
    );
    $card['click_to_open'] = $this->number(
      $this->t('Click-to-open rate'),
      $this->rate($rates['click_to_open_rate']),
      $this->formatPlural(
        $counts['both_tracked_engaged'],
        'based on 1 opened or clicked message',
        'based on @count opened or clicked messages',
      ),
    );
    return $card;
  }

  /**
   * Builds the table of the promoted entities.
   *
   * @param array<string, mixed> $stats
   *   The stats of the campaign.
   *
   * @return array<string, mixed>
   *   The card.
   */
  protected function targetsCard(array $stats): array {

    $rows = [];
    foreach ($stats['targets'] as $target) {
      $rows[] = [
        $target['label'],
        $target['impressions'],
        $target['clicks'],
        $this->rate($target['click_rate']),
      ];
    }

    $card = $this->card($this->t('Promoted content'));
    $card['table'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Content'),
        $this->t('Impressions'),
        $this->t('Clicks'),
        $this->t('Click rate'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No promoted content was sent yet.'),
    ];
    $card['description'] = $this->paragraph($this->t('Clicks count each recipient once. The click rate is based on delivered messages that track clicks.'));
    return $card;
  }

  /**
   * Builds the outcomes before and after sending, or when they will show.
   *
   * @param array<string, mixed> $stats
   *   The stats of the campaign.
   *
   * @return array<string, mixed>
   *   The card.
   */
  protected function outcomesCard(array $stats): array {

    $card = $this->card($this->t('Outcomes'));
    if ($stats['outcomes_to'] === NULL) {
      $card['note'] = $this->paragraph($this->t('Outcomes compare the 14 days before and after sending. They show once the campaign was sent and those days have passed.'));
      return $card;
    }

    $date = $this->dateFormatter->format($stats['outcomes_to'], 'short');
    if (!$stats['outcomes_available']) {
      $card['note'] = $this->paragraph($this->t('Outcomes compare the 14 days before and after sending. They show from @date.', [
        '@date' => $date,
      ]));
      return $card;
    }

    $rows = [];
    foreach ($stats['targets'] as $target) {
      $rows[] = [
        $target['label'],
        $target['outcomes']['before'] ?? '–',
        $target['outcomes']['after'] ?? '–',
      ];
    }
    $card['table'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Content'),
        $this->t('14 days before'),
        $this->t('14 days after'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No promoted content was sent.'),
    ];
    $card['description'] = $this->paragraph($this->t('Outcomes count the success events of the content from all sources, not only from this campaign. They show a correlation, not proof. A dash means the content or its promotion is gone.'));
    return $card;
  }

  /* Elements. */

  /**
   * Builds the note whether the numbers still change.
   *
   * @return array<string, mixed>
   *   The message.
   */
  protected function note(CampaignInterface $campaign, bool $closed): array {

    if ($closed) {
      $closed_at = (int) $campaign->getClosedAt();
      $text = $this->t('The numbers are final: the campaign was closed on @date.', [
        '@date' => $this->dateFormatter->format($closed_at, 'short'),
      ]);
    }
    else {
      $text = $this->t('The numbers change until the campaign is closed, 30 days after sending. Test messages never count.');
    }

    return [
      '#theme' => 'status_messages',
      '#message_list' => [($closed ? 'status' : 'warning') => [$text]],
      '#status_headings' => [
        'status' => $this->t('Status message'),
        'warning' => $this->t('Warning message'),
      ],
    ];
  }

  /**
   * Builds a card, a Gin layer with a heading.
   *
   * @return array<string, mixed>
   *   The card.
   */
  protected function card(string|\Stringable $title): array {
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['gin-layer-wrapper']],
      'title' => [
        '#type' => 'html_tag',
        '#tag' => 'h2',
        '#value' => $title,
      ],
    ];
  }

  /**
   * Builds one number of a card, with its base as description.
   *
   * @return array<string, mixed>
   *   The item.
   */
  protected function number(string|\Stringable $title, string|\Stringable $value, string|\Stringable|null $description = NULL): array {
    return [
      '#type' => 'item',
      '#title' => $title,
      '#markup' => $value,
      '#description' => $description,
      // Outside a form the form builder sets no display defaults.
      '#title_display' => 'before',
      '#description_display' => 'after',
    ];
  }

  /**
   * Builds a paragraph.
   *
   * @return array<string, mixed>
   *   The paragraph.
   */
  protected function paragraph(string|\Stringable $text): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $text,
    ];
  }

  /**
   * Formats the base of an engagement rate.
   */
  protected function trackedBase(int $count): \Stringable {
    return $this->formatPlural(
      $count,
      'based on 1 tracked message',
      'based on @count tracked messages',
    );
  }

  /**
   * Formats a count with its rate.
   */
  protected function countWithRate(int $count, ?float $rate): string {
    return $count . ' (' . $this->rate($rate) . ')';
  }

  /**
   * Formats a rate as a percentage, a dash without a base.
   */
  protected function rate(?float $rate): string {
    return $rate === NULL ? '–' : number_format($rate * 100, 1) . ' %';
  }

}
