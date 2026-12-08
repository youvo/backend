<?php

namespace Drupal\Tests\lettermint_campaign\Kernel;

use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\lettermint_campaign\Entity\Topic;
use Drupal\lettermint_campaign\Service\ConfirmationMailer;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the confirmation mail through core's mail system, without a mailer.
 */
#[Group('lettermint_campaign')]
#[RunTestsInSeparateProcesses]
class ConfirmationMailerTest extends KernelTestBase {

  use AssertMailTrait;

  /**
   * The modules to enable.
   *
   * @var string[]
   */
  protected static $modules = [
    'system',
    'user',
    'options',
    'lettermint',
    'lettermint_broadcast',
    'lettermint_campaign',
  ];

  /**
   * Tests the confirmation mail and its reminder.
   */
  public function testSendConfirmation(): void {

    $this->installConfig(['system']);
    $this->installEntitySchema('user');
    $this->config('system.site')->set('mail', 'site@example.org')->save();
    $user = User::create([
      'name' => 'kernel_subscriber',
      'mail' => 'Kernel.Subscriber+topic@example.org',
    ]);
    $user->save();
    $topic = Topic::create([
      'id' => 'kernel_topic',
      'label' => 'News & "Updates"',
    ]);
    $mailer = $this->container->get('lettermint_campaign.confirmation_mailer');
    $this->assertInstanceOf(ConfirmationMailer::class, $mailer);
    $confirm_url = 'https://example.org/subscription/confirm/kernel-token';

    $this->assertTrue($mailer->sendConfirmation($user, $topic, $confirm_url, FALSE));
    $mails = $this->getMails();
    $this->assertCount(1, $mails);
    $this->assertSame('lettermint_campaign_confirmation', $mails[0]['id']);
    $this->assertSame('Kernel.Subscriber+topic@example.org', $mails[0]['to']);
    $this->assertSame('Please confirm your subscription to News & "Updates"', $mails[0]['subject']);
    $this->assertStringContainsString('Thank you for subscribing to News & "Updates".', $mails[0]['body']);
    $this->assertStringContainsString($confirm_url, $mails[0]['body']);
    $this->assertStringContainsString('If you did not subscribe, ignore this mail.', $mails[0]['body']);

    $this->assertTrue($mailer->sendConfirmation($user, $topic, $confirm_url, TRUE));
    $mails = $this->getMails();
    $this->assertCount(2, $mails);
    $this->assertSame('lettermint_campaign_reminder', $mails[1]['id']);
    $this->assertSame('Reminder: please confirm your subscription to News & "Updates"', $mails[1]['subject']);
    $this->assertStringContainsString('You have not confirmed your subscription to News & "Updates" yet.', $mails[1]['body']);
    $this->assertStringContainsString($confirm_url, $mails[1]['body']);
  }

}
