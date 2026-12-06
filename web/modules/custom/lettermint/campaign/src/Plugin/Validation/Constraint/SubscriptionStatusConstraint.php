<?php

namespace Drupal\lettermint_campaign\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Checks a status write that did not come from the subscription manager.
 */
#[Constraint(
  id: 'LettermintSubscriptionStatus',
  label: new TranslatableMarkup('Lettermint subscription status', [], ['context' => 'Validation']),
  type: ['entity:lettermint_subscription'],
)]
class SubscriptionStatusConstraint extends SymfonyConstraint {

  /**
   * Message for a write without an existing user or topic.
   */
  public string $missingMessage = 'A subscription needs an existing user and topic.';

  /**
   * Message for a status only the subscription manager sets.
   */
  public string $statusMessage = 'The status can only be set to subscribed or unsubscribed.';

  /**
   * Message for a refused subscribe.
   */
  public string $refusedMessage = 'Subscribing to the topic %topic is not possible.';

}
