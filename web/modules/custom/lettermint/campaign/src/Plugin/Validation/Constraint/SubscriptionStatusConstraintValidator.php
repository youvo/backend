<?php

namespace Drupal\lettermint_campaign\Plugin\Validation\Constraint;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Service\SubscriptionManager;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates a status write that did not come from the subscription manager.
 *
 * Such a write is routed through the manager before the save. This refuses
 * beforehand what the manager would refuse, so that JSON:API answers with a
 * 422 instead of failing in the save: a write without an existing user or
 * topic, a status other than "subscribed" or "unsubscribed", and a
 * subscribe that SubscriptionManager::canSubscribe() refuses. "subscribed"
 * on a pending row is left alone, as the manager keeps it pending.
 */
class SubscriptionStatusConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  public function __construct(
    protected AccountInterface $currentUser,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected SubscriptionManager $subscriptionManager,
  ) {}

  /**
   * Creates the validator.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('current_user'),
      $container->get('entity_type.manager'),
      $container->get('lettermint_campaign.subscription_manager'),
    );
  }

  /**
   * Adds a violation to a status write the manager would refuse.
   */
  public function validate(mixed $value, Constraint $constraint): void {

    if (!$value instanceof SubscriptionInterface || $value->isSavedByManager()) {
      return;
    }
    if (!$constraint instanceof SubscriptionStatusConstraint) {
      return;
    }

    // Only a changed status is routed, and "subscribed" on a pending row
    // keeps it pending.
    $original = NULL;
    if (!$value->isNew()) {
      $original = $this->entityTypeManager
        ->getStorage('lettermint_subscription')
        ->loadUnchanged($value->id());
    }
    $status = $value->getStatus();
    if ($original instanceof SubscriptionInterface && $original->getStatus() === $status) {
      return;
    }
    $was_pending = $original instanceof SubscriptionInterface
      && $original->getStatus() === SubscriptionInterface::STATUS_PENDING;
    if ($was_pending && $status === SubscriptionInterface::STATUS_SUBSCRIBED) {
      return;
    }

    // Without its user or topic, a write can't go through the manager.
    $topic = $value->getTopic();
    $account = $value->get('user')->entity;
    if (!$topic instanceof TopicInterface || !$account instanceof UserInterface) {
      $this->context->addViolation($constraint->missingMessage);
      return;
    }

    if ($status === SubscriptionInterface::STATUS_UNSUBSCRIBED) {
      return;
    }
    if ($status !== SubscriptionInterface::STATUS_SUBSCRIBED && $status !== '') {
      $this->context
        ->buildViolation($constraint->statusMessage)
        ->atPath('status')
        ->addViolation();
      return;
    }

    $is_staff = $this->currentUser
      ->hasPermission('administer lettermint subscriptions');
    $source = $is_staff
      ? SubscriptionInterface::SOURCE_STAFF
      : SubscriptionInterface::SOURCE_API;
    $can_subscribe = $this->subscriptionManager
      ->canSubscribe($account, $topic, $source);
    if (!$can_subscribe) {
      $arguments = ['%topic' => $topic->label()];
      $this->context
        ->buildViolation($constraint->refusedMessage, $arguments)
        ->atPath('status')
        ->addViolation();
    }
  }

}
