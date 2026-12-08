<?php

namespace Drupal\lettermint_checks\Plugin\BroadcastBuilder;

use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_broadcast\Attribute\BroadcastBuilder;
use Drupal\lettermint_broadcast\BroadcastContent;
use Drupal\lettermint_broadcast\Plugin\BroadcastBuilder\BroadcastBuilderInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Mime\Address;

/**
 * Renders the mail of a broadcast check message.
 *
 * A broadcast route has no sender, so the mail comes from the site's name and
 * mail: the domain of the site mail must be verified at Lettermint.
 *
 * The body holds one link to the front page for the click check. The worker
 * builds at cron, so under drush the link's host comes from drush's URI.
 */
#[BroadcastBuilder(
  id: self::ID,
  label: new TranslatableMarkup('Lettermint check'),
)]
class CheckBuilder extends PluginBase implements BroadcastBuilderInterface, ContainerFactoryPluginInterface {

  /**
   * The plugin ID.
   */
  const string ID = 'lettermint_checks';

  /**
   * Constructs the builder.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory, for the site's name and mail.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected ConfigFactoryInterface $configFactory,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * Creates the builder.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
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
      $container->get('config.factory'),
    );
  }

  /**
   * Builds the check mail from the site, with one link to the front page.
   */
  public function build(LettermintMessageInterface $message): BroadcastContent {

    $site = $this->configFactory->get('system.site');
    $site_name = (string) $site->get('name');
    $from = new Address((string) $site->get('mail'), $site_name);
    $url = Url::fromRoute('<front>', [], ['absolute' => TRUE])->toString();

    $intro = 'This mail checks that Lettermint broadcasts of '
      . $site_name . ' arrive and report back.';
    $html = '<p>' . Html::escape($intro) . '</p>'
      . '<p><a href="' . Html::escape($url) . '">'
      . Html::escape($site_name) . '</a></p>';
    return new BroadcastContent(
      from: $from->toString(),
      subject: '[Check] Lettermint broadcast check',
      html: $html,
      text: $intro . "\n\n" . $url,
    );
  }

}
