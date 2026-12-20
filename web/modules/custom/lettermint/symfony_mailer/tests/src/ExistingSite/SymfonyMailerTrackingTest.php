<?php

namespace Drupal\Tests\lettermint_symfony_mailer\ExistingSite;

use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint_symfony_mailer\Service\SymfonyCheckMailer;
use Drupal\lettermint_symfony_mailer\Service\SymfonyConfirmationMailer;
use Drupal\lettermint_symfony_mailer\Service\SymfonyMailerTransport;
use Drupal\symfony_mailer\Address;
use Drupal\symfony_mailer\EmailInterface;
use Drupal\symfony_mailer\MailerPlusInterface;
use Drupal\symfony_mailer\Processor\CallbackEmailProcessor;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests that the mails of the site become Lettermint messages.
 */
#[Group('lettermint_symfony_mailer')]
class SymfonyMailerTrackingTest extends ExistingSiteBase {

  /**
   * The highest message ID before the test.
   */
  protected int $maxMessageId;

  /**
   * The transport DSN the test mails are sent to.
   *
   * Only mails to a Lettermint host are tracked. The null transport ignores
   * the host, so nothing leaves the site.
   */
  protected string $transportDsn = 'null://smtp.lettermint.co';

  /**
   * The To addresses of the test mails.
   *
   * @var string[]
   */
  protected array $recipients = [];

  /**
   * The sent mails, one entry per mail.
   *
   * @var list<array{headers: array<string, string>, error: string}>
   */
  protected array $sentMails = [];

  /**
   * The records of the Lettermint logger channel.
   *
   * @var list<array{level: mixed, message: string, context: array<mixed>}>
   */
  protected array $logRecords = [];

  /**
   * The messages marked for cleanup, keyed by ID.
   *
   * @var array<int|string, true>
   */
  protected array $cleanupMessageIds = [];

  /**
   * Sends test mails to a null transport and records headers and logs.
   */
  protected function setUp(): void {

    parent::setUp();
    $this->maxMessageId = (int) \Drupal::database()
      ->query('SELECT MAX(id) FROM {lettermint_message}')
      ->fetchField();

    // The transport is set before hook_mailer_build(), which decides on it.
    $mailer = $this->container->get(MailerPlusInterface::class);
    $mailer->addProcessor(new CallbackEmailProcessor(
      weight: 100,
      id: 'lettermint_symfony_mailer_test_transport',
      build: function (EmailInterface $email): void {
        $email->setTransport($this->transportDsn);
      },
    ));
    $mailer->addProcessor(new CallbackEmailProcessor(
      weight: 10000,
      id: 'lettermint_symfony_mailer_test',
      postSend: function (EmailInterface $email): void {
        $headers = [];
        foreach ($email->getHeaders()->all() as $header) {
          $name = $header->getName();
          if (str_starts_with($name, 'X-LM-') || str_starts_with($name, 'X-Lettermint-')) {
            $headers[$name] = $header->getBodyAsString();
          }
        }
        $this->sentMails[] = ['headers' => $headers, 'error' => $email->getError()];
      },
    ));

    $collect = function (array $record): void {
      $this->logRecords[] = $record;
    };
    $logger = $this->container->get('logger.channel.lettermint');
    $logger->addLogger(new class($collect) implements LoggerInterface {

      use RfcLoggerTrait;

      public function __construct(
        protected \Closure $collect,
      ) {}

      /**
       * Records the log entry.
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        ($this->collect)(['level' => $level, 'message' => (string) $message, 'context' => $context]);
      }

    });
  }

  /**
   * Makes the outgoing route the default again.
   */
  protected function tearDown(): void {
    $outgoing = LettermintRoute::load('outgoing');
    if ($outgoing !== NULL && !$outgoing->isDefault()) {
      $outgoing->set('default', TRUE)->save();
    }
    parent::tearDown();
  }

  /**
   * Tests that the submodule swaps the mail services for symfony versions.
   *
   * The local test mailer is covered by its own test.
   */
  public function testServicesAreSwapped(): void {
    $transport = $this->container->get('lettermint_transactional.transport');
    $this->assertInstanceOf(SymfonyMailerTransport::class, $transport);
    $confirmation_mailer = $this->container
      ->get('lettermint_campaign.confirmation_mailer');
    $this->assertInstanceOf(SymfonyConfirmationMailer::class, $confirmation_mailer);
    $check_mailer = $this->container->get('lettermint_checks.check_mailer');
    $this->assertInstanceOf(SymfonyCheckMailer::class, $check_mailer);
  }

  /**
   * Tests that a mail to one recipient creates a message with headers.
   */
  public function testMailCreatesMessage(): void {

    $user = $this->createUser([], NULL, FALSE, ['mail' => 'jane.doe@example.org']);

    // A plain string would be swapped for the stored address of the user by
    // symfony_mailer, so the address goes in without an account.
    $this->assertTrue($this->sendMail(new Address('Jane.Doe@example.org')));
    $messages = $this->newMessages();
    $this->assertCount(1, $messages);
    $message = reset($messages);

    $this->assertSame('transactional', $message->getMessageType());
    $this->assertSame('outgoing', $message->getRouteId());
    $this->assertSame('Jane.Doe@example.org', $message->getEmail());
    $this->assertSame((int) $user->id(), $message->getUserId());
    $this->assertSame(LettermintMessageInterface::STATUS_ACCEPTED, $message->getStatus());
    $this->assertNotEmpty($message->get('accepted_at')->value);
    $this->assertNull($message->getMessageId());
    $this->assertFalse($message->tracksOpens());
    $this->assertFalse($message->tracksClicks());
    $this->assertSame('lettermint_symfony_mailer-test', $message->getTag('mail'));

    // The outgoing route tracks nothing, so the mail switches tracking off.
    $this->assertCount(1, $this->sentMails);
    $this->assertSame([
      'X-Lettermint-Route' => 'outgoing',
      'X-LM-Tags' => 'mail=lettermint_symfony_mailer-test',
      'X-LM-Metadata-message' => $message->uuid(),
      'X-LM-Override-Track-Opens' => 'false',
      'X-LM-Override-Track-Clicks' => 'false',
    ], $this->sentMails[0]['headers']);
  }

  /**
   * Tests that only tracking the message doesn't have is switched off.
   *
   * Tracking is never switched on, so a route without it keeps it off.
   */
  public function testTrackingOverrideHeaders(): void {

    $transactional_messages = $this->container
      ->get('lettermint_transactional.messages');
    $message = LettermintMessage::create([
      'message_type' => 'transactional',
      'route' => 'outgoing',
    ]);

    $message->setTracking(['opens' => TRUE, 'clicks' => TRUE]);
    $headers = $transactional_messages->headers($message);
    $this->assertArrayNotHasKey('X-LM-Override-Track-Opens', $headers);
    $this->assertArrayNotHasKey('X-LM-Override-Track-Clicks', $headers);

    $message->setTracking(['opens' => FALSE, 'clicks' => TRUE]);
    $headers = $transactional_messages->headers($message);
    $this->assertSame('false', $headers['X-LM-Override-Track-Opens']);
    $this->assertArrayNotHasKey('X-LM-Override-Track-Clicks', $headers);

    $message->setTracking(['opens' => TRUE, 'clicks' => FALSE]);
    $headers = $transactional_messages->headers($message);
    $this->assertArrayNotHasKey('X-LM-Override-Track-Opens', $headers);
    $this->assertSame('false', $headers['X-LM-Override-Track-Clicks']);
  }

  /**
   * Tests that tags beyond the header's byte limit are left out of it.
   */
  public function testTagsOverLimitLeftOut(): void {

    $message = LettermintMessage::create([
      'message_type' => 'transactional',
      'route' => 'outgoing',
    ]);
    $message->setTracking(['opens' => TRUE, 'clicks' => TRUE]);
    $message->addTag('mail', 'ok');
    $pairs = ['mail=ok'];
    foreach (range(1, 14) as $number) {
      $name = sprintf('t%02d', $number);
      $value = str_repeat('v', 64);
      $message->addTag($name, $value);
      $pairs[] = $name . '=' . $value;
    }

    // Two recipients, so the module adds no headers of its own.
    $transactional_messages = $this->container
      ->get('lettermint_transactional.messages');
    $add_headers = static function (EmailInterface $email) use ($message, $transactional_messages): void {
      foreach ($transactional_messages->headers($message) as $name => $value) {
        $email->addTextHeader($name, $value);
      }
    };
    $this->assertTrue($this->sendMail(['one@example.org', 'two@example.org'], $add_headers));

    // Each long pair takes 70 of the 900 bytes, so twelve fit after "mail".
    $this->assertSame([
      'X-Lettermint-Route' => 'outgoing',
      'X-LM-Tags' => implode(', ', array_slice($pairs, 0, 13)),
      'X-LM-Metadata-message' => $message->uuid(),
    ], $this->sentMails[0]['headers']);
    $warnings = [];
    foreach ($this->logRecords as $record) {
      if ($record['level'] === RfcLogLevel::WARNING) {
        $warnings[] = strtr($record['message'], $record['context']);
      }
    }
    $this->assertCount(2, $warnings);
    $this->assertStringContainsString('t13', $warnings[0]);
    $this->assertStringContainsString('t14', $warnings[1]);
  }

  /**
   * Tests that a mail to another transport creates no message.
   */
  public function testOtherTransport(): void {
    $this->transportDsn = 'null://null';
    $this->assertTrue($this->sendMail('other.transport@example.org'));
    $this->assertSame([], $this->newMessages());
    $this->assertSame([], $this->sentMails[0]['headers']);
  }

  /**
   * Tests that a mail the transport rejects marks the message as failed.
   */
  public function testFailedSend(): void {

    // The unknown scheme fails before any connection to the host.
    $this->transportDsn = 'fail://smtp.lettermint.co';
    $this->assertFalse($this->sendMail('failed@example.org'));
    $messages = $this->newMessages();
    $this->assertCount(1, $messages);
    $message = reset($messages);

    $this->assertSame('failed_to_send', $message->getStatus());
    $this->assertTrue($message->get('accepted_at')->isEmpty());
  }

  /**
   * Tests that a mail to several recipients creates no message.
   */
  public function testSeveralRecipients(): void {
    $this->assertTrue($this->sendMail(['one@example.org', 'two@example.org']));
    $this->assertSame([], $this->newMessages());
    $this->assertSame([], $this->sentMails[0]['headers']);
  }

  /**
   * Tests that a mail with a Cc or Bcc address creates no message.
   *
   * A bounce of a Cc or Bcc address would be attributed to the To address.
   */
  public function testCcOrBccRecipient(): void {

    // The addresses are added before the build hook creates the message.
    $add_cc = static function (EmailInterface $email): void {
      $email->setCc('cc.copy@example.org');
    };
    $add_bcc = static function (EmailInterface $email): void {
      $email->setBcc('bcc.copy@example.org');
    };
    $this->assertTrue($this->sendMail('cc.to@example.org', $add_cc, weight: 0));
    $this->assertTrue($this->sendMail('bcc.to@example.org', $add_bcc, weight: 0));

    $this->assertSame([], $this->newMessages());
    $this->assertCount(2, $this->sentMails);
    $this->assertSame([], $this->sentMails[0]['headers']);
    $this->assertSame([], $this->sentMails[1]['headers']);
  }

  /**
   * Tests that a mail is sent untracked without a default route.
   */
  public function testMailWithoutDefaultRoute(): void {

    LettermintRoute::load('outgoing')->set('default', FALSE)->save();

    $this->assertTrue($this->sendMail('nodefault@example.org'));
    $this->assertSame([], $this->newMessages());
    $this->assertCount(1, $this->sentMails);
    $this->assertSame('', $this->sentMails[0]['error']);
    $this->assertSame([], $this->sentMails[0]['headers']);

    $errors = [];
    foreach ($this->logRecords as $record) {
      if ($record['level'] === RfcLogLevel::ERROR) {
        $errors[] = strtr($record['message'], $record['context']);
      }
    }
    $this->assertCount(1, $errors);
    $this->assertStringContainsString('lettermint_symfony_mailer.test', $errors[0]);
    $this->assertStringNotContainsString('@example.org', $errors[0]);
  }

  /**
   * Tests that a mail stopped before the transport leaves no message.
   *
   * The manager preview stops its mails this way, at weight 751, so the mail
   * never reaches the post-send phase that saves the message.
   */
  public function testStoppedMailLeavesNoMessage(): void {

    $stopped = FALSE;
    try {
      $this->sendMail('stopped@example.org', static function (): void {
        throw new \RuntimeException('Stopped before the transport.');
      }, EmailInterface::PHASE_POST_RENDER, 751);
    }
    catch (\RuntimeException) {
      $stopped = TRUE;
    }

    $this->assertTrue($stopped);
    $this->assertSame([], $this->newMessages());
    $this->assertSame([], $this->sentMails);
  }

  /**
   * Sends a plain test mail.
   *
   * @param string|string[]|\Drupal\symfony_mailer\Address $to
   *   The recipients.
   * @param callable|null $callback
   *   (Optional) A callback added to the mail.
   * @param int $phase
   *   (Optional) The phase of the callback.
   * @param int $weight
   *   (Optional) The weight of the callback.
   */
  protected function sendMail(string|array|Address $to, ?callable $callback = NULL, int $phase = EmailInterface::PHASE_BUILD, int $weight = EmailInterface::DEFAULT_WEIGHT): bool {
    $mailer = $this->container->get(MailerPlusInterface::class);
    $email = $mailer->newEmail('lettermint_symfony_mailer.test');
    $email->setTo($to);
    foreach ($email->getTo() as $address) {
      $this->recipients[] = $address->getEmail();
    }
    // Subject and body can only be set in the build phase.
    $email->addCallback(static function (EmailInterface $email): void {
      $email->setSubject('Lettermint test')
        ->setBody(['#markup' => 'A test mail.']);
    }, id: 'lettermint_symfony_mailer_test_body');
    if ($callback !== NULL) {
      $email->addCallback($callback, $phase, $weight, 'lettermint_symfony_mailer_test_callback');
    }
    try {
      return $email->send();
    }
    finally {
      // Register the new messages before any assertion can fail.
      $this->newMessages();
    }
  }

  /**
   * Loads the messages created by the test and marks them for cleanup.
   *
   * Only new messages to the recipients of the test mails count, so the rows
   * of the site are left alone.
   *
   * @return \Drupal\lettermint\Entity\LettermintMessageInterface[]
   *   The new messages, keyed by ID.
   */
  protected function newMessages(): array {
    $ids = \Drupal::entityQuery('lettermint_message')
      ->accessCheck(FALSE)
      ->condition('id', $this->maxMessageId, '>')
      ->condition('email', $this->recipients, 'IN')
      ->execute();
    $messages = LettermintMessage::loadMultiple($ids);
    foreach ($messages as $id => $message) {
      if (!isset($this->cleanupMessageIds[$id])) {
        $this->cleanupMessageIds[$id] = TRUE;
        $this->markEntityForCleanup($message);
      }
    }
    return $messages;
  }

}
