<?php

namespace Drupal\Tests\lettermint_checks\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint_checks\Service\CheckMailer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the check mail through core's mail system, without a mailer module.
 */
#[Group('lettermint_checks')]
#[RunTestsInSeparateProcesses]
class CheckMailerTest extends KernelTestBase {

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
   * Tests that a check mail becomes a tagged test message.
   */
  public function testSendCheck(): void {

    $this->installConfig(['system', 'lettermint']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('lettermint_message');
    $this->installEntitySchema('lettermint_message_link');
    $this->container
      ->get('module_installer')
      ->install(['lettermint_transactional', 'lettermint_checks']);
    $this->config('system.site')->set('mail', 'site@example.org')->save();
    // Kernel tests override system.mail in settings, so the test does too.
    $GLOBALS['config']['system.mail']['interface']['default'] = 'lettermint';
    $GLOBALS['config']['system.mail']['mailer_dsn']['scheme'] = 'null';
    $GLOBALS['config']['system.mail']['mailer_dsn']['host'] = 'smtp.lettermint.co';
    $this->container->get('config.factory')->reset('system.mail');
    $mailer = $this->container->get('lettermint_checks.check_mailer');
    $this->assertInstanceOf(CheckMailer::class, $mailer);

    $address = 'Check.Kernel+Run@Example.org';
    $this->assertTrue($mailer->sendCheck($address, 'kernel-run', 'transactional_delivered'));

    $ids = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_message')
      ->getQuery()
      ->accessCheck(FALSE)
      ->execute();
    $messages = LettermintMessage::loadMultiple($ids);
    $this->assertCount(1, $messages);
    $message = reset($messages);
    $this->assertTrue($message->isTest());
    $this->assertSame('kernel-run', $message->getTag('check'));
    $this->assertSame('transactional_delivered', $message->getTag('check_scenario'));
  }

}
