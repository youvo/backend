<?php

namespace Drupal\Tests\lettermint_transactional\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_transactional\Service\TransactionalMessages;
use Drupal\lettermint_transactional_test\HeaderRecordingMail;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Lettermint mail plugin on a site without other mailers.
 */
#[Group('lettermint_transactional')]
#[RunTestsInSeparateProcesses]
class LettermintMailTest extends KernelTestBase {

  /**
   * The modules to enable.
   *
   * The test installs lettermint_transactional itself, so that its optional
   * outgoing route becomes the default like on a real site.
   *
   * @var string[]
   */
  protected static $modules = [
    'system',
    'user',
    'options',
    'lettermint',
    'lettermint_transactional_test',
  ];

  /**
   * Tests which mails the plugin tracks, and how it saves them.
   */
  public function testMailTracking(): void {

    $this->installConfig(['system', 'lettermint']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('lettermint_message');
    $this->installEntitySchema('lettermint_message_link');
    $this->container
      ->get('module_installer')
      ->install(['lettermint_transactional']);
    $this->config('system.site')->set('mail', 'site@example.org')->save();
    // Kernel tests override system.mail in settings, so the test does too.
    $GLOBALS['config']['system.mail']['interface']['default'] = 'lettermint';
    $this->setMailerHost('null', 'smtp.lettermint.co');
    $transport = $this->container->get('lettermint_transactional.transport');
    $this->assertTrue($transport->defaultIsLettermint());

    // A mail to one address through a Lettermint host is tracked and
    // accepted. Symfony's null transport sends nothing.
    $this->assertTrue($this->send('Kernel Test <kernel.accepted@example.org>'));
    $accepted_messages = $this->messagesTo('kernel.accepted@example.org');
    $this->assertCount(1, $accepted_messages);
    $accepted_message = reset($accepted_messages);
    $this->assertSame(LettermintMessageInterface::STATUS_ACCEPTED, $accepted_message->getStatus());
    $this->assertSame('lettermint_transactional_test-notice', $accepted_message->getTag('mail'));
    $headers = $this->container
      ->get('state')
      ->get(HeaderRecordingMail::STATE_KEY);
    $this->assertSame($accepted_message->uuid(), $headers[TransactionalMessages::METADATA_HEADER]);
    $this->assertSame('mail=lettermint_transactional_test-notice', $headers[TransactionalMessages::TAGS_HEADER]);

    // A mail the transport refuses is saved as failed. Core's plugin fails on
    // the unknown scheme.
    $this->setMailerHost('fail', 'smtp.lettermint.co');
    $this->assertFalse($this->send('kernel.failed@example.org'));
    $failed_messages = $this->messagesTo('kernel.failed@example.org');
    $this->assertCount(1, $failed_messages);
    $failed_message = reset($failed_messages);
    $this->assertSame(LettermintMessageInterface::STATUS_FAILED_TO_SEND, $failed_message->getStatus());

    // A mail through another host is not tracked.
    $this->setMailerHost('null', 'null');
    $this->assertTrue($this->send('kernel.other@example.org'));
    $this->assertSame([], $this->messagesTo('kernel.other@example.org'));

    // A mail with a Cc address is not tracked.
    $this->setMailerHost('null', 'smtp.lettermint.co');
    $this->assertTrue($this->send('kernel.cc@example.org', 'Copy <kernel.copy@example.org>'));
    $this->assertSame([], $this->messagesTo('kernel.cc@example.org'));
  }

  /**
   * Sets the scheme and host of the mailer DSN.
   */
  protected function setMailerHost(string $scheme, string $host): void {
    $GLOBALS['config']['system.mail']['mailer_dsn']['scheme'] = $scheme;
    $GLOBALS['config']['system.mail']['mailer_dsn']['host'] = $host;
    $this->container->get('config.factory')->reset('system.mail');
  }

  /**
   * Sends the test mail through Drupal's mail manager.
   *
   * @return bool
   *   Whether the mail plugin sent the mail.
   */
  protected function send(string $to, ?string $cc = NULL): bool {
    $params = $cc === NULL ? [] : ['cc' => $cc];
    $message = $this->container
      ->get('plugin.manager.mail')
      ->mail('lettermint_transactional_test', 'notice', $to, 'en', $params);
    return $message['result'];
  }

  /**
   * Loads the messages to an address.
   *
   * @return \Drupal\lettermint\Entity\LettermintMessageInterface[]
   *   The messages, keyed by ID.
   */
  protected function messagesTo(string $email): array {
    $ids = \Drupal::entityQuery('lettermint_message')
      ->accessCheck(FALSE)
      ->condition('email', $email)
      ->execute();
    return LettermintMessage::loadMultiple($ids);
  }

}
