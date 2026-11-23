<?php

namespace Drupal\Tests\mailer\ExistingSite;

use Drupal\Core\Url;
use Drupal\lettermint\Event\WebhookHealthEvent;
use Drupal\mailer\EventSubscriber\MailerWebhookHealthSubscriber;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the mail on changes of the Lettermint webhook health.
 */
#[Group('mailer')]
class MailerWebhookHealthTest extends MailerExistingSiteTestBase {

  /**
   * The disabled webhook problem used in the tests.
   */
  const string DISABLED = 'Webhook disabled: Lettermint sends no events to this site.';

  /**
   * The stored kinds before the test, NULL if there were none.
   */
  protected mixed $storedKinds;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $state = $this->container->get('state');
    $this->storedKinds = $state->get(MailerWebhookHealthSubscriber::STATE);
    $state->delete(MailerWebhookHealthSubscriber::STATE);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $state = $this->container->get('state');
    if ($this->storedKinds === NULL) {
      $state->delete(MailerWebhookHealthSubscriber::STATE);
    }
    else {
      $state->set(MailerWebhookHealthSubscriber::STATE, $this->storedKinds);
    }
    parent::tearDown();
  }

  /**
   * Problems are mailed to the site address with a link to the settings.
   */
  public function testProblemMail(): void {
    $this->report([static::DISABLED]);
    $this->assertCount(1, $this->interceptedMails);
    $mail = $this->interceptedMails[0];
    $this->assertSame([$this->siteMail()], $mail['to']);
    $this->assertSame('mailer.lettermint.webhook_health', $mail['tag']);
    $this->assertStringContainsString('Probleme gefunden', $mail['subject']);
    $this->assertStringContainsString(static::DISABLED, $mail['html']);
    $settings_url = Url::fromRoute('lettermint.settings')
      ->setAbsolute()
      ->toString();
    $this->assertStringContainsString($settings_url, $mail['html']);
  }

  /**
   * Resolved problems are mailed once.
   */
  public function testResolvedMail(): void {
    $this->report([static::DISABLED]);
    $this->report([]);
    $this->assertCount(2, $this->interceptedMails);
    $this->assertStringContainsString('wieder in Ordnung', $this->interceptedMails[1]['subject']);
    $this->assertStringNotContainsString('<li>', $this->interceptedMails[1]['html']);
  }

  /**
   * Only a change of the kinds of problems is mailed.
   */
  public function testSameKindNoMail(): void {
    $this->report(['Lettermint API error: A: timeout']);
    $this->assertCount(1, $this->interceptedMails);
    $this->report(['Lettermint API error: A: refused']);
    $this->assertCount(1, $this->interceptedMails);
    $this->report(['Lettermint API error: A: refused', static::DISABLED]);
    $this->assertCount(2, $this->interceptedMails);
  }

  /**
   * Without problems at the start nothing is mailed.
   */
  public function testNoMailWithoutProblemsAtStart(): void {
    $this->report([]);
    $this->assertCount(0, $this->interceptedMails);
  }

  /**
   * A failed mail stores no kinds, so the next event mails again.
   */
  public function testFailedMailIsRetried(): void {

    $state = $this->container->get('state');
    $this->failMails();
    $this->report([static::DISABLED]);
    $this->assertNull($state->get(MailerWebhookHealthSubscriber::STATE));

    // The failed mail is intercepted too, so the retry is the second one.
    $this->mailTransportDsn = 'null://smtp.lettermint.co';
    $this->report([static::DISABLED]);
    $this->assertCount(2, $this->interceptedMails);
  }

  /**
   * The problems are HTML-escaped.
   */
  public function testProblemIsEscaped(): void {
    $this->report(['Lettermint API error: X: <b>Bad</b> & "quoted"']);
    $this->assertCount(1, $this->interceptedMails);
    $html = $this->interceptedMails[0]['html'];
    $this->assertStringContainsString('&lt;b&gt;Bad&lt;/b&gt;', $html);
    $this->assertStringNotContainsString('<b>Bad', $html);
  }

  /**
   * Dispatches the health event with the given problems.
   *
   * @param string[] $problems
   *   The problems.
   */
  protected function report(array $problems): void {
    $this->container
      ->get('event_dispatcher')
      ->dispatch(new WebhookHealthEvent($problems, []));
  }

}
