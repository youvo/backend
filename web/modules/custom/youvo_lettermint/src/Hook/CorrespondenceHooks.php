<?php

namespace Drupal\youvo_lettermint\Hook;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\correspondence\CorrespondenceInterface;
use Drupal\lettermint\DeliveryStatus;
use Drupal\lettermint\Entity\LettermintMessageInterface;

/**
 * Hook implementations that show the delivery status in the timeline.
 */
class CorrespondenceHooks {

  use StringTranslationTrait;

  public function __construct(
    protected EntityRepositoryInterface $entityRepository,
  ) {}

  /**
   * Implements hook_preprocess_HOOK() for correspondence.
   *
   * The Lettermint message of a mail shares the UUID of its entry.
   */
  #[Hook('preprocess_correspondence')]
  public function preprocessCorrespondence(array &$variables): void {

    $entry = $variables['elements']['#correspondence'];
    assert($entry instanceof CorrespondenceInterface);
    if ($entry->isNote()) {
      return;
    }

    $message = $this->entityRepository
      ->loadEntityByUuid('lettermint_message', $entry->uuid());
    if (!$message instanceof LettermintMessageInterface) {
      return;
    }

    // A later status change shows without a manual cache clear.
    $variables['#cache']['tags'] = Cache::mergeTags($variables['#cache']['tags'] ?? [], $message->getCacheTags());
    $status = DeliveryStatus::tryFrom((string) $message->getDeliveryStatus());
    $variables['delivery'] = match ($status) {
      DeliveryStatus::Delivered => [
        'label' => $this->t('Delivered'),
        'failed' => FALSE,
      ],
      DeliveryStatus::SoftBounced => [
        'label' => $this->t('Delivery delayed'),
        'failed' => FALSE,
      ],
      DeliveryStatus::HardBounced,
      DeliveryStatus::Failed,
      DeliveryStatus::Suppressed,
      DeliveryStatus::PolicyRejected => [
        'label' => $this->t('Not delivered'),
        'failed' => TRUE,
      ],
      default => NULL,
    };
  }

}
