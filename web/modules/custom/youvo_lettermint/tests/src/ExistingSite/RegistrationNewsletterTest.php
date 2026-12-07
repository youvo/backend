<?php

namespace Drupal\Tests\youvo_lettermint\ExistingSite;

use Behat\Mink\Driver\BrowserKitDriver;
use Drupal\Component\Serialization\Json;
use Drupal\creatives\Entity\Creative;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Service\SubscriptionManager;
use Drupal\Tests\lettermint_campaign\Traits\CampaignTestTrait;
use Drupal\Tests\youvo\Traits\MailInterceptTrait;
use Drupal\Tests\youvo\Traits\RequestTrait;
use Drupal\user\OneTimeAuthentication;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the newsletter subscriptions of the creative sign-up.
 */
#[Group('youvo_lettermint')]
class RegistrationNewsletterTest extends ExistingSiteBase {

  use CampaignTestTrait;
  use MailInterceptTrait;
  use RequestTrait;

  /**
   * The flood event of the registration endpoint.
   */
  protected const string FLOOD_EVENT = 'creatives.register';

  /**
   * The IP address of the test requests.
   */
  protected const string IP = '127.0.0.1';

  /**
   * The start of the mail paragraph that names the topics.
   */
  protected const string TOPICS_PARAGRAPH = 'Du hast Dich außerdem für folgende Newsletter angemeldet:';

  /**
   * A password the policies accept.
   */
  protected const string PASSWORD = 'Lange-Passphrase-7';

  /**
   * Starts intercepting the mails.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->interceptMails();
  }

  /**
   * Deletes the topics and the flood entries of the requests.
   */
  protected function tearDown(): void {
    $this->deleteCampaignTopics();
    $this->container->get('flood')->clear(static::FLOOD_EVENT, static::IP);
    parent::tearDown();
  }

  /**
   * The newsletter flag subscribes to every topic, pending until the link.
   */
  public function testNewsletterSubscribesAndMailNamesTopics(): void {

    $topic = $this->createCampaignTopic();
    $mail = $this->randomMail();

    $response = $this->postRegistration($mail, TRUE);
    $creative = $this->loadCreativeByMail($mail);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertInstanceOf(Creative::class, $creative);

    $subscriptions = $this->loadSubscriptions($creative);
    $this->assertArrayHasKey($topic->id(), $subscriptions);
    foreach ($subscriptions as $subscription) {
      $this->assertSame(SubscriptionInterface::STATUS_PENDING, $subscription->getStatus());
      $this->assertSame(SubscriptionInterface::SOURCE_REGISTRATION, $subscription->getSource());
    }

    // Only the registration mail, no confirmation mail of a topic.
    $this->assertCount(1, $this->interceptedMails);
    $this->assertSame([$mail], $this->interceptedMails[0]['to']);
    $this->assertSame('mailer.user.register_creative', $this->interceptedMails[0]['tag']);
    $html = $this->interceptedMails[0]['html'];
    $this->assertStringContainsString(static::TOPICS_PARAGRAPH, $html);
    $this->assertStringContainsString((string) $topic->label(), $html);
  }

  /**
   * Without the newsletter flag, or with FALSE, nothing is subscribed.
   */
  public function testWithoutNewsletter(): void {

    $this->createCampaignTopic();

    foreach ([NULL, FALSE] as $newsletter) {
      $this->interceptedMails = [];
      $mail = $this->randomMail();
      $response = $this->postRegistration($mail, $newsletter);
      $creative = $this->loadCreativeByMail($mail);
      $this->assertSame(200, $response->getStatusCode());
      $this->assertInstanceOf(Creative::class, $creative);
      $this->assertSame([], $this->loadSubscriptions($creative));
      $this->assertCount(1, $this->interceptedMails);
      $html = $this->interceptedMails[0]['html'];
      $this->assertStringNotContainsString(static::TOPICS_PARAGRAPH, $html);
    }
  }

  /**
   * A newsletter value that is not a boolean is refused before any account.
   */
  public function testInvalidNewsletter(): void {

    $mail = $this->randomMail();

    $response = $this->postRegistration($mail, 'yes');
    $creative = $this->loadCreativeByMail($mail);

    $this->assertSame(400, $response->getStatusCode());
    $this->assertSame('newsletter', Json::decode($response->getContent())['field']);
    $this->assertNull($creative);
    $this->assertSame([], $this->interceptedMails);
  }

  /**
   * Setting the password through the one-time link confirms the newsletters.
   */
  public function testCompletingSignUpConfirms(): void {

    $topic = $this->createCampaignTopic();
    $creative = $this->createPendingCreative();

    $this->completeSignUp($creative, $this->registrationHash($creative));
    $location = $this->getSession()->getResponseHeader('Location');
    $this->assertStringContainsString('/auth/login', (string) $location);

    $subscription = $this->loadSubscriptions($creative)[$topic->id()];
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $subscription->getStatus());
  }

  /**
   * A link with a wrong hash confirms nothing.
   */
  public function testWrongHashConfirmsNothing(): void {

    $topic = $this->createCampaignTopic();
    $creative = $this->createPendingCreative();

    $this->completeSignUp($creative, 'wrong-hash');
    $location = $this->getSession()->getResponseHeader('Location');
    $this->assertStringNotContainsString('/auth/login', (string) $location);

    $subscription = $this->loadSubscriptions($creative)[$topic->id()];
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $subscription->getStatus());
  }

  /* Registration requests. */

  /**
   * Posts a registration from the test IP address.
   *
   * @param string $mail
   *   The address of the new creative.
   * @param mixed $newsletter
   *   The newsletter attribute, or NULL to leave it out.
   */
  protected function postRegistration(string $mail, mixed $newsletter): Response {

    $attributes = [
      'mail' => $mail,
      'name' => 'Test ' . $this->randomMachineName(),
      'city' => 'Berlin',
    ];
    if ($newsletter !== NULL) {
      $attributes['newsletter'] = $newsletter;
    }
    $body = Json::encode([
      'data' => [
        'attributes' => $attributes,
        'relationships' => [
          'skills' => ['data' => [['id' => $this->skillUuid()]]],
        ],
      ],
    ]);

    $server = ['REMOTE_ADDR' => static::IP];
    $request = Request::create('/api/users/register/creative', 'POST', [], [], [], $server, $body);
    $request->headers->set('Content-Type', 'application/json');
    $response = $this->doRequest($request);

    // Mark the new account for cleanup before any assertion.
    $creative = $this->loadCreativeByMail($mail);
    if ($creative !== NULL) {
      $this->markEntityForCleanup($creative);
    }
    return $response;
  }

  /**
   * Gets the UUID of a skill of the site.
   */
  protected function skillUuid(): string {
    $storage = $this->container
      ->get('entity_type.manager')
      ->getStorage('taxonomy_term');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('vid', 'skills')
      ->range(0, 1)
      ->execute();
    $this->assertNotEmpty($ids);
    return $storage->load(reset($ids))->uuid();
  }

  /* Sign-up completion. */

  /**
   * Creates an active creative with pending registration subscriptions.
   */
  protected function createPendingCreative(): Creative {
    $creative = Creative::create([
      'name' => $this->randomMachineName(),
      'field_name' => $this->randomMachineName(),
      'mail' => $this->randomMail(),
      'pass' => 'password',
      'status' => 1,
    ]);
    $creative->addRole('creative');
    $creative->save();
    $this->markEntityForCleanup($creative);
    $this->container
      ->get(SubscriptionManager::class)
      ->subscribeAll($creative, SubscriptionInterface::SOURCE_REGISTRATION);
    return $creative;
  }

  /**
   * Generates the hash of the registration link for the current time.
   */
  protected function registrationHash(Creative $creative): string {
    $timestamp = $this->container->get('datetime.time')->getCurrentTime();
    return $this->container
      ->get(OneTimeAuthentication::class)
      ->generateHmac($creative, $timestamp);
  }

  /**
   * Opens the registration link and sets a password.
   *
   * The valid submit redirects to the app, which the browser must not follow.
   */
  protected function completeSignUp(Creative $creative, string $hash): void {

    $timestamp = $this->container->get('datetime.time')->getCurrentTime();
    $path = '/register/' . $creative->id() . '/' . $timestamp . '/' . $hash;
    $this->drupalGet($path);
    $this->assertSession()->fieldExists('password[pass1]');

    $driver = $this->getSession()->getDriver();
    $this->assertInstanceOf(BrowserKitDriver::class, $driver);
    $client = $driver->getClient();
    $client->followRedirects(FALSE);
    $client->followMetaRefresh(FALSE);
    $page = $this->getSession()->getPage();
    $page->fillField('password[pass1]', static::PASSWORD);
    $page->fillField('password[pass2]', static::PASSWORD);
    $page->pressButton('Passwort speichern und weiter');
    $client->followRedirects(TRUE);
    $client->followMetaRefresh(TRUE);
  }

  /* Lookups. */

  /**
   * Loads the subscriptions of a creative, keyed by topic ID.
   *
   * @return \Drupal\lettermint_campaign\Entity\SubscriptionInterface[]
   *   The subscriptions.
   */
  protected function loadSubscriptions(Creative $creative): array {
    $storage = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_subscription');
    $storage->resetCache();
    $subscriptions = [];
    $rows = $storage->loadByProperties(['user' => $creative->id()]);
    foreach ($rows as $subscription) {
      if ($subscription instanceof SubscriptionInterface) {
        $subscriptions[$subscription->getTopicId()] = $subscription;
      }
    }
    return $subscriptions;
  }

  /**
   * Loads the creative with an address.
   */
  protected function loadCreativeByMail(string $mail): ?Creative {
    $users = $this->container
      ->get('entity_type.manager')
      ->getStorage('user')
      ->loadByProperties(['mail' => $mail]);
    $creative = reset($users);
    return $creative instanceof Creative ? $creative : NULL;
  }

  /**
   * Generates a random lowercase address.
   */
  protected function randomMail(): string {
    return strtolower($this->randomMachineName(12)) . '@example.com';
  }

}
