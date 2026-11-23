<?php

namespace Drupal\lettermint_transactional\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintRoute;
use Drupal\lettermint\Service\TrackingPolicy;
use Drupal\symfony_mailer\EmailInterface;
use Psr\Log\LoggerInterface;

/**
 * Tracks the mails of the site as Lettermint messages.
 *
 * One message stands for one recipient, so only mails with exactly one To
 * address are tracked. Tags and metadata travel as Lettermint's SMTP headers.
 * The message is built with the mail and saved once the mail was handed to
 * the transport, so a mail stopped before, like a preview, leaves no row.
 */
class TransactionalMessages {

  /**
   * The header that holds the UUID of the message.
   */
  const string METADATA_HEADER = 'X-LM-Metadata-message';

  /**
   * The header that holds the tags of the message.
   */
  const string TAGS_HEADER = 'X-LM-Tags';

  /**
   * The most tags Lettermint accepts in the tags header.
   */
  const int TAGS_MAX_COUNT = 20;

  /**
   * The most bytes Lettermint accepts in the tags header.
   */
  const int TAGS_MAX_BYTES = 900;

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
   * Builds the message for an email, without saving it.
   *
   * The message has its UUID, tracking and tags, so the headers can be added
   * at once. It stays pending until markSent() saves it.
   *
   * @return \Drupal\lettermint\Entity\LettermintMessageInterface|null
   *   The unsaved message, or NULL when there is no default route or the
   *   email doesn't have exactly one To address and no Cc or Bcc. A bounce
   *   of a Cc or Bcc address would be attributed to the To address.
   */
  public function create(EmailInterface $email): ?LettermintMessageInterface {

    $to = $email->getTo();
    if (count($to) !== 1 || $email->getCc() || $email->getBcc()) {
      return NULL;
    }
    $route = LettermintRoute::loadDefault();
    if ($route === NULL) {
      $this->logger->error('The mail @tag is sent untracked: there is no default Lettermint route.', [
        '@tag' => $email->getTag(),
      ]);
      return NULL;
    }

    $address = reset($to)->getEmail();
    /** @var \Drupal\lettermint\Entity\LettermintMessageInterface $message */
    $message = $this->entityTypeManager
      ->getStorage('lettermint_message')
      ->create([
        'message_type' => $route->getRouteType(),
        'route' => $route->id(),
        'email' => $address,
        'user' => $this->recipientId($email, $address),
        'status' => LettermintMessageInterface::STATUS_QUEUED,
      ]);
    $message->setTracking($this->trackingPolicy->decide($message));
    $message->addTag('mail', $this->tagValue($email->getTag()));

    $this->moduleHandler
      ->alter('lettermint_transactional_message', $message, $email);
    $this->pendingMessages[$message->uuid()] = $message;
    return $message;
  }

  /**
   * Adds the Lettermint headers of the message to the email.
   */
  public function addHeaders(EmailInterface $email, LettermintMessageInterface $message): void {

    $pairs = [];
    foreach ($message->getTags() as $tag) {
      $pair = $tag['name'] . '=' . $tag['value'];
      $header = implode(', ', [...$pairs, $pair]);
      $valid = $this->isValidTag($tag['name'], $tag['value']);
      $over_limits = count($pairs) === static::TAGS_MAX_COUNT || strlen($header) > static::TAGS_MAX_BYTES;
      if (!$valid || $over_limits) {
        $this->logger->warning('The tag @name of the Lettermint message @uuid is left out of the header: it is invalid or over the limits.', [
          '@name' => $tag['name'],
          '@uuid' => $message->uuid(),
        ]);
        continue;
      }
      $pairs[] = $pair;
    }
    if ($pairs) {
      $email->addTextHeader(static::TAGS_HEADER, implode(', ', $pairs));
    }
    $email->addTextHeader(static::METADATA_HEADER, $message->uuid());

    $route = $message->getRoute();
    if ($route !== NULL && ($message->tracksOpens() !== $route->tracksOpens() || $message->tracksClicks() !== $route->tracksClicks())) {
      $this->logger->warning('Lettermint has no SMTP header for per-message tracking; the route @route decides for the message @uuid.', [
        '@route' => $route->id(),
        '@uuid' => $message->uuid(),
      ]);
    }
  }

  /**
   * Saves the pending message of a sent email as accepted or failed.
   *
   * Finds the message by the UUID in the email's header. This is the first
   * save of the message.
   */
  public function markSent(EmailInterface $email, int $time): void {

    $uuid = $email->getHeaders()->getHeaderBody(static::METADATA_HEADER);
    if ($uuid === NULL || !isset($this->pendingMessages[$uuid])) {
      return;
    }
    $message = $this->pendingMessages[$uuid];
    unset($this->pendingMessages[$uuid]);

    if ($email->getError() === '') {
      $message->markAccepted(NULL, $time);
    }
    else {
      $message->markFailedToSend();
    }
    $message->save();
  }

  /**
   * Finds the ID of the user the address belongs to.
   *
   * Prefers the account of the email, and compares addresses ignoring case.
   */
  protected function recipientId(EmailInterface $email, string $address): ?int {

    $account = $email->getAccount();
    if ($account->isAuthenticated() && strcasecmp((string) $account->getEmail(), $address) === 0) {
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
   * Turns the tag of an email into a valid Lettermint tag value.
   */
  protected function tagValue(string $email_tag): string {
    return substr(preg_replace('/[^A-Za-z0-9_-]/', '-', $email_tag), 0, 64);
  }

  /**
   * Checks a tag against Lettermint's rules.
   */
  protected function isValidTag(string $name, string $value): bool {
    return preg_match('/^[A-Za-z0-9_-]{1,32}$/', $name)
      && stripos($name, '__lettermint') !== 0
      && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $value);
  }

}
