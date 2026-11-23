<?php

namespace Drupal\youvo_lettermint\Hook;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\correspondence\CorrespondenceInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;

/**
 * Hook implementations that show the delivery status in the timeline.
 */
class CorrespondenceHooks {

  use StringTranslationTrait;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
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

    $messages = $this->entityTypeManager
      ->getStorage('lettermint_message')
      ->loadByProperties(['uuid' => $entry->uuid()]);
    $message = reset($messages);
    if (!$message instanceof LettermintMessageInterface) {
      return;
    }

    // A later status change shows without a manual cache clear.
    $variables['#cache']['tags'] = Cache::mergeTags($variables['#cache']['tags'] ?? [], $message->getCacheTags());
    $variables['delivery'] = match ($message->getDeliveryStatus()) {
      'delivered' => ['label' => $this->t('Delivered'), 'failed' => FALSE],
      'soft_bounced' => ['label' => $this->t('Delivery delayed'), 'failed' => FALSE],
      'hard_bounced', 'failed', 'suppressed', 'policy_rejected' => [
        'label' => $this->t('Not delivered'),
        'failed' => TRUE,
      ],
      default => NULL,
    };
  }

}
