<?php

namespace Drupal\Tests\lettermint_campaign\ExistingSite;

use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint_campaign\Entity\Subscription;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\lettermint_campaign\Hook\SubscriptionUserFormHooks;
use Drupal\Tests\lettermint_campaign\Traits\CampaignTestTrait;
use Drupal\Tests\youvo\Traits\MailInterceptTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the subscriptions component of the user edit form.
 */
#[Group('lettermint_campaign')]
class UserFormSubscriptionsTest extends ExistingSiteBase {

  use CampaignTestTrait;
  use MailInterceptTrait;
  use StringTranslationTrait;

  /**
   * A topic with double opt-in.
   */
  protected TopicInterface $doubleOptInTopic;

  /**
   * A topic without double opt-in.
   */
  protected TopicInterface $directTopic;

  /**
   * The component of the user's default form display before the test.
   *
   * @var array<string, mixed>|null
   */
  protected ?array $componentBefore;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {

    parent::setUp();
    $this->interceptMails();
    $this->doubleOptInTopic = $this->createCampaignTopic(['double_opt_in' => TRUE]);
    $this->directTopic = $this->createCampaignTopic();

    $form_display = EntityFormDisplay::load('user.user.default');
    $this->componentBefore = $form_display->getComponent(SubscriptionUserFormHooks::COMPONENT);
    $form_display->setComponent(SubscriptionUserFormHooks::COMPONENT, ['weight' => 10])
      ->save();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $form_display = EntityFormDisplay::load('user.user.default');
    if ($this->componentBefore === NULL) {
      $form_display->removeComponent(SubscriptionUserFormHooks::COMPONENT);
    }
    else {
      $form_display->setComponent(SubscriptionUserFormHooks::COMPONENT, $this->componentBefore);
    }
    $form_display->save();
    $this->deleteCampaignTopics();
    parent::tearDown();
  }

  /**
   * Tests who sees the component, and that the form display places it.
   */
  public function testComponentAccess(): void {

    $user = $this->createAwkwardUser();
    $staff = $this->createAwkwardUser(['administer lettermint subscriptions']);
    $other = $this->createAwkwardUser();
    $this->createSubscriptionRow($user, $this->directTopic, SubscriptionInterface::STATUS_SUBSCRIBED);

    [$own_form] = $this->buildUserForm($user, $user);
    $component = $own_form[SubscriptionUserFormHooks::COMPONENT];
    $this->assertSame(SubscriptionInterface::SOURCE_PROFILE, $component['#lettermint_source']);
    $this->assertTrue($component[$this->directTopic->id()]['#default_value']);
    $this->assertFalse($component[$this->doubleOptInTopic->id()]['#default_value']);

    [$staff_form] = $this->buildUserForm($user, $staff);
    $staff_source = $staff_form[SubscriptionUserFormHooks::COMPONENT]['#lettermint_source'];
    $this->assertSame(SubscriptionInterface::SOURCE_STAFF, $staff_source);

    // The form display adds the key of an unplaced extra field, without
    // access, so the boxes tell whether the component was added.
    [$other_form] = $this->buildUserForm($user, $other);
    $other_component = $other_form[SubscriptionUserFormHooks::COMPONENT] ?? [];
    $this->assertArrayNotHasKey($this->directTopic->id(), $other_component);

    EntityFormDisplay::load('user.user.default')
      ->removeComponent(SubscriptionUserFormHooks::COMPONENT)
      ->save();
    [$hidden_form] = $this->buildUserForm($user, $user);
    $hidden_component = $hidden_form[SubscriptionUserFormHooks::COMPONENT] ?? [];
    $this->assertArrayNotHasKey($this->directTopic->id(), $hidden_component);
  }

  /**
   * Tests that the user's own choices are saved as "profile".
   *
   * The double opt-in topic becomes pending with one confirmation mail.
   */
  public function testOwnChoicesAreSaved(): void {

    $user = $this->createAwkwardUser();
    $this->createSubscriptionRow($user, $this->directTopic, SubscriptionInterface::STATUS_SUBSCRIBED);

    $this->submitUserForm($user, $user, [$this->doubleOptInTopic]);

    $pending = $this->loadSubscription($user, $this->doubleOptInTopic);
    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $pending->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_PROFILE, $pending->getSource());
    $left = $this->loadSubscription($user, $this->directTopic);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $left->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_PROFILE, $left->getSource());
    $mails = array_filter($this->interceptedMails, static fn (array $mail) => $mail['to'] === [$user->getEmail()]);
    $this->assertCount(1, $mails);
  }

  /**
   * Tests that saving a form keeps a change made since it was opened.
   *
   * The form shows the direct topic as checked and is sent back like that,
   * but the user left the topic in the meantime.
   */
  public function testOldFormKeepsNewerChoice(): void {

    $user = $this->createAwkwardUser();
    $staff = $this->createAwkwardUser(['administer lettermint subscriptions']);
    $this->createSubscriptionRow($user, $this->directTopic, SubscriptionInterface::STATUS_SUBSCRIBED);
    $leave = fn () => $this->container
      ->get('lettermint_campaign.subscription_manager')
      ->unsubscribe($user, $this->directTopic, SubscriptionInterface::SOURCE_UNSUBSCRIBE);

    $this->submitUserForm($user, $staff, [$this->directTopic], $leave);
    $warnings = $this->container->get('messenger')->messagesByType('warning');
    $message = (string) $this->t('The choice for %topic has changed since this page was opened, so it was left as it is.', [
      '%topic' => $this->directTopic->label(),
    ]);
    $this->assertContains($message, array_map('strval', $warnings));

    $subscription = $this->loadSubscription($user, $this->directTopic);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $subscription->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_UNSUBSCRIBE, $subscription->getSource());
  }

  /**
   * Tests that a staff member's choices for another user are saved as staff.
   */
  public function testStaffChoicesAreSaved(): void {

    $user = $this->createAwkwardUser();
    $staff = $this->createAwkwardUser(['administer lettermint subscriptions']);

    $this->submitUserForm($user, $staff, [$this->directTopic]);

    $subscription = $this->loadSubscription($user, $this->directTopic);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $subscription->getStatus());
    $this->assertSame(SubscriptionInterface::SOURCE_STAFF, $subscription->getSource());
    $this->assertNull(Subscription::loadByUserAndTopic((int) $user->id(), (string) $this->doubleOptInTopic->id()));
  }

  /**
   * Tests that each box shows the topic's consent text, escaped.
   */
  public function testConsentTextShown(): void {

    $consent_text = 'Ich willige ein <b>&amp; "zu"</b>';
    $this->directTopic->set('consent_text', $consent_text)->save();
    $user = $this->createAwkwardUser();

    [$form] = $this->buildUserForm($user, $user);
    $box = $form[SubscriptionUserFormHooks::COMPONENT][$this->directTopic->id()];
    $html = (string) $this->container
      ->get('renderer')
      ->renderInIsolation($box);
    $this->assertStringContainsString(Html::escape($consent_text), $html);
    $this->assertStringNotContainsString('<b>&amp;', $html);
  }

  /**
   * Tests that only staff see the consent history, with every revision.
   */
  public function testConsentHistory(): void {

    $user = $this->createAwkwardUser();
    $staff = $this->createAwkwardUser(['administer lettermint subscriptions']);
    $topic = $this->directTopic;
    $manager = $this->container
      ->get('lettermint_campaign.subscription_manager');
    $manager->subscribe($user, $topic, SubscriptionInterface::SOURCE_STAFF);
    $manager->unsubscribe($user, $topic, SubscriptionInterface::SOURCE_PROFILE);
    $this->markEntityForCleanup($this->loadSubscription($user, $topic));

    [$staff_form] = $this->buildUserForm($user, $staff);
    $history = $staff_form[SubscriptionUserFormHooks::COMPONENT]['consent-history'];
    $rows = $history['table']['#rows'];
    $this->assertCount(2, $rows);
    $this->assertSame($topic->label(), $rows[0][1]);
    $this->assertSame(SubscriptionInterface::STATUS_SUBSCRIBED, $rows[0][2]);
    $this->assertSame(SubscriptionInterface::SOURCE_STAFF, $rows[0][3]);
    $this->assertNotSame('', $rows[0][5]);
    $this->assertSame(SubscriptionInterface::STATUS_UNSUBSCRIBED, $rows[1][2]);
    $this->assertSame(SubscriptionInterface::SOURCE_PROFILE, $rows[1][3]);

    [$own_form] = $this->buildUserForm($user, $user);
    $own_component = $own_form[SubscriptionUserFormHooks::COMPONENT];
    $this->assertArrayHasKey($topic->id(), $own_component);
    $this->assertArrayNotHasKey('consent-history', $own_component);
  }

  /**
   * Builds the user's edit form as another user.
   *
   * @return array{0: array<string, mixed>, 1: \Drupal\Core\Form\FormStateInterface}
   *   The form and its state.
   */
  protected function buildUserForm(UserInterface $user, UserInterface $editor): array {
    $form_object = $this->container
      ->get('entity_type.manager')
      ->getFormObject('user', 'default')
      ->setEntity($user);
    $form_state = new FormState();
    $account_switcher = $this->container->get('account_switcher');
    $account_switcher->switchTo($editor);
    try {
      $form = $this->container
        ->get('form_builder')
        ->buildForm($form_object, $form_state);
    }
    finally {
      $account_switcher->switchBack();
    }
    return [$form, $form_state];
  }

  /**
   * Runs the component's submit handler with topics checked.
   *
   * The user form's own validation and save are not part of this; the
   * handler runs after them.
   *
   * @param \Drupal\user\UserInterface $user
   *   The user whose form is submitted.
   * @param \Drupal\user\UserInterface $editor
   *   The user who submits it.
   * @param \Drupal\lettermint_campaign\Entity\TopicInterface[] $checked
   *   The checked topics.
   * @param \Closure|null $meanwhile
   *   Runs between the build and the submit of the form.
   */
  protected function submitUserForm(UserInterface $user, UserInterface $editor, array $checked, ?\Closure $meanwhile = NULL): void {

    [$form, $form_state] = $this->buildUserForm($user, $editor);
    $submit_handlers = $form['actions']['submit']['#submit'];
    $this->assertSame([SubscriptionUserFormHooks::class, 'submitSubscriptions'], end($submit_handlers));

    if ($meanwhile !== NULL) {
      $meanwhile();
    }

    $component = $form[SubscriptionUserFormHooks::COMPONENT];
    $values = ['shown-topics' => $component['shown-topics']['#default_value']];
    foreach ($checked as $topic) {
      $values[$topic->id()] = 1;
    }
    $this->assertInstanceOf(FormStateInterface::class, $form_state);
    $form_state->setValue(SubscriptionUserFormHooks::COMPONENT, $values);
    $account_switcher = $this->container->get('account_switcher');
    $account_switcher->switchTo($editor);
    try {
      SubscriptionUserFormHooks::submitSubscriptions($form, $form_state);
    }
    finally {
      $account_switcher->switchBack();
    }
    foreach ([$this->directTopic, $this->doubleOptInTopic] as $topic) {
      $subscription = Subscription::loadByUserAndTopic((int) $user->id(), (string) $topic->id());
      if ($subscription !== NULL) {
        $this->markEntityForCleanup($subscription);
      }
    }
  }

  /**
   * Loads a user's subscription to a topic.
   */
  protected function loadSubscription(UserInterface $user, TopicInterface $topic): SubscriptionInterface {
    $subscription = Subscription::loadByUserAndTopic((int) $user->id(), (string) $topic->id());
    $this->assertInstanceOf(SubscriptionInterface::class, $subscription);
    return $subscription;
  }

}
