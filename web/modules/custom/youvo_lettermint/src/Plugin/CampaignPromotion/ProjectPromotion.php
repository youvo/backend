<?php

namespace Drupal\youvo_lettermint\Plugin\CampaignPromotion;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\NestedArray;
use Drupal\Component\Utility\Unicode;
use Drupal\Component\Utility\UrlHelper;
use Drupal\Component\Uuid\Uuid;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\file\FileInterface;
use Drupal\image\ImageStyleInterface;
use Drupal\lettermint_campaign\Attribute\CampaignPromotion;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Plugin\CampaignPromotion\CampaignPromotionBase;
use Drupal\lettermint_campaign\PromotionItem;
use Drupal\mailer_door\HubUrls;
use Drupal\organizations\Entity\Organization;
use Drupal\projects\ProjectInterface;
use Drupal\projects\ProjectState;
use Drupal\user\UserInterface;
use Drupal\user_types\Utility\Profile;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Promotes open projects to creatives, in the app.
 *
 * Creatives get the editorial picks first, then the open projects that share
 * the most skills with them, then the newest open projects while slots remain.
 * Staff and test send recipients without a user get the picks, then the
 * newest open projects.
 * Organizations and prospects get nothing.
 *
 * A project qualifies while it is open, active and not hidden. Selection runs
 * once per message, so the qualifying projects and their skills are kept in
 * the memory cache of the process, until a project changes or a few minutes
 * passed. The memory cache checks expiry against the request time, which
 * stands still in a long drush or cron process, so the entry carries the time
 * it was built and goes stale by that.
 */
#[CampaignPromotion(
  id: 'project',
  label: new TranslatableMarkup('Projects'),
)]
class ProjectPromotion extends CampaignPromotionBase implements ContainerFactoryPluginInterface {

  use StringTranslationTrait;

  /**
   * The memory cache ID of the qualifying projects.
   */
  const string CACHE_ID = 'youvo_lettermint.project_promotion.open_projects';

  /**
   * The seconds the qualifying projects are used from the memory cache.
   */
  const int CACHE_LIFETIME = 300;

  /**
   * The most characters of a project's description in the message.
   */
  const int DESCRIPTION_LENGTH = 120;

  /**
   * The image style of a project's image in the message.
   */
  const string IMAGE_STYLE = 'teaser';

  /**
   * The log type of an application.
   */
  const string LOG_APPLY = 'project_apply';

  /**
   * The form state key of the number of pick rows.
   */
  const string PICK_ROWS = 'youvo_lettermint_project_promotion_pick_rows';

  /**
   * The entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The links into the hub and the app.
   */
  protected HubUrls $hubUrls;

  /**
   * The memory cache of the process.
   */
  protected MemoryCacheInterface $memoryCache;

  /**
   * The time service.
   */
  protected TimeInterface $time;

  /**
   * Creates the plugin.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = new static($configuration, $plugin_id, $plugin_definition);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->hubUrls = $container->get('mailer_door.hub_urls');
    $instance->memoryCache = $container->get('cache.memory');
    $instance->time = $container->get('datetime.time');
    return $instance;
  }

  /**
   * Declares the editorial picks and the number of projects.
   *
   * @return array<string, mixed>
   *   The default configuration.
   */
  public function defaultConfiguration(): array {
    return [
      'picks' => [],
      'limit' => 3,
    ];
  }

  /**
   * Builds the form of the editorial picks and the number of projects.
   *
   * @param array<string, mixed> $form
   *   The subform.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the subform.
   *
   * @return array<string, mixed>
   *   The subform.
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {

    $picks = $this->entityTypeManager
      ->getStorage('project')
      ->loadMultiple($this->configuration['picks']);
    $picks = array_values($picks);
    $rows = $form_state->get(static::PICK_ROWS) ?? max(count($picks), 1);
    $form_state->set(static::PICK_ROWS, $rows);

    $form['selection'] = [
      '#type' => 'item',
      '#title' => $this->t('How the projects are chosen'),
      'intro' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Each recipient gets up to the number of projects set below, filled in this order. Staff and test send recipients without a user skip the skill matches; organizations get no projects.'),
      ],
      'steps' => [
        '#theme' => 'item_list',
        '#list_type' => 'ol',
        '#items' => [
          $this->t('Editorial picks: the projects chosen below, in their order. A pick is left out once it is no longer open, is archived or hidden.'),
          $this->t('Skill matches, for creatives only: the open projects that share the most skills with them, the newest first among equal matches.'),
          $this->t('The newest open projects fill the remaining slots.'),
        ],
      ],
    ];
    $form['picks'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Editorial picks'),
      '#description' => $this->t('Leave empty to choose the projects by skills and age only.'),
      '#tree' => TRUE,
      '#prefix' => '<div id="project-promotion-picks">',
      '#suffix' => '</div>',
    ];
    for ($delta = 0; $delta < $rows; $delta++) {
      $form['picks'][$delta] = [
        '#type' => 'entity_autocomplete',
        '#title' => $this->t('Pick @number', ['@number' => $delta + 1]),
        '#title_display' => 'invisible',
        '#target_type' => 'project',
        '#default_value' => $picks[$delta] ?? NULL,
      ];
    }
    $form['picks']['add_pick'] = [
      '#type' => 'submit',
      '#value' => $this->t('Add another pick'),
      '#name' => 'project_promotion_add_pick',
      '#submit' => [[static::class, 'addPick']],
      '#limit_validation_errors' => [],
      '#ajax' => [
        'callback' => [static::class, 'picksAjax'],
        'wrapper' => 'project-promotion-picks',
      ],
    ];
    $form['limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Number of projects'),
      '#description' => $this->t('The most projects a recipient gets, picks included.'),
      '#min' => 1,
      '#max' => 10,
      '#required' => TRUE,
      '#default_value' => $this->configuration['limit'],
    ];
    return $form;
  }

  /**
   * Adds a row for another pick and rebuilds the form.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function addPick(array &$form, FormStateInterface $form_state): void {
    $rows = $form_state->get(static::PICK_ROWS);
    $form_state->set(static::PICK_ROWS, $rows + 1);
    $form_state->setRebuild();
  }

  /**
   * Returns the rebuilt picks.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The fieldset of the picks.
   */
  public static function picksAjax(array $form, FormStateInterface $form_state): array {
    $button = $form_state->getTriggeringElement();
    $parents = array_slice($button['#array_parents'], 0, -1);
    return NestedArray::getValue($form, $parents);
  }

  /**
   * Stores the picks as a list of project IDs and the limit as a number.
   *
   * Empty rows are left out.
   *
   * @param array<string, mixed> $form
   *   The subform.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the subform.
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $picks = [];
    foreach ($form_state->getValue('picks') ?: [] as $delta => $project_id) {
      if (is_int($delta) && $project_id) {
        $picks[] = (int) $project_id;
      }
    }
    $this->configuration['picks'] = $picks;
    $this->configuration['limit'] = (int) $form_state->getValue('limit');
  }

  /**
   * Selects the picks, then the skill matches, then the newest projects.
   *
   * The skill matches are for creatives only. Organizations and prospects get
   * nothing; staff and a NULL recipient (a test send without a user) get the
   * picks, then the newest projects.
   */
  public function select(CampaignInterface $campaign, ?AccountInterface $recipient, array $settings): array {

    $settings += $this->defaultConfiguration();
    $project_skill_ids = $this->openProjectSkillIds();
    $skill_ids = NULL;
    if ($recipient !== NULL) {
      $user = $this->entityTypeManager
        ->getStorage('user')
        ->load($recipient->id());
      if (!$user instanceof UserInterface || Profile::isOrganization($user)) {
        return [];
      }
      // Staff are Creative objects too, but without the role creative.
      if (Profile::isCreative($user) && $user->hasRole('creative')) {
        $skill_ids = [];
        foreach ($user->get('field_skills')->getValue() as $value) {
          $skill_ids[] = (int) $value['target_id'];
        }
      }
    }

    $reasons = [];
    foreach ($settings['picks'] as $pick_id) {
      if (isset($project_skill_ids[(int) $pick_id])) {
        $reasons[(int) $pick_id] ??= 'editorial';
      }
    }
    if ($skill_ids !== NULL) {
      foreach ($this->rankBySkills($project_skill_ids, $skill_ids) as $project_id) {
        $reasons[$project_id] ??= 'skill_match';
      }
    }
    foreach (array_keys($project_skill_ids) as $project_id) {
      $reasons[$project_id] ??= 'newest';
    }
    $reasons = array_slice($reasons, 0, (int) $settings['limit'], TRUE);

    $projects = $this->entityTypeManager
      ->getStorage('project')
      ->loadMultiple(array_keys($reasons));
    $items = [];
    foreach ($reasons as $project_id => $reason) {
      if (isset($projects[$project_id])) {
        $items[] = new PromotionItem($projects[$project_id], $reason);
      }
    }
    return $items;
  }

  /**
   * Gets the URL of a project in the app.
   */
  public function url(EntityInterface $entity): string {
    return $this->hubUrls->appBase() . '/projects/' . $entity->uuid();
  }

  /**
   * Gets the organization, the summary and the image of a project.
   *
   * The description is the summary of the project, else its shortened body.
   *
   * @return array{subtitle: string|null, description: string|null, image_url: string|null}
   *   The organization's name, the description and the image URL, each NULL
   *   when there is none.
   */
  public function teaser(EntityInterface $entity): array {

    $teaser = [
      'subtitle' => NULL,
      'description' => NULL,
      'image_url' => NULL,
    ];
    if (!$entity instanceof ProjectInterface) {
      return $teaser;
    }

    $owner = $entity->get('uid')->entity;
    if ($owner instanceof Organization) {
      $teaser['subtitle'] = $owner->getName();
    }

    $body = $entity->get('body');
    $text = $body->summary ?: $body->value;
    $text = Html::decodeEntities(strip_tags((string) $text));
    $text = trim(preg_replace('/\s+/', ' ', $text));
    if ($text !== '') {
      $teaser['description'] = Unicode::truncate($text, static::DESCRIPTION_LENGTH, TRUE, TRUE);
    }

    $file = $entity->get('field_image')->entity;
    $style = $this->entityTypeManager
      ->getStorage('image_style')
      ->load(static::IMAGE_STYLE);
    if ($file instanceof FileInterface && $style instanceof ImageStyleInterface) {
      $teaser['image_url'] = $style->buildUrl($file->getFileUri());
    }
    return $teaser;
  }

  /**
   * Finds the project of an app URL; the query string is ignored.
   *
   * Any project resolves, also one that no longer qualifies: the click was
   * on a link to it.
   */
  public function resolve(string $url): ?EntityInterface {

    $path = UrlHelper::parse($url)['path'];
    $prefix = $this->hubUrls->appBase() . '/projects/';
    if (!str_starts_with($path, $prefix)) {
      return NULL;
    }
    $uuid = substr($path, strlen($prefix));
    if (!Uuid::isValid($uuid)) {
      return NULL;
    }

    $projects = $this->entityTypeManager
      ->getStorage('project')
      ->loadByProperties(['uuid' => $uuid]);
    $project = reset($projects);
    return $project instanceof ProjectInterface ? $project : NULL;
  }

  /**
   * Counts the applications to a project in the period.
   *
   * Archived logs don't count, as in the stats: a reset of the project
   * archives the logs of its earlier round.
   */
  public function outcomes(EntityInterface $entity, int $from, int $to): int {
    return (int) $this->entityTypeManager
      ->getStorage('log')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', static::LOG_APPLY)
      ->condition('project', $entity->id())
      ->condition('status', 1)
      ->condition('created', $from, '>=')
      ->condition('created', $to, '<')
      ->count()
      ->execute();
  }

  /* Selection. */

  /**
   * Gets the skill IDs of the qualifying projects, newest first.
   *
   * The list is cached with its build time and rebuilt once it is older than
   * the cache lifetime.
   *
   * @return array<int, int[]>
   *   The skill IDs, keyed by project ID.
   */
  protected function openProjectSkillIds(): array {

    $cached = $this->memoryCache->get(static::CACHE_ID);
    $now = $this->time->getCurrentTime();
    if ($cached !== FALSE) {
      $age = $now - $cached->data['built'];
      if ($age < static::CACHE_LIFETIME) {
        return $cached->data['projects'];
      }
    }

    $storage = $this->entityTypeManager->getStorage('project');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('field_lifecycle', ProjectState::Open->value)
      ->condition('status', 1)
      ->condition('hidden', 0)
      ->sort('created', 'DESC')
      ->sort('id', 'DESC')
      ->execute();
    $projects = $storage->loadMultiple($ids);

    $project_skill_ids = [];
    foreach ($ids as $id) {
      $project_skill_ids[(int) $id] = [];
      foreach ($projects[$id]->get('field_skills')->getValue() as $value) {
        $project_skill_ids[(int) $id][] = (int) $value['target_id'];
      }
    }

    $data = ['built' => $now, 'projects' => $project_skill_ids];
    $this->memoryCache
      ->set(static::CACHE_ID, $data, Cache::PERMANENT, ['project_list']);
    return $project_skill_ids;
  }

  /**
   * Ranks the projects that share skills by their number, then newest first.
   *
   * @param array<int, int[]> $project_skill_ids
   *   The skill IDs of the qualifying projects, newest first.
   * @param int[] $skill_ids
   *   The skill IDs of the recipient.
   *
   * @return int[]
   *   The IDs of the projects with at least one shared skill.
   */
  protected function rankBySkills(array $project_skill_ids, array $skill_ids): array {

    $shared_counts = [];
    foreach ($project_skill_ids as $project_id => $skill_ids_of_project) {
      $shared_count = count(array_intersect($skill_ids_of_project, $skill_ids));
      if ($shared_count > 0) {
        $shared_counts[$project_id] = $shared_count;
      }
    }

    // The sort is stable, so equal counts stay newest first.
    uasort($shared_counts, static fn (int $a, int $b) => $b <=> $a);
    return array_keys($shared_counts);
  }

}
