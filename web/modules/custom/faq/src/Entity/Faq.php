<?php

namespace Drupal\faq\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\ContentEntityDeleteForm;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\faq\FaqAccessControlHandler;
use Drupal\faq\FaqListBuilder;
use Drupal\faq\Form\FaqForm;

/**
 * Defines a frequently asked question for a specific audience.
 */
#[ContentEntityType(
  id: 'faq',
  label: new TranslatableMarkup('FAQ'),
  label_collection: new TranslatableMarkup('FAQs'),
  handlers: [
    'access' => FaqAccessControlHandler::class,
    'list_builder' => FaqListBuilder::class,
    'form' => [
      'add' => FaqForm::class,
      'edit' => FaqForm::class,
      'delete' => ContentEntityDeleteForm::class,
    ],
    'route_provider' => [
      'html' => AdminHtmlRouteProvider::class,
    ],
  ],
  base_table: 'faq',
  admin_permission: 'administer faq',
  entity_keys: [
    'id' => 'id',
    'label' => 'question',
    'uuid' => 'uuid',
  ],
  links: [
    'collection' => '/admin/content/faq',
    'add-form' => '/admin/content/faq/add',
    'edit-form' => '/admin/content/faq/{faq}/edit',
    'delete-form' => '/admin/content/faq/{faq}/delete',
  ],
)]
class Faq extends ContentEntityBase {

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['question'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Question'))
      ->setRequired(TRUE)
      ->setDisplayOptions('form', [
        'type' => 'string_textfield',
        'weight' => 0,
      ]);

    $fields['answer'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Answer'))
      ->setRequired(TRUE)
      ->setDisplayOptions('form', [
        'type' => 'string_textarea',
        'weight' => 1,
      ]);

    $fields['category'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Category'))
      ->setRequired(TRUE)
      ->setDisplayOptions('form', [
        'type' => 'string_textfield',
        'weight' => 2,
      ]);

    $fields['scope'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Scope'))
      ->setRequired(TRUE)
      ->setSetting('allowed_values', [
        'creative' => 'Creatives',
        'organization' => 'Organizations',
      ])
      ->setDisplayOptions('form', [
        'type' => 'options_select',
        'weight' => 3,
      ]);

    return $fields;
  }

}
