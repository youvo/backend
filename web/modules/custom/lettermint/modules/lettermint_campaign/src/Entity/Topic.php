<?php

namespace Drupal\lettermint_campaign\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint\Entity\LettermintRouteInterface;
use Drupal\lettermint_campaign\Form\TopicDeleteForm;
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
      'delete' => TopicDeleteForm::class,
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
   * The slug of the broadcast route.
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
   * Gets the slug of the broadcast route.
   */
  public function getRouteSlug(): string {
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
   * Checks whether any user has a subscription row for the topic.
   */
  public function hasSubscriptions(): bool {
    $count = \Drupal::entityTypeManager()
      ->getStorage('lettermint_subscription')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('topic', $this->id())
      ->range(0, 1)
      ->count()
      ->execute();
    return $count > 0;
  }

  /**
   * Checks whether any campaign references the topic.
   */
  public function hasCampaigns(): bool {
    $count = \Drupal::entityTypeManager()
      ->getStorage('lettermint_campaign')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('topic', $this->id())
      ->range(0, 1)
      ->count()
      ->execute();
    return $count > 0;
  }

  /**
   * Checks the ID and the route, and versions the consent text.
   *
   * A version never stands for two texts, so it never decreases and a changed
   * text always gets a higher one. A config import may bring a higher version
   * along, but not a lower one.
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
    if ($original instanceof TopicInterface) {
      $lowest_version = $original->getConsentVersion();
      if ($original->getConsentText() !== $this->consent_text) {
        $lowest_version++;
      }
      $this->consent_version = max($this->consent_version, $lowest_version);
    }
  }

  /**
   * Refuses to delete a topic that still has subscriptions or campaigns.
   *
   * The rows stay as proof of consent. A campaign is a record whose route
   * and sender come from the topic. Deleting the topic's route deletes the
   * topic as a dependent, so that is refused as well.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   *   When a topic has subscriptions or campaigns.
   */
  public static function preDelete(EntityStorageInterface $storage, array $entities): void {
    foreach ($entities as $topic) {
      if (!$topic instanceof TopicInterface) {
        continue;
      }
      if ($topic->hasSubscriptions()) {
        throw new EntityStorageException(sprintf('The topic "%s" has subscriptions and cannot be deleted.', $topic->id()));
      }
      if ($topic->hasCampaigns()) {
        throw new EntityStorageException(sprintf('The topic "%s" has campaigns and cannot be deleted.', $topic->id()));
      }
    }
    parent::preDelete($storage, $entities);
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
