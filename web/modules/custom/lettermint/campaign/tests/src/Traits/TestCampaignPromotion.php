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
 * test gives it.
 */
class TestCampaignPromotion extends CampaignPromotionBase {

  /**
   * The items that select() returns.
   *
   * @var \Drupal\lettermint_campaign\PromotionItem[]
   */
  public array $items = [];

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
   * Returns the items the test gave.
   */
  public function select(CampaignInterface $campaign, ?AccountInterface $recipient, array $settings): array {
    return $this->items;
  }

  /**
   * Gets the absolute URL of the entity.
   */
  public function url(EntityInterface $entity): string {
    return $entity->toUrl()->setAbsolute()->toString();
  }

  /**
   * Resolves no URL.
   */
  public function resolve(string $url): ?EntityInterface {
    return NULL;
  }

  /**
   * Counts no outcomes.
   */
  public function outcomes(EntityInterface $entity, int $from, int $to): int {
    return 0;
  }

}
