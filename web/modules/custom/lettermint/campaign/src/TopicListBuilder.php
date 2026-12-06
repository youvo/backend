<?php

namespace Drupal\lettermint_campaign;

use Drupal\Core\Config\Entity\ConfigEntityListBuilder;
use Drupal\Core\Entity\EntityInterface;

/**
 * Lists the topics.
 */
class TopicListBuilder extends ConfigEntityListBuilder {

  /**
   * {@inheritdoc}
   */
  public function buildHeader(): array {
    $header['label'] = $this->t('Topic');
    $header['route'] = $this->t('Route');
    $header['double_opt_in'] = $this->t('Double opt-in');
    $header['consent_version'] = $this->t('Consent version');
    return $header + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity): array {
    /** @var \Drupal\lettermint_campaign\Entity\TopicInterface $entity */
    $row['label'] = $entity->label();
    $row['route'] = $entity->getRouteId();
    $row['double_opt_in'] = $entity->needsDoubleOptIn() ? $this->t('Yes') : $this->t('No');
    $row['consent_version'] = $entity->getConsentVersion();
    return $row + parent::buildRow($entity);
  }

}
