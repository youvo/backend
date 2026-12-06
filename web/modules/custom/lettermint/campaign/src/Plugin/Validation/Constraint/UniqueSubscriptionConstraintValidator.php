<?php

namespace Drupal\lettermint_campaign\Plugin\Validation\Constraint;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates that a user has at most one subscription per topic.
 */
class UniqueSubscriptionConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Creates the validator.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
    );
  }

  /**
   * Adds a violation when another subscription has the same user and topic.
   */
  public function validate(mixed $value, Constraint $constraint): void {

    if (!$value instanceof SubscriptionInterface) {
      return;
    }
    if (!$constraint instanceof UniqueSubscriptionConstraint) {
      return;
    }
    if ($value->get('user')->isEmpty() || $value->get('topic')->isEmpty()) {
      return;
    }

    $query = $this->entityTypeManager
      ->getStorage('lettermint_subscription')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('user', $value->getUserId())
      ->condition('topic', $value->getTopicId());
    if (!$value->isNew()) {
      $query->condition('id', $value->id(), '<>');
    }
    if ($query->count()->execute() > 0) {
      $parameters = ['%topic' => $value->getTopicId()];
      $this->context->addViolation($constraint->message, $parameters);
    }
  }

}
