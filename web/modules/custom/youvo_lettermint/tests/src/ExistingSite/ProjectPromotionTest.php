<?php

namespace Drupal\Tests\youvo_lettermint\ExistingSite;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\creatives\Entity\Creative;
use Drupal\file\Entity\File;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint_broadcast\BroadcastContent;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\logbook\Entity\Log;
use Drupal\projects\ProjectInterface;
use Drupal\projects\ProjectState;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\TermInterface;
use Drupal\Tests\lettermint_campaign\Traits\CampaignTestTrait;
use Drupal\Tests\projects\ExistingSite\Resource\ProjectResourceTestBase;
use Drupal\user\UserInterface;
use Drupal\youvo_lettermint\Plugin\CampaignPromotion\ProjectPromotion;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the promotion of open projects to creatives.
 *
 * The base class removes the mailer, logbook and organizations listeners of
 * project events, so creating open projects sends no mail and writes no log.
 * The site holds open dummy projects: the tests use their own skills, and
 * their projects are the newest, so only the own projects can match.
 */
#[Group('youvo_lettermint')]
class ProjectPromotionTest extends ProjectResourceTestBase {

  use CampaignTestTrait;
  use StringTranslationTrait;

  /**
   * Deletes the topics after their campaigns.
   */
  protected function tearDown(): void {
    $this->deleteCampaignTopics();
    parent::tearDown();
  }

  /**
   * Creatives get the picks first, then their skill matches by rank.
   */
  public function testCreativeSelection(): void {

    [$design, $writing, $photo] = $this->createSkills(3);
    $created = time();
    $one_shared = $this->createOpenProject([$design], $created + 300);
    $two_shared = $this->createOpenProject([$design, $writing], $created + 100);
    $older_one_shared = $this->createOpenProject([$writing], $created + 200);
    $unrelated = $this->createOpenProject([$photo], $created + 400);
    $pick = $this->createOpenProject([], $created + 50);
    $creative = $this->createSkilledCreative([$design, $writing]);

    // Ranked by shared skills, then newest first; unrelated projects only
    // come after them, as the newest.
    $items = $this->select($creative, ['limit' => 10]);
    $this->assertItems([
      [$two_shared, 'skill_match'],
      [$one_shared, 'skill_match'],
      [$older_one_shared, 'skill_match'],
      [$unrelated, 'newest'],
    ], array_slice($items, 0, 4));

    // Picks first, in their order and without duplicates, up to the limit.
    $settings = [
      'picks' => [(int) $pick->id(), (int) $one_shared->id()],
      'limit' => 3,
    ];
    $this->assertItems([
      [$pick, 'editorial'],
      [$one_shared, 'editorial'],
      [$two_shared, 'skill_match'],
    ], $this->select($creative, $settings));
  }

  /**
   * Archived, hidden and not open projects are left out, also as picks.
   */
  public function testQualification(): void {

    [$skill] = $this->createSkills(1);
    $open = $this->createOpenProject([$skill], time() + 100);
    $archived = $this->createOpenProject([$skill], time() + 200);
    $archived->setArchived()->save();
    $hidden = $this->createOpenProject([$skill], time() + 300);
    $hidden->setHidden()->save();
    $ongoing = $this->createProject(ProjectState::Ongoing);
    $ongoing->set('field_skills', [$skill->id()])->save();
    $creative = $this->createSkilledCreative([$skill]);

    $settings = [
      'picks' => [
        (int) $archived->id(),
        (int) $hidden->id(),
        (int) $ongoing->id(),
      ],
      'limit' => 10,
    ];
    $items = $this->select($creative, $settings);
    $this->assertItems([[$open, 'skill_match']], array_slice($items, 0, 1));
    $excluded_ids = [$archived->id(), $hidden->id(), $ongoing->id()];
    foreach ($items as $item) {
      $this->assertNotContains($item->entity->id(), $excluded_ids);
    }
  }

  /**
   * A test address gets the picks, then the newest open projects.
   */
  public function testTestAddressSelection(): void {

    $pick = $this->createOpenProject([], time() - 100);
    $newest = $this->createOpenProject([], time() + 2000);
    $second_newest = $this->createOpenProject([], time() + 1000);

    $settings = ['picks' => [(int) $pick->id()], 'limit' => 3];
    $this->assertItems([
      [$pick, 'editorial'],
      [$newest, 'newest'],
      [$second_newest, 'newest'],
    ], $this->select(NULL, $settings));
  }

  /**
   * Organizations and prospects get nothing, not even the picks.
   */
  public function testOrganizationsGetNothing(): void {

    $pick = $this->createOpenProject([], time() + 100);
    $settings = ['picks' => [(int) $pick->id()], 'limit' => 3];

    $this->assertSame([], $this->select($this->createOrganization(), $settings));
    $prospect = $this->createOrganization();
    $prospect->removeRole('organization');
    $prospect->addRole('prospect');
    $prospect->save();
    $this->assertSame([], $this->select($prospect, $settings));
  }

  /**
   * Staff get the picks, then the newest projects, whatever their skills.
   */
  public function testStaffSelection(): void {

    [$skill] = $this->createSkills(1);
    $pick = $this->createOpenProject([], time() - 100);
    $skilled = $this->createOpenProject([$skill], time() + 1000);
    $newest = $this->createOpenProject([], time() + 2000);
    $supervisor = $this->createSupervisor();
    $supervisor->set('field_skills', [$skill->id()])->save();

    $settings = ['picks' => [(int) $pick->id()], 'limit' => 3];
    $this->assertItems([
      [$pick, 'editorial'],
      [$newest, 'newest'],
      [$skilled, 'newest'],
    ], $this->select($supervisor, $settings));
  }

  /**
   * A creative without skills gets the picks, then the newest projects.
   */
  public function testCreativeWithoutSkillsGetsNewest(): void {

    $pick = $this->createOpenProject([], time() - 100);
    $newest = $this->createOpenProject([], time() + 2000);
    $second_newest = $this->createOpenProject([], time() + 1000);
    $creative = $this->createSkilledCreative([]);

    $settings = ['picks' => [(int) $pick->id()], 'limit' => 3];
    $this->assertItems([
      [$pick, 'editorial'],
      [$newest, 'newest'],
      [$second_newest, 'newest'],
    ], $this->select($creative, $settings));
  }

  /**
   * Skill matches come before the newest projects, which fill what remains.
   */
  public function testCreativeFillsWithNewest(): void {

    [$design, $photo] = $this->createSkills(2);
    $pick = $this->createOpenProject([], time() - 100);
    $match = $this->createOpenProject([$design], time() - 50);
    $newest = $this->createOpenProject([$photo], time() + 2000);
    $creative = $this->createSkilledCreative([$design]);

    $settings = ['picks' => [(int) $pick->id()], 'limit' => 3];
    $this->assertItems([
      [$pick, 'editorial'],
      [$match, 'skill_match'],
      [$newest, 'newest'],
    ], $this->select($creative, $settings));

    // Skills that match nothing: the picks, then the newest.
    [$unmatched] = $this->createSkills(1);
    $other = $this->createSkilledCreative([$unmatched]);
    $this->assertItems([
      [$pick, 'editorial'],
      [$newest, 'newest'],
    ], $this->select($other, ['picks' => [(int) $pick->id()], 'limit' => 2]));
  }

  /**
   * The URL leads into the app, and only such URLs resolve.
   */
  public function testUrlAndResolve(): void {

    $project = $this->createOpenProject([], time());
    $promotion = $this->promotion();
    $app_base = $this->container->get('mailer_door.hub_urls')->appBase();

    $url = $promotion->url($project);
    $this->assertSame($app_base . '/projects/' . $project->uuid(), $url);
    $this->assertSame($project->id(), $promotion->resolve($url)?->id());
    $query_url = $url . '?utm_source=mail';
    $this->assertSame($project->id(), $promotion->resolve($query_url)?->id());

    $foreign_url = 'https://foreign.example.org/projects/' . $project->uuid();
    $this->assertNull($promotion->resolve($foreign_url));
    $this->assertNull($promotion->resolve($app_base . '/draft/' . $project->uuid()));
    $this->assertNull($promotion->resolve($url . '/apply'));
    $this->assertNull($promotion->resolve($app_base . '/projects/not-a-uuid'));
    $unknown_uuid = $this->container->get('uuid')->generate();
    $this->assertNull($promotion->resolve($app_base . '/projects/' . $unknown_uuid));
  }

  /**
   * The teaser has the organization, the description and the image.
   *
   * The description is the summary, else the shortened body.
   */
  public function testTeaser(): void {

    $project = $this->createOpenProject([], time());
    $project->set('body', [
      'value' => '<p>The long body.</p>',
      'summary' => '<p>Fish &amp; "chips"</p>',
    ]);
    $project->set('field_image', NULL);
    $promotion = $this->promotion();

    $teaser = $promotion->teaser($project);
    $organization = $project->getOwner();
    $this->assertSame($organization->getName(), $teaser['subtitle']);
    $this->assertSame('Fish & "chips"', $teaser['description']);
    $this->assertNull($teaser['image_url']);

    // Without summary the body counts, without tags and cut at a word.
    $words = str_repeat('Créative <em>work</em> &amp; more. ', 20);
    $project->set('body', ['value' => "<p>{$words}</p>", 'summary' => '']);
    $description = $promotion->teaser($project)['description'];
    $this->assertStringStartsWith('Créative work & more. ', $description);
    $this->assertStringEndsWith('…', $description);
    $this->assertLessThanOrEqual(ProjectPromotion::DESCRIPTION_LENGTH, mb_strlen($description));

    $file = $this->createImageFile();
    $project->set('field_image', $file->id());

    $image_url = $promotion->teaser($project)['image_url'];
    $this->assertMatchesRegularExpression('#^https?://#', $image_url);
    $path = '/styles/' . ProjectPromotion::IMAGE_STYLE . '/public/' . basename($file->getFileUri());
    $this->assertStringContainsString($path, $image_url);
  }

  /**
   * Only the project's active applications in the period count.
   */
  public function testOutcomes(): void {

    $project = $this->createOpenProject([], time());
    $other_project = $this->createOpenProject([], time());
    $from = time() - 1000;
    $to = time();

    $this->createLog($project, 'project_apply', $from);
    $this->createLog($project, 'project_apply', $to - 1);
    $this->createLog($project, 'project_apply', $from - 1);
    $this->createLog($project, 'project_apply', $to);
    $this->createLog($project, 'project_apply', $from + 10, FALSE);
    $this->createLog($project, 'project_mediate', $from + 10);
    $this->createLog($other_project, 'project_apply', $from + 10);

    $this->assertSame(2, $this->promotion()->outcomes($project, $from, $to));
  }

  /**
   * Building a creative's message writes link rows to the project URLs.
   */
  public function testBuildWritesProjectLinks(): void {

    [$skill] = $this->createSkills(1);
    $pick = $this->createOpenProject([], time() + 100);
    $match = $this->createOpenProject([$skill], time() + 200);
    $creative = $this->createSkilledCreative([$skill]);

    $topic = $this->createCampaignTopic();
    $campaign = $this->createCampaign(['topic' => $topic->id()]);
    $campaign->setPromotions([[
      'plugin_id' => 'project',
      'settings' => ['picks' => [(int) $pick->id()], 'limit' => 2],
    ],
    ])->save();
    $message = $this->createCampaignMessage($campaign, $creative);

    $content = $this->buildMessage($message);

    $storage = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_message_link');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('message', $message->id())
      ->sort('position')
      ->execute();
    /** @var \Drupal\lettermint\Entity\LettermintMessageLinkInterface[] $links */
    $links = array_values($storage->loadMultiple($ids));
    foreach ($links as $link) {
      $this->markEntityForCleanup($link);
    }

    $expected = [[$pick, 'editorial'], [$match, 'skill_match']];
    $this->assertCount(2, $links);
    $promotion = $this->promotion();
    foreach ($links as $index => $link) {
      [$project, $reason] = $expected[$index];
      $this->assertSame($promotion->url($project), $link->getDestinationUrl());
      $this->assertSame('project', $link->getTargetType());
      $this->assertSame((string) $project->id(), $link->getTargetId());
      $this->assertSame($reason, $link->get('reason')->value);
      $this->assertSame('project', $link->get('plugin')->value);
      $this->assertStringContainsString($project->uuid(), $content->html);
    }
  }

  /**
   * The yv campaign mail follows the campaign's language.
   *
   * The process negotiated English from its request, as a cron run after an
   * English page would: the logo URL still gets no language prefix. The text
   * part names each project once, on a line of its own.
   */
  public function testCampaignMailLanguageAndText(): void {

    $titles = [];
    $picks = [];
    foreach ([100, 200] as $offset) {
      $project = $this->createOpenProject([], time() + $offset);
      $title = "O'Neil & <Sons> " . $this->randomMachineName();
      $project->set('title', $title)
        ->set('field_image', $this->createImageFile()->id())
        ->save();
      $titles[] = $title;
      $picks[] = (int) $project->id();
    }
    $creative = $this->createSkilledCreative([]);
    $topic = $this->createCampaignTopic();

    $request_stack = $this->container->get('request_stack');
    $language_manager = $this->container->get('language_manager');
    $request_stack->push(Request::create('/en/user'));
    $language_manager->reset();
    $contents = [];
    try {
      foreach (['de', 'en'] as $langcode) {
        $campaign = $this->createCampaign([
          'topic' => $topic->id(),
          'langcode' => $langcode,
        ]);
        $campaign->setPromotions([[
          'plugin_id' => 'project',
          'settings' => ['picks' => $picks, 'limit' => 2],
        ],
        ])->save();
        $message = $this->createCampaignMessage($campaign, $creative);
        $contents[$langcode] = $this->buildMessage($message);
      }
    }
    finally {
      $request_stack->pop();
      $language_manager->reset();
    }

    $logo = '#src="https?://[^/"]+/assets/logo_email_v2\.png"#';
    foreach ($contents as $langcode => $content) {
      $this->assertStringContainsString('<html lang="' . $langcode . '"', $content->html);
      $heading = $this->t('Open projects', [], ['langcode' => $langcode]);
      $this->assertStringContainsString('>' . $heading . '</div>', $content->html);
      $this->assertMatchesRegularExpression($logo, $content->html);
      foreach ($titles as $title) {
        $this->assertSame(1, substr_count($content->text, $title));
        $line = '/^' . preg_quote($title, '/') . ' \[\d+\]$/m';
        $this->assertMatchesRegularExpression($line, $content->text);
      }
      $this->assertDoesNotMatchRegularExpression('/^\[\d+\]$/m', $content->text);
    }
    $german = $this->t('Open projects', [], ['langcode' => 'de']);
    $this->assertSame('Offene Projekte', (string) $german);
  }

  /**
   * The campaign form stores one pick per row, in order, without empty rows.
   */
  public function testPicksThroughForm(): void {

    $created = time();
    $first = $this->createOpenProject([], $created);
    $second = $this->createOpenProject([], $created + 10);
    $topic = $this->createCampaignTopic();
    $this->drupalLogin($this->createAwkwardUser([
      'create lettermint campaigns',
    ]));
    $label = "O'Neil's picks " . $this->randomMachineName();
    $values = [
      'label[0][value]' => $label,
      'subject[0][value]' => 'Picks',
      'topic' => $topic->id(),
      'promotions[project][enabled]' => 1,
      $this->pickField(0) => $second->label() . ' (' . $second->id() . ')',
    ];
    $this->drupalGet('admin/content/lettermint/campaigns/add');
    $add_pick = (string) $this->t('Add another pick');
    $this->submitForm($values, $add_pick);
    $this->submitForm([
      $this->pickField(1) => $first->label() . ' (' . $first->id() . ')',
    ], $add_pick);
    $this->submitForm([], (string) $this->t('Save'));

    $campaigns = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_campaign')
      ->loadByProperties(['label' => $label]);
    $this->assertCount(1, $campaigns);
    $campaign = reset($campaigns);
    $this->assertInstanceOf(CampaignInterface::class, $campaign);
    $this->markEntityForCleanup($campaign);
    $promotions = $campaign->getPromotions();
    $this->assertSame('project', $promotions[0]['plugin_id']);
    $expected = [(int) $second->id(), (int) $first->id()];
    $this->assertSame($expected, $promotions[0]['settings']['picks']);
  }

  /**
   * Gets the name of a pick's field in the campaign form.
   */
  protected function pickField(int $delta): string {
    return 'promotions[project][settings][picks][' . $delta . ']';
  }

  /**
   * Creates an open project with skills and a created time.
   *
   * @param \Drupal\taxonomy\TermInterface[] $skills
   *   The skills of the project.
   * @param int $created
   *   The created time.
   */
  protected function createOpenProject(array $skills, int $created): ProjectInterface {
    $project = $this->createProject(ProjectState::Open);
    $skill_ids = array_map(static fn (TermInterface $skill) => $skill->id(), $skills);
    $project->set('field_skills', $skill_ids);
    $project->setCreatedTime($created)->save();
    return $project;
  }

  /**
   * Creates skills that no other project or user has.
   *
   * @return \Drupal\taxonomy\TermInterface[]
   *   The skills.
   */
  protected function createSkills(int $count): array {
    $skills = [];
    for ($i = 0; $i < $count; $i++) {
      $skill = Term::create([
        'vid' => 'skills',
        'name' => 'Test skill ' . $this->randomMachineName(),
      ]);
      $skill->save();
      $this->markEntityForCleanup($skill);
      $skills[] = $skill;
    }
    return $skills;
  }

  /**
   * Creates a creative with skills and an awkward address.
   *
   * @param \Drupal\taxonomy\TermInterface[] $skills
   *   The skills of the creative.
   */
  protected function createSkilledCreative(array $skills): Creative {
    $creative = $this->createCreative();
    $skill_ids = array_map(static fn (TermInterface $skill) => $skill->id(), $skills);
    $mail = "O'Neil+Test" . $this->randomMachineName(8) . '@Example.com';
    $creative->set('field_skills', $skill_ids)
      ->setEmail($mail)
      ->save();
    return $creative;
  }

  /**
   * Creates a log of a project at a time.
   */
  protected function createLog(ProjectInterface $project, string $type, int $created, bool $active = TRUE): void {
    $log = Log::create([
      'type' => $type,
      'author' => $this->createCreative()->id(),
      'project' => $project->id(),
      'created' => $created,
    ]);
    $log->setArchived(!$active)->save();
    $this->markEntityForCleanup($log);
  }

  /**
   * Creates an image file and marks it for cleanup.
   */
  protected function createImageFile(): File {
    $uri = 'public://youvo_lettermint_teaser_' . $this->randomMachineName() . '.png';
    copy(DRUPAL_ROOT . '/core/misc/druplicon.png', $uri);
    $file = File::create(['uri' => $uri]);
    $file->save();
    $this->markEntityForCleanup($file);
    return $file;
  }

  /**
   * Creates the message of a campaign to a creative and marks it for cleanup.
   */
  protected function createCampaignMessage(CampaignInterface $campaign, Creative $creative): LettermintMessage {
    $message = LettermintMessage::create([
      'message_type' => 'broadcast',
      'route' => $campaign->getTopic()?->getRouteSlug(),
      'user' => $creative->id(),
      'email' => $creative->getEmail(),
      'idempotency_key' => 'test-campaign-' . $this->randomMachineName(16),
    ]);
    $message->addTag('campaign', (string) $campaign->id());
    $message->addTag('topic', $campaign->getTopicId());
    $message->save();
    $this->markEntityForCleanup($message);
    return $message;
  }

  /**
   * Builds the mail of a campaign message.
   */
  protected function buildMessage(LettermintMessage $message): BroadcastContent {
    return $this->container
      ->get('plugin.manager.lettermint_broadcast_builder')
      ->createInstance('lettermint_campaign')
      ->build($message);
  }

  /**
   * Gets the promotion plugin.
   */
  protected function promotion(): ProjectPromotion {
    $promotion = $this->container
      ->get('plugin.manager.lettermint_campaign_promotion')
      ->createInstance('project');
    $this->assertInstanceOf(ProjectPromotion::class, $promotion);
    return $promotion;
  }

  /**
   * Selects for a recipient with settings, on a campaign of a new topic.
   *
   * @param \Drupal\user\UserInterface|null $recipient
   *   The recipient, or NULL for a test address.
   * @param array<string, mixed> $settings
   *   The settings of the promotion.
   *
   * @return \Drupal\lettermint_campaign\PromotionItem[]
   *   The selected items.
   */
  protected function select(?UserInterface $recipient, array $settings): array {
    $campaign = $this->createCampaign([
      'topic' => $this->createCampaignTopic()->id(),
    ]);
    return $this->promotion()->select($campaign, $recipient, $settings);
  }

  /**
   * Asserts the projects and reasons of items, in order.
   *
   * @param array<int, array{\Drupal\projects\ProjectInterface, string}> $expected
   *   The projects and reasons.
   * @param \Drupal\lettermint_campaign\PromotionItem[] $items
   *   The items.
   */
  protected function assertItems(array $expected, array $items): void {
    $expected_pairs = [];
    foreach ($expected as [$project, $reason]) {
      $expected_pairs[] = [(int) $project->id(), $reason];
    }
    $pairs = [];
    foreach ($items as $item) {
      $pairs[] = [(int) $item->entity->id(), $item->reason];
    }
    $this->assertSame($expected_pairs, $pairs);
  }

}
