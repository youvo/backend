<?php

namespace Drupal\lettermint_campaign\Plugin\CampaignPromotion;

use Drupal\Component\Plugin\ConfigurableInterface;
use Drupal\Component\Plugin\PluginInspectionInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Plugin\PluginFormInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\lettermint_campaign\Entity\CampaignInterface;

/**
 * Decides what each recipient of a campaign sees, and maps it back.
 *
 * One plugin per kind of content, such as projects or courses. The module
 * ships none. A campaign uses each plugin at most once: its promotions are
 * keyed by plugin ID, and the stats map each link back to its plugin by
 * that ID. The campaign stores each promotion's settings, which the
 * campaign form edits through the plugin's configuration form and reads
 * back from getConfiguration() after submitConfigurationForm().
 */
interface CampaignPromotionInterface extends ConfigurableInterface, PluginFormInterface, PluginInspectionInterface {

  /**
   * Selects the entities a recipient gets, and why.
   *
   * Selection reads live data, so it is asked once per message: the builder
   * stores the result as the message's link rows.
   *
   * @param \Drupal\lettermint_campaign\Entity\CampaignInterface $campaign
   *   The campaign.
   * @param \Drupal\Core\Session\AccountInterface|null $recipient
   *   The recipient, or NULL for a test address without a user; then the
   *   editorial picks or a generic selection.
   * @param array<string, mixed> $settings
   *   The promotion's settings on the campaign, the same array as the
   *   plugin's configuration.
   *
   * @return \Drupal\lettermint_campaign\PromotionItem[]
   *   The selected entities, in the order of the message.
   */
  public function select(CampaignInterface $campaign, ?AccountInterface $recipient, array $settings): array;

  /**
   * Gets the absolute URL of an entity in the message.
   *
   * The builder calls it in the campaign's language, with the entity's
   * translation in that language when one exists.
   */
  public function url(EntityInterface $entity): string;

  /**
   * Gets the teaser of an entity in the message.
   *
   * The message renders it with the label: a subtitle, such as who offers
   * the entity, a short description and an image. The texts are plain text
   * and the image URL is absolute. Like url(), it is called in the
   * campaign's language, with the entity's translation in that language.
   *
   * @return array{subtitle: string|null, description: string|null, image_url: string|null}
   *   The subtitle, the description and the image URL, each NULL when there
   *   is none.
   */
  public function teaser(EntityInterface $entity): array;

  /**
   * Finds the entity of a clicked URL that matches no recorded link.
   *
   * @return \Drupal\Core\Entity\EntityInterface|null
   *   The entity, or NULL when the URL is not one of this plugin's.
   */
  public function resolve(string $url): ?EntityInterface;

  /**
   * Counts the success events of an entity in a period, such as applies.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The promoted entity.
   * @param int $from
   *   The start of the period, a timestamp.
   * @param int $to
   *   The end of the period, a timestamp.
   *
   * @return int
   *   The number of events, never who caused them.
   */
  public function outcomes(EntityInterface $entity, int $from, int $to): int;

}
