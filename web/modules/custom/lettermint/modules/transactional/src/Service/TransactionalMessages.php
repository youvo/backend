<?php

namespace Drupal\lettermint_transactional\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint\Service\TrackingPolicy;
use Drupal\lettermint_transactional\TransactionalMail;
use Psr\Log\LoggerInterface;

/**
 * Tracks the mails of the site as Lettermint messages.
 *
 * The mailer adapter decides whether a mail goes through Lettermint: a mail
 * to another transport, like a local mail catcher, never causes a webhook
 * call, so the adapter creates no message for it.
 *
 * One message stands for one recipient, so only mails with exactly one To
 * address are tracked. Route, tags, metadata and tracking opt-outs travel as
 * Lettermint's SMTP control headers.
 * The message is built with the mail and saved once the mail was handed to
 * the transport, so a mail stopped before, like a preview, leaves no row.
 */
class TransactionalMessages {

  /**
   * The header that holds the UUID of the message.
   */
  const string METADATA_HEADER = 'X-LM-Metadata-message';

  /**
   * The header that holds the slug of the route of the message.
   */
  const string ROUTE_HEADER = 'X-Lettermint-Route';

  /**
   * The header that holds the tags of the message.
   */
  const string TAGS_HEADER = 'X-LM-Tags';

  /**
   * The most bytes Lettermint accepts in one tags header.
   */
  const int TAGS_MAX_BYTES = 900;

  /**
   * The header that switches off open tracking for the message.
   */
  const string TRACK_OPENS_HEADER = 'X-LM-Override-Track-Opens';

  /**
   * The header that switches off click tracking for the message.
   */
  const string TRACK_CLICKS_HEADER = 'X-LM-Override-Track-Clicks';

  /**
   * The built messages whose mails are not sent yet, keyed by UUID.
   *
   * @var array<string, \Drupal\lettermint\Entity\LettermintMessageInterface>
   */
  protected array $pendingMessages = [];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LoggerInterface $logger,
    protected ModuleHandlerInterface $moduleHandler,
    protected TrackingPolicy $trackingPolicy,
  ) {}

  /**
   * Builds the message for a mail, without saving it.
   *
   * The caller has checked that the mail goes through Lettermint. The message
   * has its UUID, tracking and tags, so the headers can be added at once. It
   * stays pending until recordSendResult() saves it.
   *
   * @return \Drupal\lettermint\Entity\LettermintMessageInterface|null
   *   The unsaved message, or NULL when there is no default route or the mail
   *   doesn't have exactly one To address and no Cc or Bcc. A bounce of a Cc
   *   or Bcc address would be attributed to the To address.
   */
  public function create(TransactionalMail $mail): ?LettermintMessageInterface {

    if (count($mail->to) !== 1 || $mail->cc || $mail->bcc) {
      return NULL;
    }
    $route = LettermintRoute::loadDefault();
    if ($route === NULL) {
      $this->logger
        ->error('The mail @mail is sent untracked: there is no default Lettermint route.', [
          '@mail' => $mail->mailId(),
        ]);
      return NULL;
    }

    $address = $mail->to[0];
    /** @var \Drupal\lettermint\Entity\LettermintMessageInterface $message */
    $message = $this->entityTypeManager
      ->getStorage('lettermint_message')
      ->create([
        'message_type' => $route->getRouteType(),
        'route' => $route->id(),
        'email' => $address,
        'user' => $this->recipientId($mail->account, $address),
        'status' => LettermintMessageInterface::STATUS_QUEUED,
      ]);
    $message->addTag('mail', $this->tagValue($mail->mailId()));

    $this->moduleHandler
      ->alter('lettermint_transactional_message', $message, $mail);
    // Tracking is decided on the finished message, tags included.
    $message->setTracking($this->trackingPolicy->decide($message));
    $this->pendingMessages[$message->uuid()] = $message;
    return $message;
  }

  /**
   * Saves a pending message as accepted or failed.
   *
   * This is the first save of the message. A UUID without a pending message
   * is ignored.
   *
   * @param string $uuid
   *   The UUID of the message, from the metadata header of the mail.
   * @param bool $sent
   *   Whether the transport accepted the mail.
   * @param int $time
   *   The time of the send.
   */
  public function recordSendResult(string $uuid, bool $sent, int $time): void {

    if (!isset($this->pendingMessages[$uuid])) {
      return;
    }
    $message = $this->pendingMessages[$uuid];
    unset($this->pendingMessages[$uuid]);

    if ($sent) {
      $message->markAccepted(NULL, $time);
    }
    else {
      $message->markFailedToSend();
    }
    $message->save();
  }

  /**
   * Gets the Lettermint headers of the message, without its tags.
   *
   * The mail goes out on the route the message records, so a slug unknown to
   * Lettermint makes it reject the mail. Opens and clicks the message doesn't
   * track are switched off for the mail, whatever the route at Lettermint
   * says. Tracking is never switched on here, so a route without tracking
   * keeps it off. Lettermint ignores these overrides on its Free plan.
   *
   * @return array<string, string>
   *   The header values, keyed by header name.
   *
   * @see static::tagHeaders()
   */
  public function headers(LettermintMessageInterface $message): array {
    $headers = [
      static::ROUTE_HEADER => $message->getRouteSlug(),
      static::METADATA_HEADER => $message->uuid(),
    ];
    if (!$message->tracksOpens()) {
      $headers[static::TRACK_OPENS_HEADER] = 'false';
    }
    if (!$message->tracksClicks()) {
      $headers[static::TRACK_CLICKS_HEADER] = 'false';
    }
    return $headers;
  }

  /**
   * Gets the values of the tags headers of the message.
   *
   * Lettermint accepts the tags header several times, each value up to its
   * byte limit, so the tags are split over as many headers as they need. A
   * mailer that can send the header only once sends the first value and
   * leaves the other tags out.
   *
   * @return list<string>
   *   The header values, each a list of "name=value" pairs; empty when the
   *   message has no tags.
   */
  public function tagHeaders(LettermintMessageInterface $message): array {
    $values = [];
    $value = '';
    foreach ($message->getTags() as $tag) {
      $pair = $tag['name'] . '=' . $tag['value'];
      if ($value === '') {
        $value = $pair;
      }
      elseif (strlen($value . ', ' . $pair) <= static::TAGS_MAX_BYTES) {
        $value .= ', ' . $pair;
      }
      else {
        $values[] = $value;
        $value = $pair;
      }
    }
    if ($value !== '') {
      $values[] = $value;
    }
    return $values;
  }

  /**
   * Finds the ID of the user the address belongs to.
   *
   * Prefers the account of the mail, and compares addresses ignoring case.
   */
  protected function recipientId(?AccountInterface $account, string $address): ?int {

    if ($account?->isAuthenticated() && strcasecmp((string) $account->getEmail(), $address) === 0) {
      return (int) $account->id();
    }

    $user_ids = $this->entityTypeManager
      ->getStorage('user')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('mail', $address)
      ->range(0, 1)
      ->execute();
    return $user_ids ? (int) reset($user_ids) : NULL;
  }

  /**
   * Turns the ID of a mail into a valid Lettermint tag value.
   */
  protected function tagValue(string $mail_id): string {
    return substr(preg_replace('/[^A-Za-z0-9_-]/', '-', $mail_id), 0, 64);
  }

}
