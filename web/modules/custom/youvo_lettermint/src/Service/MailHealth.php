<?php

namespace Drupal\youvo_lettermint\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\DeliveryStatus;
use Drupal\lettermint\Service\SuppressionMirror;

/**
 * Tells whether mails to an address are known not to arrive.
 */
class MailHealth {

  use StringTranslationTrait;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected SuppressionMirror $suppressionMirror,
  ) {}

  /**
   * Describes why mails to an address do not arrive.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   The problem, or NULL when no problem is known.
   */
  public function problem(string $email): ?TranslatableMarkup {

    $suppressions = $this->suppressionMirror->forEmail($email);
    if ($suppressions !== []) {
      return $this->t('Lettermint does not deliver mails to this address (@reason).', [
        '@reason' => reset($suppressions)->getReason(),
      ]);
    }

    $storage = $this->entityTypeManager->getStorage('lettermint_message');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('email', $email)
      ->exists('delivery_status')
      ->sort('created', 'DESC')
      ->sort('id', 'DESC')
      ->range(0, 1)
      ->execute();
    if ($ids === []) {
      return NULL;
    }

    /** @var \Drupal\lettermint\Entity\LettermintMessageInterface $last_message */
    $last_message = $storage->load(reset($ids));
    $status = $last_message->getDeliveryStatus();
    if ($status === DeliveryStatus::HardBounced->value) {
      return $this->t('The last mail to this address did not arrive.');
    }

    return NULL;
  }

}
