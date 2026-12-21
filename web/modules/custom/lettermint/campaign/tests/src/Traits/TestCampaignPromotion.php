<?php

namespace Drupal\Tests\lettermint_campaign\Traits;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Plugin\CampaignPromotion\CampaignPromotionBase;

/**
 * A promotion for tests, put in place through a stub promotion manager.
 *
 * Its one setting is a free text of editorial picks. It selects the items a
 * test gives it, records whom it selected them for, resolves the URLs a test
 * maps and counts the outcomes a test fixed.
 */
class TestCampaignPromotion extends CampaignPromotionBase {

  /**
   * The items that select() returns.
   *
   * @var \Drupal\lettermint_campaign\PromotionItem[]
   */
  public array $items = [];

  /**
   * The IDs of the recipients select() was called for, NULL for none.
   *
   * @var array<int, int|null>
   */
  public array $recipientIds = [];

  /**
   * The entities that resolve() returns, keyed by URL.
   *
   * @var \Drupal\Core\Entity\EntityInterface[]
   */
  public array $resolvedEntities = [];

  /**
   * The teasers that teaser() returns, keyed by entity ID.
   *
   * @var array<string|int, array{subtitle: string|null, description: string|null, image_url: string|null}>
   */
  public array $teasers = [];

  /**
   * A callback that teaser() calls with the entity, to probe its context.
   */
  public ?\Closure $onTeaser = NULL;

  /**
   * Whether select() throws instead of returning the items.
   */
  public bool $failsToSelect = FALSE;

  /**
   * The outcomes that outcomes() returns, by entity ID and start of period.
   *
   * @var array<string|int, array<int, int>>
   */
  public array $outcomeCounts = [];

  /**
   * The periods outcomes() was asked for, as [entity ID, from, to].
   *
   * @var array<int, array{string|int|null, int, int}>
   */
  public array $outcomePeriods = [];

  /**
   * Builds the form of the editorial picks.
   *
   * @param array<string, mixed> $form
   *   The subform.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the subform.
   *
   * @return array<string, mixed>
   *   The subform.
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $form['picks'] = [
      '#type' => 'textfield',
      '#title' => 'Editorial picks',
      '#default_value' => $this->configuration['picks'],
    ];
    return $form;
  }

  /**
   * Declares the editorial picks.
   *
   * @return array<string, mixed>
   *   The default configuration.
   */
  public function defaultConfiguration(): array {
    return ['picks' => ''];
  }

  /**
   * Records the recipient and returns the items the test gave.
   */
  public function select(CampaignInterface $campaign, ?AccountInterface $recipient, array $settings): array {
    $this->recipientIds[] = $recipient === NULL ? NULL : (int) $recipient->id();
    if ($this->failsToSelect) {
      throw new \RuntimeException('The test promotion fails to select.');
    }
    return $this->items;
  }

  /**
   * Gets the absolute URL of the entity.
   */
  public function url(EntityInterface $entity): string {
    return $entity->toUrl()->setAbsolute()->toString();
  }

  /**
   * Calls the test's probe, then gets the teaser the test gave, if any.
   *
   * @return array{subtitle: string|null, description: string|null, image_url: string|null}
   *   The teaser.
   */
  public function teaser(EntityInterface $entity): array {
    if ($this->onTeaser !== NULL) {
      ($this->onTeaser)($entity);
    }
    return $this->teasers[$entity->id()] ?? parent::teaser($entity);
  }

  /**
   * Resolves the URLs the test mapped.
   */
  public function resolve(string $url): ?EntityInterface {
    return $this->resolvedEntities[$url] ?? NULL;
  }

  /**
   * Records the period and returns the outcomes the test fixed, else 0.
   */
  public function outcomes(EntityInterface $entity, int $from, int $to): int {
    $this->outcomePeriods[] = [$entity->id(), $from, $to];
    return $this->outcomeCounts[$entity->id()][$from] ?? 0;
  }

}
