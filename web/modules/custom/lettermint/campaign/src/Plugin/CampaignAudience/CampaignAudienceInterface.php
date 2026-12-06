<?php

namespace Drupal\lettermint_campaign\Plugin\CampaignAudience;

use Drupal\Component\Plugin\PluginInspectionInterface;
use Drupal\lettermint_campaign\Entity\CampaignInterface;

/**
 * Decides who receives a campaign.
 *
 * The campaign's audience settings are the plugin's configuration. The
 * sender takes the recipients once, when sending starts; that is the
 * snapshot. Nothing may assume an audience size, so recipients() yields IDs
 * instead of loading users.
 *
 * An audience narrows the topic's subscribers; it can't widen them. Consent
 * is given per topic, so the recipients worker drops every user who isn't
 * subscribed to the campaign's topic when their message is created, and
 * also blocked users and users without an address.
 */
interface CampaignAudienceInterface extends PluginInspectionInterface {

  /**
   * Gets the recipients of a campaign.
   *
   * @return iterable<int>
   *   The user IDs, each once.
   */
  public function recipients(CampaignInterface $campaign): iterable;

}
