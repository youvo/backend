<?php

namespace Drupal\lettermint_broadcast\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRouteInterface;
use Drupal\lettermint\Service\LettermintClientFactory;

/**
 * Hook implementations that warn when broadcasts can't be sent.
 */
class BroadcastRequirementsHooks {

  use StringTranslationTrait;

  public function __construct(
    protected LettermintClientFactory $clientFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   *
   * Warns while broadcast messages wait and no sending token is set: the
   * worker then sends nothing, and nothing else tells. Test messages don't
   * count on a site that delivers them locally.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirementsSendingToken(): array {

    if ($this->clientFactory->hasSendingToken()) {
      return [];
    }

    $query = $this->entityTypeManager
      ->getStorage('lettermint_message')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('message_type', LettermintRouteInterface::ROUTE_TYPE_BROADCAST)
      ->condition('status', LettermintMessageInterface::STATUS_QUEUED)
      ->range(0, 1);
    if (!empty(Settings::get('lettermint', [])['deliver_tests_locally'])) {
      $query->condition('test', FALSE);
    }
    if ($query->execute() === []) {
      return [];
    }

    return [
      'lettermint_broadcast_sending_token' => [
        'title' => $this->t('Lettermint broadcasts'),
        'value' => $this->t('Waiting for a sending token'),
        'severity' => RequirementSeverity::Warning,
        'description' => $this->t('Broadcast messages are queued, but no sending token is set, so none of them is sent. Set <code>@sending_token</code> in settings.php.', [
          '@sending_token' => "\$settings['lettermint']['sending_token']",
        ]),
      ],
    ];
  }

}
