<?php

namespace Drupal\lettermint\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\LettermintRouteInterface;

/**
 * Defines the Lettermint route config entity.
 *
 * The ID is the slug of the route at Lettermint.
 */
#[ConfigEntityType(
  id: 'lettermint_route',
  label: new TranslatableMarkup('Lettermint route'),
  label_collection: new TranslatableMarkup('Lettermint routes'),
  label_singular: new TranslatableMarkup('Lettermint route'),
  label_plural: new TranslatableMarkup('Lettermint routes'),
  config_prefix: 'lettermint_route',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
  ],
  admin_permission: 'administer lettermint',
  config_export: [
    'id',
    'label',
    'route_type',
    'track_opens',
    'track_clicks',
    'default',
  ],
)]
class LettermintRoute extends ConfigEntityBase implements LettermintRouteInterface {

  /**
   * The slug of the route at Lettermint.
   */
  protected string $id;

  /**
   * The label.
   */
  protected string $label;

  /**
   * The route type.
   */
  protected string $route_type = self::ROUTE_TYPE_TRANSACTIONAL;

  /**
   * Whether opens are tracked.
   */
  protected bool $track_opens = FALSE;

  /**
   * Whether clicks are tracked.
   */
  protected bool $track_clicks = FALSE;

  /**
   * Whether this is the default route.
   */
  protected bool $default = FALSE;

  /**
   * Gets the route type.
   */
  public function getRouteType(): string {
    return $this->route_type;
  }

  /**
   * Checks whether the route is transactional.
   */
  public function isTransactional(): bool {
    return $this->route_type === static::ROUTE_TYPE_TRANSACTIONAL;
  }

  /**
   * Checks whether opens are tracked.
   */
  public function tracksOpens(): bool {
    return $this->track_opens;
  }

  /**
   * Checks whether clicks are tracked.
   */
  public function tracksClicks(): bool {
    return $this->track_clicks;
  }

  /**
   * Checks whether this is the default route.
   */
  public function isDefault(): bool {
    return $this->default;
  }

  /**
   * Loads the default route.
   *
   * @return static|null
   *   The transactional route flagged as default, or NULL if there is none.
   */
  public static function loadDefault(): ?static {
    $routes = \Drupal::entityTypeManager()
      ->getStorage('lettermint_route')
      ->loadByProperties([
        'route_type' => static::ROUTE_TYPE_TRANSACTIONAL,
        'default' => TRUE,
      ]);
    $route = reset($routes);
    return $route instanceof static ? $route : NULL;
  }

  /**
   * Makes sure that at most one transactional route is the default.
   */
  public function preSave(EntityStorageInterface $storage): void {
    parent::preSave($storage);
    if (!$this->default) {
      return;
    }
    if (!$this->isTransactional()) {
      throw new \LogicException('A broadcast route cannot be the default route.');
    }
    $others = $storage->loadByProperties([
      'route_type' => static::ROUTE_TYPE_TRANSACTIONAL,
      'default' => TRUE,
    ]);
    unset($others[$this->id()]);
    if ($others) {
      throw new \LogicException(sprintf('The route "%s" is already the default route.', reset($others)->id()));
    }
  }

}
