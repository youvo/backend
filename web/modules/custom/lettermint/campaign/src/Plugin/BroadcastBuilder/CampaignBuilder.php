<?php

namespace Drupal\lettermint_campaign\Plugin\BroadcastBuilder;

use Drupal\Component\Plugin\Exception\PluginNotFoundException;
use Drupal\Component\Utility\Html;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Mail\MailFormatHelper;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Service\MailRenderContext;
use Drupal\lettermint_broadcast\Attribute\BroadcastBuilder;
use Drupal\lettermint_broadcast\BroadcastContent;
use Drupal\lettermint_broadcast\Plugin\BroadcastBuilder\BroadcastBuilderInterface;
use Drupal\lettermint_campaign\CampaignPromotionManager;
use Drupal\lettermint_campaign\Entity\CampaignInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Plugin\CampaignPromotion\CampaignPromotionInterface;
use Drupal\lettermint_campaign\Service\ConsentTokens;
use Drupal\lettermint_campaign\UnsubscribeMode;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Renders a campaign message from its link rows.
 *
 * The promotions read live data, so selecting twice can pick different
 * content (invariant C). The first build of a message selects and writes its
 * lettermint_message_link rows; every later build renders those rows. A
 * lock per message keeps two concurrent builds from both writing rows. The
 * message itself is never saved here.
 *
 * The mail renders in the campaign's language and the site's default theme,
 * whatever theme and language the process that runs the broadcast queue has:
 * the selection, the topic, the promoted entities' translations and every
 * URL follow the campaign's language, and every URL its base URL, the site
 * the editor saved it on. The rendered elements must not carry #cache keys,
 * see MailRenderContext.
 *
 * With the setting unsubscribe "own", a real message gets the one-click
 * List-Unsubscribe headers with the site's unsubscribe URL; with "hosted",
 * and for test messages, it gets none, so Lettermint's hosted page applies.
 * An unsubscribe URL that is not https, such as http://default/… from a
 * campaign without base URL in a cron run without --uri, gives no headers
 * either, with a warning once per builder. The plain-text part is converted
 * from the HTML.
 *
 * A message whose campaign or topic is gone throws, which fails only that
 * message.
 */
#[BroadcastBuilder(
  id: 'lettermint_campaign',
  label: new TranslatableMarkup('Lettermint campaign'),
)]
class CampaignBuilder extends PluginBase implements BroadcastBuilderInterface, ContainerFactoryPluginInterface {

  /**
   * The prefix of a test message's subject.
   */
  const string TEST_PREFIX = '[Test] ';

  /**
   * The seconds the lock of a message's first selection is held at most.
   */
  const float LOCK_TIMEOUT = 30.0;

  /**
   * The seconds to wait for another build that holds a message's lock.
   */
  const int LOCK_WAIT = 5;

  /**
   * Whether this builder logged an unsubscribe URL that is not https.
   */
  protected bool $insecureUrlLogged = FALSE;

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected ConfigFactoryInterface $configFactory,
    protected ConsentTokens $consentTokens,
    protected EntityRepositoryInterface $entityRepository,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LockBackendInterface $lock,
    protected LoggerInterface $logger,
    protected CampaignPromotionManager $promotionManager,
    protected MailRenderContext $renderContext,
    protected RendererInterface $renderer,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * Creates the builder.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('config.factory'),
      $container->get('lettermint_campaign.consent_tokens'),
      $container->get('entity.repository'),
      $container->get('entity_type.manager'),
      $container->get('lock'),
      $container->get('logger.channel.lettermint'),
      $container->get('plugin.manager.lettermint_campaign_promotion'),
      $container->get('lettermint.mail_render_context'),
      $container->get('renderer'),
    );
  }

  /**
   * Builds the mail of a campaign message.
   *
   * @throws \RuntimeException
   *   When the message is unsaved, its campaign or topic is gone, or another
   *   build holds its lock.
   */
  public function build(LettermintMessageInterface $message): BroadcastContent {

    if ($message->id() === NULL) {
      throw new \RuntimeException('A campaign message must be saved before it is built.');
    }
    $campaign = $this->loadCampaign($message);
    $recipient = $this->loadRecipient($message);

    $render = fn (LanguageInterface $language): BroadcastContent =>
      $this->render($message, $campaign, $recipient, $language->getId());
    $langcode = $campaign->language()->getId();
    return $this->renderContext->withBaseUrl(
      $campaign->getBaseUrl(),
      fn (): BroadcastContent => $this->renderContext->run($langcode, $render),
    );
  }

  /* Rendering. */

  /**
   * Renders the mail of a campaign message inside the render context.
   *
   * The topic is loaded here, so its config translation applies.
   *
   * @throws \RuntimeException
   *   When the campaign's topic is gone or another build holds the lock.
   */
  protected function render(LettermintMessageInterface $message, CampaignInterface $campaign, ?UserInterface $recipient, string $langcode): BroadcastContent {

    $topic = $campaign->getTopic();
    if ($topic === NULL) {
      throw new \RuntimeException(sprintf('The topic of campaign %s of message %s is gone.', $campaign->id(), $message->id()));
    }

    $links = $this->loadLinks($message);
    if ($links === []) {
      $links = $this->selectOnce($message, $campaign, $recipient, $langcode);
    }

    $preferences_url = NULL;
    if ($recipient !== NULL && !$message->isTest()) {
      $preferences_url = $this->consentTokens
        ->preferencesUrl($recipient, $langcode);
    }
    $body = NULL;
    if ($campaign->getBody() !== '') {
      $body = [
        '#type' => 'processed_text',
        '#text' => $campaign->getBody(),
        '#format' => $campaign->getBodyFormat(),
      ];
    }
    $build = [
      '#theme' => 'lettermint_campaign_message',
      '#langcode' => $langcode,
      '#subject' => $campaign->getSubject(),
      '#preheader' => $campaign->getPreheader(),
      '#body' => $body,
      '#items' => $this->renderItems($links, $langcode),
      '#preferences_url' => $preferences_url,
    ];
    $html = (string) $this->renderer->renderInIsolation($build);

    $subject = $campaign->getSubject();
    if ($message->isTest()) {
      $subject = static::TEST_PREFIX . $subject;
    }
    $headers = [];
    if ($recipient !== NULL && !$message->isTest()) {
      $headers = $this->unsubscribeHeaders($recipient, $topic, $langcode);
    }
    return new BroadcastContent(
      from: $topic->getFrom(),
      subject: $subject,
      html: $html,
      text: $this->plainText($html),
      headers: $headers,
    );
  }

  /**
   * Gets the label, the stored URL and the teaser of each link.
   *
   * The label and the teaser come from the target entity as it is now, in
   * its translation of the campaign's language, the teaser from the promotion
   * that selected it. A target that is gone shows its stored URL, so the
   * message still renders the same links; it has no teaser, nor has a target
   * whose promotion plugin is gone.
   *
   * @param \Drupal\lettermint\Entity\LettermintMessageLinkInterface[] $links
   *   The links in message order.
   * @param string $langcode
   *   The campaign's language.
   *
   * @return list<array{label: string, url: string, subtitle: string|null, description: string|null, image_url: string|null}>
   *   The items of the template.
   */
  protected function renderItems(array $links, string $langcode): array {

    $promotions = [];
    $items = [];
    foreach ($links as $link) {
      $url = $link->getDestinationUrl();
      $target_type = (string) $link->getTargetType();
      $target = NULL;
      if ($this->entityTypeManager->hasDefinition($target_type)) {
        $target = $this->entityTypeManager
          ->getStorage($target_type)
          ->load($link->getTargetId());
      }

      $teaser = [
        'subtitle' => NULL,
        'description' => NULL,
        'image_url' => NULL,
      ];
      $plugin_id = (string) $link->get('plugin')->value;
      if ($target !== NULL) {
        $target = $this->entityRepository
          ->getTranslationFromContext($target, $langcode);
        $promotions[$plugin_id] ??= $this->loadPromotion($plugin_id);
        $teaser = $promotions[$plugin_id]?->teaser($target) ?? $teaser;
      }

      $label = $target?->label();
      $items[] = [
        'label' => $label === NULL ? $url : (string) $label,
        'url' => $url,
      ] + $teaser;
    }
    return $items;
  }

  /**
   * Loads a promotion plugin without settings, NULL when it is gone.
   */
  protected function loadPromotion(string $plugin_id): ?CampaignPromotionInterface {
    try {
      $plugin = $this->promotionManager->createInstance($plugin_id);
    }
    catch (PluginNotFoundException) {
      return NULL;
    }
    return $plugin instanceof CampaignPromotionInterface ? $plugin : NULL;
  }

  /**
   * Gets the one-click unsubscribe headers of a recipient.
   *
   * @return array<string, string>
   *   The List-Unsubscribe headers (RFC 8058), or none with the setting
   *   unsubscribe "hosted" or an unsubscribe URL that is not https.
   */
  protected function unsubscribeHeaders(UserInterface $recipient, TopicInterface $topic, string $langcode): array {

    $mode = $this->configFactory
      ->get('lettermint_campaign.settings')
      ->get('unsubscribe');
    if ($mode !== UnsubscribeMode::Own->value) {
      return [];
    }

    $url = $this->consentTokens->unsubscribeUrl($recipient, $topic, $langcode);
    if (!str_starts_with($url, 'https://')) {
      $this->logInsecureUrl($url);
      return [];
    }
    return [
      'List-Unsubscribe' => '<' . $url . '>',
      'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
    ];
  }

  /**
   * Converts the HTML of a mail into its plain-text part.
   *
   * The head is left out, so its title and styles don't end up in the text,
   * and so are the zero-width characters that templates pad the preheader
   * with. Links around nothing but images are left out too: core drops the
   * images, which leaves a bare footnote with the URL of the link next to
   * them. Core drops div and table tags without a line break, so they get
   * one; mail layouts such as MJML's are built from them. Core keeps the
   * link URLs as written in the HTML, so their entities are decoded: a
   * query's "&amp;" becomes "&".
   */
  protected function plainText(string $html): string {
    $body = preg_replace('#<head\b.*?</head>#is', '', $html) ?? $html;
    $body = preg_replace('#<a\b[^>]*>(\s*<img\b[^>]*>)+\s*</a>#i', '', $body) ?? $body;
    $body = preg_replace('#</?(div|table|tr|td|th)\b[^>]*>#i', '$0<br>', $body) ?? $body;
    $text = MailFormatHelper::htmlToText($body);
    $text = preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $text) ?? $text;
    $decode = static fn (array $match): string => Html::decodeEntities($match[0]);
    return preg_replace_callback('/^\[\d+\] \S+$/m', $decode, $text) ?? $text;
  }

  /* Selection. */

  /**
   * Writes the links of a message that has none, under the message's lock.
   *
   * The rows are checked again under the lock: a concurrent build may have
   * written them meanwhile.
   *
   * @return \Drupal\lettermint\Entity\LettermintMessageLinkInterface[]
   *   The links in message order.
   *
   * @throws \RuntimeException
   *   When another build holds the lock after a short wait.
   */
  protected function selectOnce(LettermintMessageInterface $message, CampaignInterface $campaign, ?UserInterface $recipient, string $langcode): array {

    $lock_name = 'lettermint_campaign_build:' . $message->id();
    $timeout = static::LOCK_TIMEOUT;
    if (!$this->lock->acquire($lock_name, $timeout)) {
      $still_locked = $this->lock->wait($lock_name, static::LOCK_WAIT);
      if ($still_locked || !$this->lock->acquire($lock_name, $timeout)) {
        throw new \RuntimeException(sprintf('Another build holds the lock of message %s.', $message->id()));
      }
    }

    try {
      $links = $this->loadLinks($message);
      if ($links === []) {
        $this->writeLinks($message, $campaign, $recipient, $langcode);
        $links = $this->loadLinks($message);
      }
      return $links;
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Selects the promoted entities and writes them as the message's links.
   *
   * Every promotion selects and gives the URLs of its entities before the
   * first row is written, so a promotion whose select() or url() throws
   * leaves no rows. A promotion whose plugin is gone is skipped. url() gets
   * the entity's translation in the campaign's language, so the stored URL
   * links to that translation.
   */
  protected function writeLinks(LettermintMessageInterface $message, CampaignInterface $campaign, ?UserInterface $recipient, string $langcode): void {

    $rows = [];
    foreach ($campaign->getPromotions() as $promotion) {
      $plugin_id = $promotion['plugin_id'];
      $settings = $promotion['settings'];
      try {
        $plugin = $this->promotionManager
          ->createInstance($plugin_id, $settings);
      }
      catch (PluginNotFoundException) {
        $this->logMissingPlugin($plugin_id, $campaign);
        continue;
      }
      if (!$plugin instanceof CampaignPromotionInterface) {
        $this->logMissingPlugin($plugin_id, $campaign);
        continue;
      }
      foreach ($plugin->select($campaign, $recipient, $settings) as $item) {
        $translation = $this->entityRepository
          ->getTranslationFromContext($item->entity, $langcode);
        $rows[] = [
          'message' => $message->id(),
          'destination_url' => $plugin->url($translation),
          'target_type' => $item->entity->getEntityTypeId(),
          'target_id' => (string) $item->entity->id(),
          'position' => count($rows) + 1,
          'reason' => $item->reason,
          'plugin' => $plugin->getPluginId(),
        ];
      }
    }

    $storage = $this->entityTypeManager->getStorage('lettermint_message_link');
    foreach ($rows as $row) {
      $storage->create($row)->save();
    }
  }

  /* Loading. */

  /**
   * Loads the campaign of the message's "campaign" tag.
   *
   * @throws \RuntimeException
   *   When the message has no such tag or the campaign is gone.
   */
  protected function loadCampaign(LettermintMessageInterface $message): CampaignInterface {
    $campaign_id = $message->getTag('campaign');
    $campaign = NULL;
    if ($campaign_id !== NULL && ctype_digit($campaign_id)) {
      $campaign = $this->entityTypeManager
        ->getStorage('lettermint_campaign')
        ->load($campaign_id);
    }
    if (!$campaign instanceof CampaignInterface) {
      throw new \RuntimeException(sprintf('The campaign of message %s is gone.', $message->id()));
    }
    return $campaign;
  }

  /**
   * Loads the message's user, NULL for a test address without one.
   */
  protected function loadRecipient(LettermintMessageInterface $message): ?UserInterface {
    $user_id = $message->getUserId();
    if ($user_id === NULL) {
      return NULL;
    }
    $user = $this->entityTypeManager->getStorage('user')->load($user_id);
    return $user instanceof UserInterface ? $user : NULL;
  }

  /**
   * Loads the link rows of the message in message order.
   *
   * @return \Drupal\lettermint\Entity\LettermintMessageLinkInterface[]
   *   The links.
   */
  protected function loadLinks(LettermintMessageInterface $message): array {

    $storage = $this->entityTypeManager->getStorage('lettermint_message_link');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('message', $message->id())
      ->sort('position')
      ->sort('id')
      ->execute();

    /** @var \Drupal\lettermint\Entity\LettermintMessageLinkInterface[] $links */
    $links = $storage->loadMultiple($ids);
    return array_values($links);
  }

  /* Logging. */

  /**
   * Logs a promotion that was skipped because its plugin is gone.
   */
  protected function logMissingPlugin(string $plugin_id, CampaignInterface $campaign): void {
    $this->logger
      ->warning('The promotion plugin @plugin of campaign @campaign no longer exists; it is skipped.', [
        '@plugin' => $plugin_id,
        '@campaign' => $campaign->id(),
      ]);
  }

  /**
   * Logs an unsubscribe URL that is not https, once per builder.
   *
   * Only the scheme and host are logged; the path holds the token.
   */
  protected function logInsecureUrl(string $url): void {
    if ($this->insecureUrlLogged) {
      return;
    }
    $this->insecureUrlLogged = TRUE;
    $base_url = parse_url($url, PHP_URL_SCHEME) . '://' . parse_url($url, PHP_URL_HOST);
    $this->logger
      ->warning('Campaign mails get no List-Unsubscribe headers, so Lettermint\'s hosted unsubscribe applies: the site\'s unsubscribe URL starts with @base_url instead of https. Run cron and the queue with the site\'s URL, such as drush cron --uri=https://example.org.', [
        '@base_url' => $base_url,
      ]);
  }

}
