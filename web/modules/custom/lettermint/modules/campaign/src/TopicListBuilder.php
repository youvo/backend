<?php

namespace Drupal\lettermint_campaign;

use Drupal\Component\Utility\Html;
use Drupal\Core\Config\Entity\ConfigEntityListBuilder;
use Drupal\Core\Entity\EntityInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;

/**
 * Lists the topics.
 */
class TopicListBuilder extends ConfigEntityListBuilder {

  /**
   * Builds the header of the topic table.
   */
  public function buildHeader(): array {
    $header['label'] = $this->t('Topic');
    $header['route'] = $this->t('Route');
    $header['consent'] = $this->t('Consent');
    return $header + parent::buildHeader();
  }

  /**
   * Builds the row of a topic.
   */
  public function buildRow(EntityInterface $entity): array {

    if (!$entity instanceof TopicInterface) {
      return parent::buildRow($entity);
    }

    // The label with the description under it, as on the preference page.
    $row['label']['data'] = [
      'label' => [
        '#markup' => '<strong>' . Html::escape((string) $entity->label()) . '</strong>',
      ],
      'description' => [
        '#markup' => '<p>' . Html::escape($entity->getDescription()) . '</p>',
      ],
    ];
    $row['route']['data'] = [
      '#markup' => '<code>' . Html::escape($entity->getRouteSlug()) . '</code>',
    ];
    $version = $this->t('Version @version', [
      '@version' => $entity->getConsentVersion(),
    ]);
    $double_opt_in = $entity->needsDoubleOptIn()
      ? '<span class="gin-status gin-status--success">' . $this->t('Double opt-in') . '</span> '
      : '';
    $row['consent']['data'] = ['#markup' => $double_opt_in . $version];
    return $row + parent::buildRow($entity);
  }

}
