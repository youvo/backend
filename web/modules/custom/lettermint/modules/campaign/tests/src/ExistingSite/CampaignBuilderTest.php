<?php

namespace Drupal\Tests\lettermint_campaign\ExistingSite;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Plugin\Exception\PluginNotFoundException;
use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintMessageLinkInterface;
use Drupal\lettermint_campaign\CampaignPromotionManager;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Hook\CampaignLinkHooks;
use Drupal\lettermint_campaign\Plugin\BroadcastBuilder\CampaignBuilder;
use Drupal\lettermint_campaign\PromotionItem;
use Drupal\lettermint_campaign\Service\ConsentTokens;
use Drupal\lettermint_campaign\UnsubscribeMode;
use Drupal\Tests\lettermint_campaign\Traits\CampaignTestTrait;
use Drupal\Tests\lettermint_campaign\Traits\TestCampaignPromotion;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests rendering campaign messages from their link rows and resolving clicks.
 *
 * The builder and the hook class are constructed with the site's services, a
 * stub promotion manager and consent tokens on a frozen clock, so the
 * preference link is the same in every build. No container service is
 * replaced.
 */
#[Group('lettermint_campaign')]
class CampaignBuilderTest extends ExistingSiteBase {

  use CampaignTestTrait;

  /**
   * The topic of the campaigns.
   */
  protected TopicInterface $topic;

  /**
   * The first promotion of the campaigns.
   */
  protected TestCampaignPromotion $firstPromotion;

  /**
   * The second promotion of the campaigns.
   */
  protected TestCampaignPromotion $secondPromotion;

  /**
   * The stub promotion manager, which knows only the two test promotions.
   */
  protected CampaignPromotionManager $promotionManager;

  /**
   * The consent tokens on a frozen clock.
   */
  protected ConsentTokens $consentTokens;

  /**
   * The logger the builder gets.
   */
  protected LoggerInterface&MockObject $logger;

  /**
   * The config override language before the test, restored after it.
   */
  protected ?LanguageInterface $originalOverride;

  /**
   * The URL scheme of the request context before the test, restored after it.
   */
  protected string $originalScheme;

  /**
   * Creates the topic, the promotions and the stub promotion manager.
   */
  protected function setUp(): void {

    parent::setUp();

    $this->topic = $this->createCampaignTopic([
      'from_name' => "O'Neil News",
      'from_address' => 'News+Test@Example.org',
    ]);
    $this->firstPromotion = new TestCampaignPromotion([], 'test_first', []);
    $this->secondPromotion = new TestCampaignPromotion([], 'test_second', []);

    $promotions = [
      'test_first' => $this->firstPromotion,
      'test_second' => $this->secondPromotion,
    ];
    $create = static fn (string $plugin_id) => $promotions[$plugin_id]
      ?? throw new PluginNotFoundException($plugin_id);
    $promotion_manager = $this->createMock(CampaignPromotionManager::class);
    $promotion_manager->method('createInstance')->willReturnCallback($create);
    $this->promotionManager = $promotion_manager;

    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn(time());
    $this->consentTokens = new ConsentTokens(
      $this->container->get('language_manager'),
      $this->container->get('private_key'),
      $time,
    );
    $this->logger = $this->createMock(LoggerInterface::class);
    $this->originalOverride = $this->container
      ->get('language_manager')
      ->getConfigOverrideLanguage();

    // Absolute URLs are https, as on a production site, whatever the test
    // environment's base URL is.
    $request_context = $this->container->get('router.request_context');
    $this->originalScheme = $request_context->getScheme();
    $request_context->setScheme('https');
  }

  /**
   * Deletes the topic after its campaigns and restores the render context.
   */
  protected function tearDown(): void {
    $this->deleteCampaignTopics();
    $this->container->get('theme.manager')->resetActiveTheme();
    $this->container
      ->get('language_manager')
      ->setConfigOverrideLanguage($this->originalOverride);
    $this->container
      ->get('router.request_context')
      ->setScheme($this->originalScheme);
    parent::tearDown();
  }

  /**
   * Tests that the first build writes the link rows and renders them.
   */
  public function testFirstBuildWritesLinks(): void {

    $builder_manager = $this->container
      ->get('plugin.manager.lettermint_broadcast_builder');
    $this->assertTrue($builder_manager->hasDefinition('lettermint_campaign'));

    $targets = [
      $this->createAwkwardUser(),
      $this->createAwkwardUser(),
      $this->createAwkwardUser(),
    ];
    $this->firstPromotion->items = [
      new PromotionItem($targets[0], 'editorial'),
      new PromotionItem($targets[1], 'skills'),
    ];
    $this->secondPromotion->items = [
      new PromotionItem($targets[2], 'new'),
    ];
    $campaign = $this->createPromotingCampaign(TRUE);
    $recipient = $this->createAwkwardUser();
    $message = $this->createCampaignMessage($campaign, $recipient);

    // The promotion whose plugin is gone is skipped and logged by ID.
    $this->logger
      ->expects($this->once())
      ->method('warning')
      ->with($this->anything(), $this->callback(
        static fn (array $context) => $context['@plugin'] === 'test_gone'
          && (string) $context['@campaign'] === (string) $campaign->id(),
      ));

    $content = $this->createBuilder()->build($message);

    $this->assertSame($this->topic->getFrom(), $content->from);
    $this->assertSame('Spring news', $content->subject);
    $this->assertSame([(int) $recipient->id()], $this->firstPromotion->recipientIds);
    $this->assertSame([(int) $recipient->id()], $this->secondPromotion->recipientIds);

    $expected = [
      [$targets[0], 'editorial', 'test_first'],
      [$targets[1], 'skills', 'test_first'],
      [$targets[2], 'new', 'test_second'],
    ];
    $links = $this->messageLinks($message);
    $this->assertCount(3, $links);
    foreach (array_values($links) as $index => $link) {
      [$target, $reason, $plugin_id] = $expected[$index];
      $url = $target->toUrl()->setAbsolute()->toString();
      $this->assertSame($url, $link->getDestinationUrl());
      $this->assertSame('user', $link->getTargetType());
      $this->assertSame((string) $target->id(), $link->getTargetId());
      $this->assertSame($index + 1, (int) $link->get('position')->value);
      $this->assertSame($reason, $link->get('reason')->value);
      $this->assertSame($plugin_id, $link->get('plugin')->value);
      $label = Html::escape((string) $target->label());
      $this->assertStringContainsString('href="' . Html::escape($url) . '"', $content->html);
      $this->assertStringContainsString($label, $content->html);
    }

    $this->assertStringContainsString('<h1>Spring news</h1>', $content->html);
    $this->assertStringContainsString('A preheader &amp; more', $content->html);
    $body = 'Hello O&#039;Neil &amp; &lt;b&gt;friends&lt;/b&gt;';
    $this->assertStringContainsString($body, $content->html);
    $preferences_url = $this->consentTokens
      ->preferencesUrl($recipient, $campaign->language()->getId());
    $this->assertStringContainsString(Html::escape($preferences_url), $content->html);
    // Every link is absolute; a site's theme may add its own, such as a logo.
    preg_match_all('/href="([^"]*)"/', $content->html, $matches);
    foreach ($matches[1] as $href) {
      $this->assertMatchesRegularExpression('#^https?://#', $href);
    }
  }

  /**
   * Tests that a second build renders the stored links, not a new selection.
   */
  public function testRebuildUsesStoredLinks(): void {

    $first_target = $this->createAwkwardUser();
    $second_target = $this->createAwkwardUser();
    $this->firstPromotion->items = [
      new PromotionItem($first_target, 'editorial'),
    ];
    $campaign = $this->createPromotingCampaign();
    $message = $this->createCampaignMessage($campaign, $this->createAwkwardUser());
    $builder = $this->createBuilder();

    $first_content = $builder->build($message);
    $this->firstPromotion->items = [
      new PromotionItem($second_target, 'skills'),
    ];
    $second_content = $builder->build($message);

    $this->assertSame($first_content->html, $second_content->html);
    $this->assertSame($first_content->subject, $second_content->subject);
    $this->assertCount(1, $this->firstPromotion->recipientIds);
    $links = $this->messageLinks($message);
    $this->assertCount(1, $links);
    $this->assertSame((string) $first_target->id(), reset($links)->getTargetId());
  }

  /**
   * Tests that test messages get the prefix and no preference link.
   */
  public function testTestMessages(): void {

    $target = $this->createAwkwardUser();
    $this->firstPromotion->items = [new PromotionItem($target, 'editorial')];
    $campaign = $this->createPromotingCampaign();
    $staff = $this->createAwkwardUser();
    $builder = $this->createBuilder();

    // A test address without a user.
    $message = $this->createCampaignMessage($campaign, NULL, [
      'email' => "Check+O'Neil@Example.org",
      'test' => TRUE,
    ]);
    $content = $builder->build($message);
    $this->assertSame('[Test] Spring news', $content->subject);
    $this->assertStringNotContainsString('/lettermint/preferences/', $content->html);
    $target_url = $target->toUrl()->setAbsolute()->toString();
    $this->assertStringContainsString(Html::escape($target_url), $content->html);
    $this->assertCount(1, $this->messageLinks($message));

    // The staff member's own test message is still a test.
    $staff_message = $this->createCampaignMessage($campaign, $staff, [
      'test' => TRUE,
    ]);
    $staff_content = $builder->build($staff_message);
    $this->assertSame('[Test] Spring news', $staff_content->subject);
    $this->assertStringNotContainsString('/lettermint/preferences/', $staff_content->html);
    $staff_preferences_url = $this->consentTokens
      ->preferencesUrl($staff, $campaign->language()->getId());
    $this->assertStringNotContainsString(Html::escape($staff_preferences_url), $staff_content->html);

    $this->assertSame([NULL, (int) $staff->id()], $this->firstPromotion->recipientIds);
  }

  /**
   * Tests the one-click unsubscribe headers and the plain-text part.
   *
   * Real messages get the headers with the setting unsubscribe "own" only;
   * test messages never. The text part has every link URL, decoded.
   */
  public function testUnsubscribeHeadersAndText(): void {

    $target = $this->createAwkwardUser();
    $this->firstPromotion->items = [new PromotionItem($target, 'editorial')];
    $campaign = $this->createPromotingCampaign();
    $langcode = $campaign->language()->getId();
    $recipient = $this->createAwkwardUser();
    $message = $this->createCampaignMessage($campaign, $recipient);
    $own_builder = $this->createBuilder(UnsubscribeMode::Own);
    $own_builder->build($message);

    // A stored URL with a query, as a promotion may give.
    $query_url = 'https://example.org/offer?a=1&b=O%27Neil';
    $links = $this->messageLinks($message);
    reset($links)->set('destination_url', $query_url)->save();

    $content = $own_builder->build($message);
    $unsubscribe_url = $this->consentTokens
      ->unsubscribeUrl($recipient, $this->topic, $langcode);
    $this->assertSame([
      'List-Unsubscribe' => '<' . $unsubscribe_url . '>',
      'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
    ], $content->headers);
    $topic_id = $this->topic->id();
    $this->assertStringContainsString("/lettermint/unsubscribe/$topic_id/", $unsubscribe_url);
    $this->assertStringStartsWith('https://', $unsubscribe_url);

    // The text has the links, the subject once, no markup and no zero-width
    // characters, which templates use to pad the preheader.
    $text = (string) $content->text;
    $preferences_url = $this->consentTokens
      ->preferencesUrl($recipient, $langcode);
    $this->assertStringContainsString($preferences_url, $text);
    $this->assertStringContainsString($query_url, $text);
    $this->assertStringNotContainsString('&amp;', $text);
    $this->assertStringNotContainsString('<a ', $text);
    $this->assertStringNotContainsString("\u{200C}", $text);
    $this->assertSame(1, substr_count($text, 'Spring news'));
    $this->assertStringContainsString('A preheader &', $text);

    // Lettermint's hosted page needs no headers.
    $hosted_builder = $this->createBuilder(UnsubscribeMode::Hosted);
    $hosted_content = $hosted_builder->build($message);
    $this->assertSame([], $hosted_content->headers);
    $this->assertSame($text, $hosted_content->text);

    // A test message gets none either, with or without a user.
    $staff_message = $this->createCampaignMessage($campaign, $recipient, [
      'test' => TRUE,
    ]);
    $staff_content = $own_builder->build($staff_message);
    $this->assertSame([], $staff_content->headers);
    $this->assertStringNotContainsString('/lettermint/', (string) $staff_content->text);
    $address_message = $this->createCampaignMessage($campaign, NULL, [
      'email' => "Check+O'Neil@Example.org",
      'test' => TRUE,
    ]);
    $this->assertSame([], $own_builder->build($address_message)->headers);
  }

  /**
   * Tests that an unsubscribe URL that is not https gives no headers.
   *
   * Cron without --uri builds http://default/… URLs, which mail providers
   * refuse for one-click. The builder warns once, however many messages it
   * builds.
   */
  public function testInsecureUnsubscribeUrlGivesNoHeaders(): void {

    $campaign = $this->createPromotingCampaign();
    $first = $this->createCampaignMessage($campaign, $this->createAwkwardUser());
    $second = $this->createCampaignMessage($campaign, $this->createAwkwardUser());
    $this->container->get('router.request_context')->setScheme('http');

    $this->logger->expects($this->once())
      ->method('warning')
      ->with($this->stringContains('--uri='));
    $builder = $this->createBuilder(UnsubscribeMode::Own);
    $this->assertSame([], $builder->build($first)->headers);
    $this->assertSame([], $builder->build($second)->headers);
  }

  /**
   * Tests that the mail's links use the campaign's base URL.
   *
   * Cron renders without a request of the site. The written link rows, the
   * links of the HTML and the text part, and the unsubscribe header point to
   * the base URL the campaign was saved with, and the process's request
   * comes back afterwards.
   */
  public function testCampaignBaseUrl(): void {

    $base_url = 'https://mail.example.test:8443/sub';
    $target = $this->createAwkwardUser();
    $this->firstPromotion->items = [new PromotionItem($target, 'editorial')];
    $campaign = $this->createPromotingCampaign();
    $campaign->setBaseUrl($base_url)->save();
    $recipient = $this->createAwkwardUser();
    $message = $this->createCampaignMessage($campaign, $recipient);

    $request_stack = $this->container->get('request_stack');
    $request = $request_stack->getCurrentRequest();
    $request_context = $this->container->get('router.request_context');
    $host = $request_context->getHost();
    $content = $this->createBuilder(UnsubscribeMode::Own)->build($message);
    $this->assertSame($request, $request_stack->getCurrentRequest());
    $this->assertSame($host, $request_context->getHost());

    $user_path = $target->toUrl()->toString();
    $links = $this->messageLinks($message);
    $this->assertSame($base_url . $user_path, reset($links)->getDestinationUrl());
    $this->assertStringContainsString('href="' . $base_url . $user_path . '"', $content->html);
    $this->assertStringStartsWith('<' . $base_url . '/lettermint/unsubscribe/', $content->headers['List-Unsubscribe']);
    $text = (string) $content->text;
    $this->assertStringContainsString($base_url . '/lettermint/preferences/', $text);
    // No link points to the process's own host.
    $own_host = '://' . $host . '/';
    $this->assertStringNotContainsString($own_host, $content->html);
    $this->assertStringNotContainsString($own_host, $text);
  }

  /**
   * Tests that building leaves the message unsaved.
   */
  public function testBuildDoesNotSaveMessage(): void {

    $this->firstPromotion->items = [
      new PromotionItem($this->createAwkwardUser(), 'editorial'),
    ];
    $campaign = $this->createPromotingCampaign();
    $message = $this->createCampaignMessage($campaign, $this->createAwkwardUser());
    $message->set('click_count', 7);

    $this->createBuilder()->build($message);

    $stored_message = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_message')
      ->loadUnchanged($message->id());
    $this->assertInstanceOf(LettermintMessageInterface::class, $stored_message);
    $this->assertSame(0, (int) $stored_message->get('click_count')->value);
  }

  /**
   * Tests that a promotion failing to select leaves no rows behind.
   */
  public function testFailingSelectionWritesNoLinks(): void {

    $this->firstPromotion->items = [
      new PromotionItem($this->createAwkwardUser(), 'editorial'),
    ];
    $this->secondPromotion->items = [
      new PromotionItem($this->createAwkwardUser(), 'new'),
    ];
    $this->secondPromotion->failsToSelect = TRUE;
    $campaign = $this->createPromotingCampaign();
    $message = $this->createCampaignMessage($campaign, $this->createAwkwardUser());
    $builder = $this->createBuilder();

    try {
      $builder->build($message);
      $this->fail('The failing promotion did not stop the build.');
    }
    catch (\RuntimeException $e) {
      $this->assertSame('The test promotion fails to select.', $e->getMessage());
    }
    $this->assertSame([], $this->messageLinks($message));

    // A later build with a working promotion writes every row.
    $this->secondPromotion->failsToSelect = FALSE;
    $builder->build($message);
    $this->assertCount(2, $this->messageLinks($message));
  }

  /**
   * Tests that each item renders its promotion's teaser, escaped.
   *
   * An item whose promotion plugin is gone keeps its label without teaser.
   */
  public function testTeasers(): void {

    $target = $this->createAwkwardUser();
    $this->firstPromotion->items = [new PromotionItem($target, 'editorial')];
    $this->firstPromotion->teasers[$target->id()] = [
      'subtitle' => "O'Neil & Sons",
      'description' => 'Fish & "chips" <b>today</b>',
      'image_url' => 'https://img.example.org/a.jpg?w=1&h=2',
    ];
    $campaign = $this->createPromotingCampaign();
    $message = $this->createCampaignMessage($campaign, $this->createAwkwardUser());
    $builder = $this->createBuilder();

    $content = $builder->build($message);
    $description = 'Fish &amp; &quot;chips&quot; &lt;b&gt;today&lt;/b&gt;';
    $this->assertStringContainsString($description, $content->html);
    $image = 'src="https://img.example.org/a.jpg?w=1&amp;h=2"';
    $this->assertStringContainsString($image, $content->html);
    $this->assertStringContainsString('O&#039;Neil &amp; Sons', $content->html);
    // Of the item's links, only the one around the image gives no footnote.
    $links = $this->messageLinks($message);
    $url = reset($links)->getDestinationUrl();
    $link_count = substr_count($content->html, 'href="' . Html::escape($url) . '"');
    $this->assertSame($link_count - 1, substr_count((string) $content->text, $url));

    reset($links)->set('plugin', 'test_gone')->save();
    $content = $builder->build($message);
    $label = Html::escape((string) $target->label());
    $this->assertStringContainsString($label, $content->html);
    $this->assertStringNotContainsString('chips', $content->html);
    $this->assertStringNotContainsString('Sons', $content->html);
    $this->assertStringNotContainsString('img.example.org', $content->html);
  }

  /**
   * Tests that a campaign renders in its language and the default theme.
   *
   * The process has another theme and an English config override, as after
   * an admin page with automated_cron. Each recipient prefers the other
   * language: the campaign's language wins. Both are back after the builds.
   */
  public function testRendersInCampaignLanguageAndDefaultTheme(): void {

    $language_manager = $this->container->get('language_manager');
    $english = $language_manager->getLanguage('en');
    if ($english === NULL || $language_manager->getLanguage('de') === NULL) {
      $this->markTestSkipped('The site has no German and English languages.');
    }
    $default_theme = (string) $this->container
      ->get('config.factory')
      ->get('system.theme')
      ->get('default');
    $other_themes = array_diff(
      array_keys($this->container->get('theme_handler')->listInfo()),
      [$default_theme],
    );
    if ($other_themes === []) {
      $this->markTestSkipped('The site has only one theme.');
    }
    $other_theme = in_array('gin', $other_themes, TRUE) ? 'gin' : reset($other_themes);

    $theme_manager = $this->container->get('theme.manager');
    $active_theme = $this->container
      ->get('theme.initialization')
      ->getActiveThemeByName($other_theme);
    $theme_manager->setActiveTheme($active_theme);
    $language_manager->setConfigOverrideLanguage($english);
    $translation = $this->container->get('string_translation');
    /** @var \ArrayObject<int, array<string, string>> $teaser_contexts */
    $teaser_contexts = new \ArrayObject();
    $probe = static function (EntityInterface $entity) use ($teaser_contexts, $theme_manager, $translation): void {
      $teaser_contexts[] = [
        'theme' => $theme_manager->getActiveTheme()->getName(),
        'langcode' => $entity->language()->getId(),
        'string' => (string) $translation->translate('Manage preferences'),
      ];
    };
    $this->firstPromotion->onTeaser = $probe;

    // A translatable target with an English translation.
    $target = $this->createAwkwardUser([], ['langcode' => 'de']);
    $target->addTranslation('en')->save();
    $this->firstPromotion->items = [new PromotionItem($target, 'editorial')];
    $builder = $this->createBuilder();

    $other_langcodes = ['de' => 'en', 'en' => 'de'];
    $preferences_paths = [];
    foreach ($other_langcodes as $langcode => $other_langcode) {
      $campaign = $this->createPromotingCampaign();
      $campaign->set('langcode', $langcode)->save();
      $recipient = $this->createAwkwardUser([], [
        'preferred_langcode' => $other_langcode,
      ]);
      $this->assertSame($other_langcode, $recipient->getPreferredLangcode());
      $message = $this->createCampaignMessage($campaign, $recipient);
      $teaser_contexts->exchangeArray([]);

      $html = $builder->build($message)->html;

      $string = $translation
        ->translate('Manage preferences', [], ['langcode' => $langcode]);
      $expected_context = [
        'theme' => $default_theme,
        'langcode' => $langcode,
        'string' => (string) $string,
      ];
      $this->assertSame([$expected_context], $teaser_contexts->getArrayCopy());
      $preferences_url = $this->consentTokens
        ->preferencesUrl($recipient, $langcode);
      $this->assertStringContainsString(Html::escape($preferences_url), $html);
      $preferences_paths[$langcode] = strstr($preferences_url, '/lettermint/', TRUE);
      $target_url = $target->getTranslation($langcode)
        ->toUrl()
        ->setAbsolute()
        ->toString();
      $links = $this->messageLinks($message);
      $this->assertSame($target_url, reset($links)->getDestinationUrl());
      $this->assertStringContainsString(Html::escape($target_url), $html);
    }
    // The site tells the languages apart in strings and URLs.
    $this->assertNotSame($preferences_paths['de'], $preferences_paths['en']);
    $german = $translation
      ->translate('Manage preferences', [], ['langcode' => 'de']);
    $this->assertNotSame('Manage preferences', (string) $german);

    // The theme and the config override are back; the string language is
    // back at the negotiated language, as the request subscriber sets it.
    $restored_theme = $theme_manager->getActiveTheme();
    $this->assertSame($other_theme, $restored_theme->getName());
    $restored_override = $language_manager->getConfigOverrideLanguage();
    $this->assertSame('en', $restored_override?->getId());
    $current_langcode = $language_manager->getCurrentLanguage()->getId();
    $current_string = $translation
      ->translate('Manage preferences', [], ['langcode' => $current_langcode]);
    $default_string = $translation->translate('Manage preferences');
    $this->assertSame((string) $current_string, (string) $default_string);
  }

  /**
   * Tests that a target gone since selection renders with its stored URL.
   */
  public function testMissingTargetRendersUrl(): void {

    $target = $this->createAwkwardUser();
    $this->firstPromotion->items = [new PromotionItem($target, 'editorial')];
    $campaign = $this->createPromotingCampaign();
    $message = $this->createCampaignMessage($campaign, $this->createAwkwardUser());
    $builder = $this->createBuilder();
    $builder->build($message);

    // The row points to a user that doesn't exist, as after a deletion.
    $links = $this->messageLinks($message);
    $link = reset($links);
    $url = $link->getDestinationUrl();
    $link->set('target_id', (string) random_int(900000000, 990000000))->save();

    $content = $builder->build($message);
    $escaped_url = Html::escape($url);
    // The stored URL is the link and its label.
    $this->assertStringContainsString('href="' . $escaped_url . '"', $content->html);
    $this->assertGreaterThanOrEqual(2, substr_count($content->html, $escaped_url));
    $this->assertStringNotContainsString(Html::escape((string) $target->label()), $content->html);
  }

  /**
   * Tests that a message without campaign or topic fails to build.
   */
  public function testMissingCampaignOrTopicThrows(): void {

    $builder = $this->createBuilder();

    $without_tag = $this->createCampaignMessage(NULL, $this->createAwkwardUser());
    $this->assertBuildThrows($builder, $without_tag);

    $deleted_campaign = $this->createCampaignMessage(NULL, $this->createAwkwardUser());
    $deleted_campaign->addTag('campaign', (string) random_int(900000000, 990000000));
    $this->assertBuildThrows($builder, $deleted_campaign);

    $campaign = $this->createPromotingCampaign();
    $campaign->set('topic', 'test_campaign_missing_topic')->save();
    $without_topic = $this->createCampaignMessage($campaign, $this->createAwkwardUser());
    $this->assertBuildThrows($builder, $without_topic);
  }

  /**
   * Tests that a rewritten URL resolves through the promotions to its row.
   */
  public function testLinkResolve(): void {

    $first_target = $this->createAwkwardUser();
    $second_target = $this->createAwkwardUser();
    $this->firstPromotion->items = [
      new PromotionItem($first_target, 'editorial'),
      new PromotionItem($second_target, 'skills'),
    ];
    $campaign = $this->createPromotingCampaign();
    $message = $this->createCampaignMessage($campaign, $this->createAwkwardUser());
    $this->createBuilder()->build($message);

    $variant = 'https://example.org/Short/' . $this->randomMachineName();
    // The second promotion resolves an entity that the first one picked.
    $this->secondPromotion->resolvedEntities[$variant] = $second_target;
    $hooks = new CampaignLinkHooks(
      $this->container->get('entity_type.manager'),
      $this->promotionManager,
    );

    $link = $hooks->lettermintMessageLinkResolve($message, $variant);
    $this->assertInstanceOf(LettermintMessageLinkInterface::class, $link);
    $this->assertSame((int) $message->id(), $link->getMessageEntityId());
    $this->assertSame((string) $second_target->id(), $link->getTargetId());
    $this->assertSame('2', (string) $link->get('position')->value);
    $this->assertNull($hooks->lettermintMessageLinkResolve($message, 'https://example.org/unknown'));

    // A message of no campaign is left to other modules.
    $other_message = $this->createCampaignMessage(NULL, $this->createAwkwardUser());
    $this->assertNull($hooks->lettermintMessageLinkResolve($other_message, $variant));
  }

  /**
   * Constructs the builder with the stub manager and the frozen tokens.
   *
   * The unsubscribe setting comes from a stub, so the site's config stays.
   */
  protected function createBuilder(UnsubscribeMode $unsubscribe = UnsubscribeMode::Own): CampaignBuilder {

    $settings = $this->createMock(ImmutableConfig::class);
    $settings->method('get')
      ->willReturnMap([['unsubscribe', $unsubscribe->value]]);
    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $config_factory->method('get')
      ->willReturnMap([['lettermint_campaign.settings', $settings]]);

    return new CampaignBuilder(
      [],
      'lettermint_campaign',
      [],
      $config_factory,
      $this->consentTokens,
      $this->container->get('entity.repository'),
      $this->container->get('entity_type.manager'),
      $this->container->get('lock'),
      $this->logger,
      $this->promotionManager,
      $this->container->get('lettermint.mail_render_context'),
      $this->container->get('renderer'),
    );
  }

  /**
   * Creates a draft campaign with the test promotions.
   *
   * @param bool $with_gone_promotion
   *   Whether a promotion whose plugin is gone sits between the two.
   */
  protected function createPromotingCampaign(bool $with_gone_promotion = FALSE): CampaignInterface {

    $promotions = [['plugin_id' => 'test_first', 'settings' => ['picks' => '']]];
    if ($with_gone_promotion) {
      $promotions[] = ['plugin_id' => 'test_gone', 'settings' => []];
    }
    $promotions[] = ['plugin_id' => 'test_second', 'settings' => ['picks' => '']];

    $campaign = $this->createCampaign([
      'topic' => $this->topic->id(),
      'subject' => 'Spring news',
      'preheader' => 'A preheader & more',
      'body' => [
        'value' => "Hello O'Neil & <b>friends</b>",
        'format' => 'plain_text',
      ],
    ]);
    $campaign->setPromotions($promotions)->save();
    return $campaign;
  }

  /**
   * Creates a queued campaign message, as the recipients worker would have.
   *
   * @param \Drupal\lettermint_campaign\Entity\CampaignInterface|null $campaign
   *   The campaign of its tag, or NULL for a message without one.
   * @param \Drupal\user\UserInterface|null $user
   *   The recipient, or NULL for a test address.
   * @param array<string, mixed> $values
   *   Values that replace the defaults.
   */
  protected function createCampaignMessage(?CampaignInterface $campaign, ?UserInterface $user, array $values = []): LettermintMessageInterface {
    $message = LettermintMessage::create($values + [
      'message_type' => 'broadcast',
      'route' => $this->topic->getRouteSlug(),
      'user' => $user?->id(),
      'email' => $user?->getEmail(),
      'idempotency_key' => 'test-campaign-' . $this->randomMachineName(16),
    ]);
    if ($campaign !== NULL) {
      $message->addTag('campaign', (string) $campaign->id());
    }
    $message->addTag('topic', (string) $this->topic->id());
    $message->save();
    $this->markEntityForCleanup($message);
    return $message;
  }

  /**
   * Loads the link rows of a message by position and marks them for cleanup.
   *
   * @return \Drupal\lettermint\Entity\LettermintMessageLinkInterface[]
   *   The link rows, keyed by ID.
   */
  protected function messageLinks(LettermintMessageInterface $message): array {

    $storage = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_message_link');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('message', $message->id())
      ->sort('position')
      ->execute();

    /** @var \Drupal\lettermint\Entity\LettermintMessageLinkInterface[] $links */
    $links = $storage->loadMultiple($ids);
    foreach ($links as $link) {
      $this->markEntityForCleanup($link);
    }
    return $links;
  }

  /**
   * Asserts that building a message throws and writes no link rows.
   */
  protected function assertBuildThrows(CampaignBuilder $builder, LettermintMessageInterface $message): void {

    try {
      $builder->build($message);
      $this->fail('Building message ' . $message->id() . ' did not throw.');
    }
    catch (\RuntimeException) {
    }

    $this->assertSame([], $this->messageLinks($message));
  }

}
