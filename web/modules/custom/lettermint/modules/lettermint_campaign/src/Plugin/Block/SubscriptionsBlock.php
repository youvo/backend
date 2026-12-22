<?php

namespace Drupal\lettermint_campaign\Plugin\Block;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Form\PreferencesForm;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lets the logged-in user choose the topics they receive.
 *
 * Hidden on the preference page, which has the same form for the user of its
 * link: two forms with one ID on a page would both handle the submission.
 */
#[Block(
  id: 'lettermint_campaign_subscriptions',
  admin_label: new TranslatableMarkup('Lettermint subscriptions'),
  category: new TranslatableMarkup('Lettermint'),
)]
class SubscriptionsBlock extends BlockBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs the block.
   *
   * @param array<string, mixed> $configuration
   *   The block configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Form\FormBuilderInterface $formBuilder
   *   The form builder.
   * @param \Drupal\Core\Routing\RouteMatchInterface $routeMatch
   *   The current route match.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected AccountInterface $currentUser,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FormBuilderInterface $formBuilder,
    protected RouteMatchInterface $routeMatch,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * Creates the block.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The block configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('current_user'),
      $container->get('entity_type.manager'),
      $container->get('form_builder'),
      $container->get('current_route_match'),
    );
  }

  /**
   * Builds the preferences form of the current user.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function build(): array {

    $user_id = $this->currentUser->id();
    $user = $this->entityTypeManager->getStorage('user')->load($user_id);
    if (!$user instanceof UserInterface) {
      return [];
    }

    $source = SubscriptionInterface::SOURCE_PROFILE;
    return $this->formBuilder->getForm(PreferencesForm::class, $user, $source);
  }

  /**
   * Varies the block by user.
   *
   * @return string[]
   *   The cache contexts.
   */
  public function getCacheContexts(): array {
    return Cache::mergeContexts(parent::getCacheContexts(), ['user']);
  }

  /**
   * Allows the block for logged-in users, except on the preference page.
   */
  protected function blockAccess(AccountInterface $account): AccessResultInterface {
    $route_name = $this->routeMatch->getRouteName();
    $on_preference_page = $route_name === 'lettermint_campaign.preferences';
    return AccessResult::allowedIf($account->isAuthenticated() && !$on_preference_page)
      ->addCacheContexts(['user.roles:authenticated', 'route.name']);
  }

}
