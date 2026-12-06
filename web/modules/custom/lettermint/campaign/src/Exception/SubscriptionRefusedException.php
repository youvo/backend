<?php

namespace Drupal\lettermint_campaign\Exception;

/**
 * Thrown when a user may not subscribe to a topic.
 *
 * The topic's "subscribe" access forbids it, or the user complained about
 * spam and only staff may subscribe them again. SubscriptionManager's
 * subscribe() throws it. A refused save of a subscription, routed through
 * the manager in the presave hook, reaches the caller of save() wrapped in
 * an \Drupal\Core\Entity\EntityStorageException; JSON:API refuses such a
 * write before the save, with a validation error.
 */
class SubscriptionRefusedException extends \RuntimeException {}
