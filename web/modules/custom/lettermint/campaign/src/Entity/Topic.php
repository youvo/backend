<?php

namespace Drupal\lettermint_campaign\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\Entity\EntityDeleteForm;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint\Entity\LettermintRouteInterface;
use Drupal\lettermint_campaign\Form\TopicForm;
use Drupal\lettermint_campaign\TopicAccessControlHandler;
use Drupal\lettermint_campaign\TopicListBuilder;
use Symfony\Component\Mime\Address;

/**
 * Defines the topic config entity.
 *
 * People subscribe to topics, and a campaign is sent to the subscribers of
 * one topic.
 */
#[ConfigEntityType(
  id: 'lettermint_topic',
  label: new TranslatableMarkup('Lettermint topic'),
  label_collection: new TranslatableMarkup('Lettermint topics'),
  label_singular: new TranslatableMarkup('Lettermint topic'),
  label_plural: new TranslatableMarkup('Lettermint topics'),
  config_prefix: 'topic',
  entity_keys: [
    'id' => 'id',
    'label' => 'label',
    'weight' => 'weight',
  ],
  handlers: [
    'list_builder' => TopicListBuilder::class,
    'form' => [
      'add' => TopicForm::class,
      'edit' => TopicForm::class,
      'delete' => EntityDeleteForm::class,
    ],
    'access' => TopicAccessControlHandler::class,
    'route_provider' => [
      'html' => AdminHtmlRouteProvider::class,
    ],
  ],
  links: [
    'collection' => '/admin/config/services/lettermint/topics',
    'add-form' => '/admin/config/services/lettermint/topics/add',
    'edit-form' => '/admin/config/services/lettermint/topics/{lettermint_topic}',
    'delete-form' => '/admin/config/services/lettermint/topics/{lettermint_topic}/delete',
  ],
  admin_permission: 'administer lettermint topics',
  config_export: [
    'id',
    'label',
    'description',
    'route',
    'from_name',
    'from_address',
    'double_opt_in',
    'consent_text',
    'consent_version',
    'weight',
  ],
)]
class Topic extends ConfigEntityBase implements TopicInterface {

  /**
   * The ID, which is also the value of the "topic" tag.
   */
  protected string $id;

  /**
   * The label.
   */
  protected string $label;

  /**
   * The description.
   */
  protected string $description = '';

  /**
   * The ID of the broadcast route.
   */
  protected string $route = '';

  /**
   * The name of the sender.
   */
  protected string $from_name = '';

  /**
   * The address of the sender.
   */
  protected string $from_address = '';

  /**
   * Whether a subscription has to be confirmed by mail.
   */
  protected bool $double_opt_in = TRUE;

  /**
   * The consent text.
   */
  protected string $consent_text = '';

  /**
   * The version of the consent text.
   */
  protected int $consent_version = 1;

  /**
   * The weight.
   */
  protected int $weight = 0;

  /**
   * Gets the description.
   */
  public function getDescription(): string {
    return $this->description;
  }

  /**
   * Gets the ID of the broadcast route.
   */
  public function getRouteId(): string {
    return $this->route;
  }

  /**
   * Gets the name of the sender.
   */
  public function getFromName(): string {
    return $this->from_name;
  }

  /**
   * Gets the address of the sender.
   */
  public function getFromAddress(): string {
    return $this->from_address;
  }

  /**
   * Gets the sender as "Name <address>", quoted for a mail header.
   */
  public function getFrom(): string {
    $address = new Address($this->from_address, $this->from_name);
    return $address->toString();
  }

  /**
   * Checks whether a subscription has to be confirmed by mail.
   */
  public function needsDoubleOptIn(): bool {
    return $this->double_opt_in;
  }

  /**
   * Gets the consent text.
   */
  public function getConsentText(): string {
    return $this->consent_text;
  }

  /**
   * Gets the version of the consent text.
   */
  public function getConsentVersion(): int {
    return $this->consent_version;
  }

  /**
   * Gets the weight.
   */
  public function getWeight(): int {
    return $this->weight;
  }

  /**
   * Checks the ID and the route, and versions the consent text.
   */
  public function preSave(EntityStorageInterface $storage): void {
    parent::preSave($storage);
    if (!preg_match(static::ID_PATTERN, $this->id())) {
      throw new \InvalidArgumentException('The ID of a topic has to match ' . static::ID_PATTERN . '.');
    }
    $route = LettermintRoute::load($this->route);
    if (!$route || $route->getRouteType() !== LettermintRouteInterface::ROUTE_TYPE_BROADCAST) {
      throw new \InvalidArgumentException(sprintf('The route "%s" of the topic "%s" is not a broadcast route.', $this->route, $this->id()));
    }
    $original = $this->getOriginal();
    if (!$this->isNew() && $original && $original->getConsentText() !== $this->consent_text) {
      $this->consent_version = $original->getConsentVersion() + 1;
    }
  }

  /**
   * Adds the route as a dependency.
   */
  public function calculateDependencies(): static {
    parent::calculateDependencies();
    $route = LettermintRoute::load($this->route);
    if ($route) {
      $this->addDependency('config', $route->getConfigDependencyName());
    }
    return $this;
  }

}
