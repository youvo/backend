<?php

namespace Drupal\faq;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\faq\Entity\Faq;

/**
 * Lists FAQs for configurators.
 */
class FaqListBuilder extends EntityListBuilder {

  /**
   * {@inheritdoc}
   */
  public function buildHeader(): array {
    $header['question'] = $this->t('Question');
    $header['category'] = $this->t('Category');
    $header['scope'] = $this->t('Scope');
    return $header + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity): array {
    assert($entity instanceof Faq);
    $row['question'] = $entity->toLink(NULL, 'edit-form');
    $row['category']['data'] = ['#plain_text' => $entity->get('category')->value];
    $scope = $entity->get('scope');
    $row['scope'] = $scope->getSetting('allowed_values')[$scope->value];
    return $row + parent::buildRow($entity);
  }

}
