<?php

namespace Drupal\Tests\youvo_lettermint\ExistingSite;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lettermint_campaign\Entity\SubscriptionInterface;
use Drupal\lettermint_campaign\Entity\Topic;
use Drupal\lettermint_campaign\Entity\TopicInterface;
use Drupal\Tests\lettermint_campaign\Traits\CampaignTestTrait;
use Drupal\Tests\youvo\Traits\MailInterceptTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests that the public Lettermint forms keep their buttons in the page.
 */
#[Group('youvo_lettermint')]
class PublicFormsTest extends ExistingSiteBase {

  use CampaignTestTrait;
  use MailInterceptTrait;
  use StringTranslationTrait;

  /**
   * Starts intercepting the mails.
   */
  protected function setUp(): void {
    parent::setUp();
    $this->interceptMails();
  }

  /**
   * A recipient without the admin toolbar sees the buttons below the text.
   */
  public function testButtonsStayInThePage(): void {

    $user = $this->createAwkwardUser();
    $subscription = $this->subscribe($user);
    $tokens = $this->container->get('lettermint_campaign.consent_tokens');

    $email = (string) $user->getEmail();
    $confirm_token = $tokens->confirmationToken($subscription, $email);
    $this->drupalGet('/lettermint/confirm/' . $confirm_token);
    $this->assertSession()
      ->buttonExists((string) $this->t('Confirm subscription'));
    $this->assertNoStickyActions();

    $this->drupalGet('/lettermint/preferences/' . $tokens->preferencesToken($user));
    $this->assertSession()->buttonExists((string) $this->t('Save'));
    $this->assertNoStickyActions();
  }

  /**
   * Staff confirm a subscription of theirs while logged in.
   */
  public function testStaffConfirm(): void {

    $staff = $this->createAwkwardUser();
    $staff->addRole('supervisor');
    $staff->save();
    $subscription = $this->subscribe($staff);
    $email = (string) $staff->getEmail();
    $token = $this->container
      ->get('lettermint_campaign.consent_tokens')
      ->confirmationToken($subscription, $email);

    $this->drupalLogin($staff);
    $this->drupalGet('/lettermint/confirm/' . $token);
    $this->submitForm([], (string) $this->t('Confirm subscription'));
    $this->assertSession()->statusCodeEquals(200);
    $confirmed = $this->t('Your subscription to %topic is confirmed.', [
      '%topic' => $subscription->getTopic()->label(),
    ]);
    $this->assertSession()->pageTextContains(strip_tags((string) $confirmed));
  }

  /**
   * Subscribes a user to the site's newsletter, which asks for confirmation.
   */
  protected function subscribe(UserInterface $user): SubscriptionInterface {

    $topic = Topic::load('newsletter');
    $this->assertInstanceOf(TopicInterface::class, $topic);
    $subscription = $this->container
      ->get('lettermint_campaign.subscription_manager')
      ->subscribe($user, $topic, SubscriptionInterface::SOURCE_PROFILE);
    $this->markEntityForCleanup($subscription);

    $this->assertSame(SubscriptionInterface::STATUS_PENDING, $subscription->getStatus());
    return $subscription;
  }

  /**
   * Asserts that Gin left the form actions below the fields.
   */
  protected function assertNoStickyActions(): void {
    $this->assertSession()
      ->elementNotExists('css', 'form.gin--has-sticky-form-actions');
    $this->assertSession()
      ->elementNotExists('css', '.gin-sticky-form-actions');
  }

}
