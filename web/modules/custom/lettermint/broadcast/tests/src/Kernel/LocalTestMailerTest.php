<?php

namespace Drupal\Tests\lettermint_broadcast\Kernel;

use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\lettermint_broadcast\Service\LocalTestMailer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the local test mail through core's mail system, without a mailer.
 */
#[Group('lettermint_broadcast')]
#[RunTestsInSeparateProcesses]
class LocalTestMailerTest extends KernelTestBase {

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
  ];

  /**
   * Tests that a message is sent with its sender, subject and body.
   */
  public function testSend(): void {

    $this->installConfig(['system']);
    $this->config('system.site')->set('mail', 'site@example.org')->save();
    $mailer = $this->container->get('lettermint_broadcast.local_test_mailer');
    $this->assertInstanceOf(LocalTestMailer::class, $mailer);

    $mailer->send('Broadcast Test <broadcast@example.org>', ['a@example.org', 'b@example.org'], 'Kernel subject', '<p>The <b>HTML</b> body</p>', 'The text body');
    $mailer->send('broadcast@example.org', ['c@example.org'], 'HTML only', '<p>Only HTML</p>', NULL);

    $mails = $this->getMails();
    $this->assertCount(2, $mails);
    $this->assertSame('lettermint_broadcast_local_test', $mails[0]['id']);
    $this->assertSame('a@example.org, b@example.org', $mails[0]['to']);
    $this->assertSame('Broadcast Test <broadcast@example.org>', $mails[0]['headers']['From']);
    $this->assertSame('Kernel subject', $mails[0]['subject']);
    $this->assertStringContainsString('The text body', $mails[0]['body']);
    $this->assertStringNotContainsString('HTML', $mails[0]['body']);
    $this->assertSame('broadcast@example.org', $mails[1]['headers']['From']);
    $this->assertStringContainsString('Only HTML', $mails[1]['body']);
  }

}
