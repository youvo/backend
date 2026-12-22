<?php

namespace Drupal\Tests\lettermint\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint\EventSubscriber\MessageAccumulatorSubscriber;
use Drupal\lettermint_broadcast\Service\BroadcastQueue;
use Drupal\lettermint_broadcast\Service\LocalTestMailer;
use Drupal\lettermint_campaign\Entity\Topic;
use Drupal\lettermint_campaign\Service\ConfirmationMailer;
use Drupal\lettermint_checks\Service\CheckMailer;
use Drupal\lettermint_checks\Service\CheckMailerInterface;
use Drupal\lettermint_transactional\Service\TransactionalMessages;
use Drupal\lettermint_transactional_test\RecordingMail;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the Lettermint module works without other custom modules.
 */
#[Group('lettermint')]
#[RunTestsInSeparateProcesses]
class LettermintModulesKernelTest extends KernelTestBase {

  use AssertMailTrait;

  /**
   * The modules to enable.
   *
   * The test installs lettermint_transactional itself, so that its optional
   * config and hook_modules_installed() run like on a real site.
   *
   * @var string[]
   */
  protected static $modules = [
    'system',
    'user',
    'options',
    'filter',
    'lettermint',
    'lettermint_transactional_test',
  ];

  /**
   * Tests that the module installs alone.
   */
  public function testModulesInstallAlone(): void {

    $this->installConfig(['lettermint']);
    $events = $this->config('lettermint.settings')->get('webhook.events');
    $this->assertCount(13, $events);
    $sent = $this->container->get('lettermint.webhook_config')->getEvents();
    $this->assertCount(13, $sent);

    $this->installEntitySchema('user');
    $this->installEntitySchema('lettermint_message');
    $this->installEntitySchema('lettermint_message_link');
    // The module installer installs the optional outgoing route and then
    // makes it the default.
    $module_installer = $this->container->get('module_installer');
    $module_installer->install([
      'lettermint_broadcast',
      'lettermint_campaign',
      'lettermint_checks',
      'lettermint_transactional',
    ]);
    $this->assertSame('outgoing', LettermintRoute::loadDefault()?->id());
    $container = $this->container;
    $this->assertTrue($container->has('plugin.manager.lettermint_broadcast_builder'));
    $queue = $container->get('lettermint_broadcast.queue');
    $this->assertInstanceOf(BroadcastQueue::class, $queue);
    $worker_manager = $container->get('plugin.manager.queue_worker');
    $this->assertTrue($worker_manager->hasDefinition(BroadcastQueue::QUEUE));
    $entity_type_manager = \Drupal::entityTypeManager();
    $this->assertNotNull($entity_type_manager->getDefinition('lettermint_topic'));
    $this->assertNotNull($entity_type_manager->getDefinition('lettermint_subscription'));
    $this->assertNotNull($entity_type_manager->getDefinition('lettermint_campaign'));
    $audience_manager = $container->get('plugin.manager.lettermint_campaign_audience');
    $this->assertTrue($audience_manager->hasDefinition('topic_subscribers'));
    $this->assertTrue($container->has('plugin.manager.lettermint_campaign_promotion'));
    // The mails go through core's mail manager. Core's test mail collector
    // reads the wording, the Lettermint plugin tracks the transactional mail.
    $this->installConfig(['system']);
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
    $confirmation_mailer = $container->get('lettermint_campaign.confirmation_mailer');
    $this->assertInstanceOf(ConfirmationMailer::class, $confirmation_mailer);
    $confirm_url = 'https://example.org/subscription/confirm/kernel-token';
    $this->assertTrue($confirmation_mailer->sendConfirmation($user, $topic, $confirm_url, FALSE));
    $this->assertTrue($confirmation_mailer->sendConfirmation($user, $topic, $confirm_url, TRUE));

    $local_test_mailer = $container->get('lettermint_broadcast.local_test_mailer');
    $this->assertInstanceOf(LocalTestMailer::class, $local_test_mailer);
    $local_test_mailer->send('Broadcast Test <broadcast@example.org>', ['a@example.org', 'b@example.org'], 'Kernel subject', '<p>The <b>HTML</b> body</p>', 'The text body');
    $local_test_mailer->send('broadcast@example.org', ['c@example.org'], 'HTML only', '<p>Only HTML</p>', NULL);

    $mails = $this->getMails();
    $this->assertCount(4, $mails);
    $this->assertSame('lettermint_campaign_subscription.confirmation', $mails[0]['id']);
    $this->assertSame('Kernel.Subscriber+topic@example.org', $mails[0]['to']);
    $this->assertSame('Please confirm your subscription to News & "Updates"', $mails[0]['subject']);
    $this->assertStringContainsString('Thank you for subscribing to News & "Updates".', $mails[0]['body']);
    $this->assertStringContainsString($confirm_url, $mails[0]['body']);
    $this->assertSame('lettermint_campaign_subscription.reminder', $mails[1]['id']);
    $this->assertSame('Reminder: please confirm your subscription to News & "Updates"', $mails[1]['subject']);
    $this->assertStringContainsString('You have not confirmed your subscription to News & "Updates" yet.', $mails[1]['body']);
    $this->assertStringContainsString($confirm_url, $mails[1]['body']);
    $this->assertSame('lettermint_broadcast_local_test', $mails[2]['id']);
    $this->assertSame('a@example.org, b@example.org', $mails[2]['to']);
    $this->assertSame('Broadcast Test <broadcast@example.org>', $mails[2]['headers']['From']);
    $this->assertSame('Kernel subject', $mails[2]['subject']);
    $this->assertStringContainsString('The text body', $mails[2]['body']);
    $this->assertStringNotContainsString('HTML', $mails[2]['body']);
    $this->assertSame('broadcast@example.org', $mails[3]['headers']['From']);
    $this->assertStringContainsString('Only HTML', $mails[3]['body']);

    // The transport check asks the mail manager which plugin sends a mail:
    // the Lettermint plugin, as default or for the module, and a Lettermint
    // host. Kernel tests override system.mail in settings, so the test does
    // too. Symfony's null transport ignores the host and sends nothing.
    $transport = $container->get('lettermint_transactional.transport');
    $this->setMailerHost('null', 'smtp.lettermint.co');
    $this->assertFalse($transport->sendsThroughLettermint('lettermint_checks', CheckMailerInterface::KEY));
    $GLOBALS['config']['system.mail']['interface']['lettermint_checks'] = 'lettermint';
    $this->setMailerHost('null', 'smtp.lettermint.co');
    $this->assertTrue($transport->sendsThroughLettermint('lettermint_checks', CheckMailerInterface::KEY));
    $this->assertFalse($transport->sendsThroughLettermint('lettermint_campaign', 'subscription.confirmation'));
    unset($GLOBALS['config']['system.mail']['interface']['lettermint_checks']);
    $GLOBALS['config']['system.mail']['interface']['default'] = 'lettermint';
    $this->setMailerHost('null', 'smtp.lettermint.co');
    $this->assertTrue($transport->sendsThroughLettermint('lettermint_campaign', 'subscription.confirmation'));

    // A mail to one address through a Lettermint host is tracked, accepted
    // and sent with the Lettermint headers.
    $this->assertTrue($this->send('Kernel Test <Kernel.Mail+tag@example.org>'));
    $accepted_messages = $this->messagesTo('Kernel.Mail+tag@example.org');
    $this->assertCount(1, $accepted_messages);
    $accepted_message = reset($accepted_messages);
    $this->assertSame(LettermintMessageInterface::STATUS_ACCEPTED, $accepted_message->getStatus());
    $this->assertSame('lettermint_transactional_test-notice', $accepted_message->getTag('mail'));
    $headers = $this->recordedMail()['headers'];
    $this->assertSame($accepted_message->uuid(), $headers[TransactionalMessages::METADATA_HEADER]);
    $this->assertSame('mail=lettermint_transactional_test-notice', $headers[TransactionalMessages::TAGS_HEADER]);
    $this->assertNotSame('', $accepted_message->getRouteSlug());
    $this->assertSame($accepted_message->getRouteSlug(), $headers[TransactionalMessages::ROUTE_HEADER]);
    $track_opens = $headers[TransactionalMessages::TRACK_OPENS_HEADER] ?? NULL;
    $this->assertSame($accepted_message->tracksOpens() ? NULL : 'false', $track_opens);
    $track_clicks = $headers[TransactionalMessages::TRACK_CLICKS_HEADER] ?? NULL;
    $this->assertSame($accepted_message->tracksClicks() ? NULL : 'false', $track_clicks);

    // The check mail is tracked as a test message with the check tags.
    $check_mailer = $container->get('lettermint_checks.check_mailer');
    $this->assertInstanceOf(CheckMailer::class, $check_mailer);
    $this->assertTrue($check_mailer->sendCheck('Check.Kernel+Run@Example.org', 'kernel-run', 'transactional_delivered'));
    $check_messages = $this->messagesTo('Check.Kernel+Run@Example.org');
    $this->assertCount(1, $check_messages);
    $check_message = reset($check_messages);
    $this->assertTrue($check_message->isTest());
    $this->assertSame('kernel-run', $check_message->getTag('check'));
    $this->assertSame('transactional_delivered', $check_message->getTag('check_scenario'));

    // A mail with a Cc address is not tracked.
    $this->assertTrue($this->send('kernel.cc@example.org', ['cc' => 'Copy <kernel.copy@example.org>']));
    $this->assertSame([], $this->messagesTo('kernel.cc@example.org'));

    // A failure of the bookkeeping leaves the mail untracked, but sent.
    $this->assertTrue($this->send('kernel.bookkeeping@example.org', ['fail_bookkeeping' => TRUE]));
    $this->assertSame([], $this->messagesTo('kernel.bookkeeping@example.org'));

    // A mail the transport refuses is saved as failed. Core's plugin fails on
    // the unknown scheme.
    $this->setMailerHost('fail', 'smtp.lettermint.co');
    $this->assertFalse($this->send('kernel.failed@example.org'));
    $failed_messages = $this->messagesTo('kernel.failed@example.org');
    $this->assertCount(1, $failed_messages);
    $failed_message = reset($failed_messages);
    $this->assertSame(LettermintMessageInterface::STATUS_FAILED_TO_SEND, $failed_message->getStatus());

    // A mail through another host is not tracked, and the check reports it.
    // Core's SMTP plugin converts only markup to plain text, so the HTML-only
    // local test arrives without tags.
    $this->setMailerHost('null', 'null');
    $this->assertFalse($transport->sendsThroughLettermint('lettermint_checks', CheckMailerInterface::KEY));
    $this->assertTrue($this->send('kernel.other@example.org'));
    $this->assertSame([], $this->messagesTo('kernel.other@example.org'));
    $local_test_mailer->send('broadcast@example.org', ['d@example.org'], 'HTML only', '<p>Only HTML</p>', NULL);
    $local_test_body = $this->recordedMail()['body'];
    $this->assertStringContainsString('Only HTML', $local_test_body);
    $this->assertStringNotContainsString('<p>', $local_test_body);
    $this->assertSame([], $this->messagesTo('d@example.org'));

    $message = LettermintMessage::create([
      'message_type' => 'transactional',
      'route' => 'outgoing',
    ]);
    $message->addTag('topic', 'invite');
    $message->save();
    $this->assertSame('invite', LettermintMessage::load($message->id())?->getTag('topic'));

    $this->installEntitySchema('lettermint_event');
    $envelope = [
      'id' => 'evt-kernel',
      'event' => 'message.delivered',
      'data' => ['message_id' => 'lm-kernel'],
    ];
    $store = $this->container->get('lettermint.event_store');
    $this->assertNotNull($store->storeOnce($envelope));
    $this->assertNull($store->storeOnce($envelope));
    $count = $this->container
      ->get('entity_type.manager')
      ->getStorage('lettermint_event')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('event_id', 'evt-kernel')
      ->count()
      ->execute();
    $this->assertSame(1, (int) $count);

    $this->installEntitySchema('lettermint_suppression');
    $mirror = $this->container->get('lettermint.suppression_mirror');
    $suppression = $mirror->upsert([
      'id' => 'sup-kernel',
      'type' => 'email',
      'value' => 'Kernel@Example.org',
    ]);
    $found = $mirror->forEmail('kernel@example.org');
    $this->assertSame([(int) $suppression->id()], array_keys($found));

    // With the development module on, processing an event records the trace
    // and updates the message as without the module.
    $module_installer->install(['lettermint_dev']);
    $this->setSetting('lettermint_dev', TRUE);
    $tracked_message = LettermintMessage::create([
      'message_type' => 'transactional',
      'route' => 'outgoing',
    ]);
    $tracked_message->save();
    $dev_envelope = [
      'id' => 'evt-kernel-dev',
      'event' => 'message.delivered',
      'timestamp' => '2026-12-01T10:00:00Z',
      'data' => [
        'message_id' => 'lm-kernel-dev',
        'metadata' => ['message' => $tracked_message->uuid()],
      ],
    ];
    $stored_event = $this->container
      ->get('lettermint.event_store')
      ->storeOnce($dev_envelope);
    $request_log = $this->container->get('lettermint_dev.request_log');
    $row_id = $request_log->add([
      'source' => 'compose',
      'envelope_id' => 'evt-kernel-dev',
      'event_type' => 'message.delivered',
      'status' => 200,
      'stored' => 1,
      'duration_ms' => 1,
      'headers' => [],
      'body' => Json::encode($dev_envelope),
      'verdict' => [],
    ]);
    $this->container->get('lettermint.event_processor')->process($stored_event);
    $listeners = array_column($request_log->load($row_id)['trace']['listeners'], 'name');
    $this->assertContains(MessageAccumulatorSubscriber::class . '::onDelivered', $listeners);
    $tracked_message = LettermintMessage::load($tracked_message->id());
    $delivery_status = $tracked_message->get('delivery_status')->value;
    $this->assertSame('delivered', $delivery_status);

    // On a site with its own default route, the install keeps that one.
    // The uninstall is refused while the default mail interface uses the
    // module's plugin, so the test switches it back first.
    $this->installSchema('user', ['users_data']);
    $GLOBALS['config']['system.mail']['interface']['default'] = 'test_mail_collector';
    $this->container->get('config.factory')->reset('system.mail');
    $module_installer = $this->container->get('module_installer');
    $module_installer->uninstall(['lettermint_transactional']);
    LettermintRoute::load('outgoing')->delete();
    LettermintRoute::create([
      'id' => 'other',
      'label' => 'Other',
      'route_type' => LettermintRoute::ROUTE_TYPE_TRANSACTIONAL,
      'default' => TRUE,
    ])->save();
    $module_installer->install(['lettermint_transactional']);
    $this->assertSame('other', LettermintRoute::loadDefault()->id());
    $this->assertFalse(LettermintRoute::load('outgoing')->isDefault());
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
   * Sends the notice test mail through Drupal's mail manager.
   *
   * @param string $to
   *   The recipient.
   * @param array<string, mixed> $params
   *   The params of the mail.
   *
   * @return bool
   *   Whether the mail plugin sent the mail.
   */
  protected function send(string $to, array $params = []): bool {
    $message = $this->container
      ->get('plugin.manager.mail')
      ->mail('lettermint_transactional_test', 'notice', $to, 'en', $params);
    return $message['result'];
  }

  /**
   * Gets the headers and body of the last mail through core's SMTP plugin.
   *
   * @return array{headers: array<string, string>, body: string}
   *   The recorded mail.
   */
  protected function recordedMail(): array {
    return $this->container->get('state')->get(RecordingMail::STATE_KEY);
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
