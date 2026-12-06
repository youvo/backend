<?php

namespace Drupal\lettermint_campaign;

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
    $header['double_opt_in'] = $this->t('Double opt-in');
    $header['consent_version'] = $this->t('Consent version');
    return $header + parent::buildHeader();
  }

  /**
   * Builds the row of a topic.
   */
  public function buildRow(EntityInterface $entity): array {

    if (!$entity instanceof TopicInterface) {
      return parent::buildRow($entity);
    }

    $row['label'] = $entity->label();
    $row['route'] = $entity->getRouteId();
    $row['double_opt_in'] = $entity->needsDoubleOptIn() ? $this->t('Yes') : $this->t('No');
    $row['consent_version'] = $entity->getConsentVersion();
    return $row + parent::buildRow($entity);
  }

}
