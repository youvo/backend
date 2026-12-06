<?php

namespace Drupal\lettermint_campaign\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Checks that a user has at most one subscription per topic.
 */
#[Constraint(
  id: 'LettermintUniqueSubscription',
  label: new TranslatableMarkup('Unique Lettermint subscription', [], ['context' => 'Validation']),
  type: ['entity:lettermint_subscription'],
)]
class UniqueSubscriptionConstraint extends SymfonyConstraint {

  /**
   * Message for a pair of user and topic that already has a subscription.
   */
  public string $message = 'The user already has a subscription to the topic %topic.';

}
