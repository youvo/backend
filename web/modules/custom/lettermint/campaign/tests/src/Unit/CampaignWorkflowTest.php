<?php

namespace Drupal\Tests\lettermint_campaign\Unit;

use Drupal\lettermint_campaign\Entity\Campaign;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the allowed transitions of the campaign workflow.
 */
#[CoversClass(Campaign::class)]
#[Group('lettermint_campaign')]
class CampaignWorkflowTest extends UnitTestCase {

  /**
   * Tests every transition from every status.
   *
   * The expected pairs follow the spec's table, written out here instead of
   * read from the entity's constant.
   */
  public function testTransitions(): void {

    $allowed = [
      'schedule' => ['draft'],
      'unschedule' => ['scheduled'],
      'startSending' => ['scheduled'],
      'markSent' => ['sending'],
      'close' => ['sent'],
      'cancel' => ['draft', 'scheduled', 'sending'],
    ];
    $statuses = ['draft', 'scheduled', 'sending', 'sent', 'closed', 'canceled'];

    $this->assertSame(array_keys($allowed), array_keys(CampaignInterface::TRANSITIONS));
    foreach ($allowed as $transition => $from_statuses) {
      foreach ($statuses as $status) {
        $expected = in_array($status, $from_statuses, TRUE);
        $this->assertSame($expected, Campaign::isTransitionAllowed($transition, $status), "$transition from $status");
      }
    }
    $this->assertFalse(Campaign::isTransitionAllowed('unknown', 'draft'));
  }

}
