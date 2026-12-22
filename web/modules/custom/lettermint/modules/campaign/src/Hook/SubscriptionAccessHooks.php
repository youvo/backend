<?php

namespace Drupal\lettermint_campaign\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\jsonapi\JsonApiFilter;

/**
 * Hook implementations that limit lists of subscriptions to the own ones.
 *
 * Entity access already guards each subscription. Without these, a JSON:API
 * collection would page through every user's rows and list the others as
 * omitted, and a filter would find nothing at all.
 */
class SubscriptionAccessHooks {

  public function __construct(
    protected AccountInterface $currentUser,
    protected RendererInterface $renderer,
  ) {}

  /**
   * Implements hook_query_TAG_alter() for "lettermint_subscription_access".
   *
   * Limits entity queries with access checks to the account's own rows,
   * unless it administers subscriptions. Code that works on every row, such
   * as the subscription manager or cron, queries with access checks off.
   * Bubbles the "user" cache context like node access does.
   */
  #[Hook('query_lettermint_subscription_access_alter')]
  public function queryLettermintSubscriptionAccessAlter(SelectInterface $query): void {

    $account = $query->getMetaData('account') ?? $this->currentUser;
    if ($account->hasPermission('administer lettermint subscriptions')) {
      return;
    }

    // A join limits the rows also when the query ORs its conditions. Views
    // and entity queries give the base table different aliases, and a query
    // of all revisions starts from the revision table.
    $subscription_tables = [
      'lettermint_subscription',
      'lettermint_subscription_revision',
    ];
    $base_alias = NULL;
    foreach ($query->getTables() as $alias => $table) {
      if (in_array($table['table'], $subscription_tables, TRUE)) {
        $base_alias = $alias;
        break;
      }
    }
    if ($base_alias === NULL) {
      throw new \LogicException('A query tagged for subscription access has no subscription table.');
    }
    $query->innerJoin(
      'lettermint_subscription',
      'lettermint_subscription_own',
      "lettermint_subscription_own.id = $base_alias.id AND lettermint_subscription_own.user = :lettermint_subscription_uid",
      [':lettermint_subscription_uid' => (int) $account->id()],
    );

    // The result now varies by user, also when it is empty and no entity
    // access result says so. Bubble that to a response being rendered.
    if ($this->renderer->hasRenderContext()) {
      $build = ['#cache' => ['contexts' => ['user']]];
      $this->renderer->render($build);
    }
  }

  /**
   * Implements hook_jsonapi_ENTITY_TYPE_filter_access().
   *
   * Lets authenticated users filter among their own subscriptions. Core lets
   * the holders of the admin permission filter among all.
   */
  #[Hook('jsonapi_lettermint_subscription_filter_access')]
  public function jsonapiLettermintSubscriptionFilterAccess(EntityTypeInterface $entity_type, AccountInterface $account): array {
    return [
      JsonApiFilter::AMONG_OWN => AccessResult::allowedIf($account->isAuthenticated())
        ->addCacheContexts(['user.roles:authenticated']),
    ];
  }

}
