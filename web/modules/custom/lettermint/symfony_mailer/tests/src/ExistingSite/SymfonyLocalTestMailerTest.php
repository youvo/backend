<?php

namespace Drupal\Tests\lettermint_symfony_mailer\ExistingSite;

use Drupal\lettermint_symfony_mailer\Service\SymfonyLocalTestMailer;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests that the local test mailer keeps the HTML body of a message.
 */
#[Group('lettermint_symfony_mailer')]
class SymfonyLocalTestMailerTest extends ExistingSiteBase {

  /**
   * Tests that the mailer builds an HTML email and sends it.
   */
  public function testSend(): void {

    $recorder = new class() implements MailerInterface {

      /**
       * The sent emails.
       *
       * @var \Symfony\Component\Mime\RawMessage[]
       */
      public array $emails = [];

      /**
       * Records the email.
       */
      public function send(RawMessage $message, ?Envelope $envelope = NULL): void {
        $this->emails[] = $message;
      }

    };
    $this->container->set(MailerInterface::class, $recorder);
    $mailer = $this->container->get('lettermint_broadcast.local_test_mailer');
    $this->assertInstanceOf(SymfonyLocalTestMailer::class, $mailer);

    $mailer->send('Broadcast Test <broadcast@example.org>', ['a@example.org', 'b@example.org'], 'Subject', '<p>HTML body</p>', 'Text body');

    $this->assertCount(1, $recorder->emails);
    $email = $recorder->emails[0];
    $this->assertInstanceOf(Email::class, $email);
    $this->assertSame('broadcast@example.org', $email->getFrom()[0]->getAddress());
    $this->assertSame(['a@example.org', 'b@example.org'], array_map(static fn ($address) => $address->getAddress(), $email->getTo()));
    $this->assertSame('Subject', $email->getSubject());
    $this->assertSame('<p>HTML body</p>', $email->getHtmlBody());
    $this->assertSame('Text body', $email->getTextBody());
  }

}
