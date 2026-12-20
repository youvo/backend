<?php

namespace Drupal\lettermint_dev\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\lettermint\Entity\LettermintMessageInterface;

/**
 * Lists and loads the hand-written webhook envelopes and prepares them.
 */
class Fixtures {

  public function __construct(
    protected ModuleExtensionList $moduleExtensionList,
    protected TimeInterface $time,
  ) {}

  /**
   * Prepares an envelope for sending.
   *
   * The address of the message is set only when the envelope has a
   * recipient, or is an email suppression, and is never printed anywhere.
   *
   * @param array<string, mixed> $envelope
   *   The envelope.
   * @param \Drupal\lettermint\Entity\LettermintMessageInterface|null $message
   *   The message the event is about, if any.
   * @param bool $new_id
   *   Whether to give the envelope a new ID.
   *
   * @return array<string, mixed>
   *   The envelope with the current time as its timestamp.
   */
  public function prepare(array $envelope, ?LettermintMessageInterface $message, bool $new_id): array {

    if ($new_id) {
      $envelope['id'] = 'evt-dev-' . bin2hex(random_bytes(8));
    }
    $now = $this->time->getCurrentTime();
    $envelope['timestamp'] = gmdate('Y-m-d\TH:i:s\Z', $now);

    if ($message === NULL) {
      return $envelope;
    }

    $data = is_array($envelope['data'] ?? NULL) ? $envelope['data'] : [];
    $email = (string) $message->get('email')->value;
    // A suppression names its address as the value and carries no metadata.
    if (str_starts_with((string) ($envelope['event'] ?? ''), 'suppression.')) {
      if (($data['type'] ?? NULL) === 'email') {
        $data['value'] = $email;
      }
    }
    else {
      $metadata = is_array($data['metadata'] ?? NULL) ? $data['metadata'] : [];
      $metadata['message'] = $message->uuid();
      $data['metadata'] = $metadata;
      if (array_key_exists('recipient', $data)) {
        $data['recipient'] = $email;
      }
      if (array_key_exists('message_id', $data) && $message->getMessageId() !== NULL) {
        $data['message_id'] = $message->getMessageId();
      }
    }
    $envelope['data'] = $data;
    return $envelope;
  }

  /**
   * Lists the fixtures.
   *
   * @return array<string, string>
   *   The file names keyed by the event type.
   */
  public function list(): array {
    $fixtures = [];
    foreach (glob($this->directory() . '/*.json') ?: [] as $path) {
      $fixtures[basename($path, '.json')] = basename($path);
    }
    ksort($fixtures);
    return $fixtures;
  }

  /**
   * Loads the fixture of an event type.
   *
   * @return array<string, mixed>|null
   *   The envelope, or NULL when there is no such fixture.
   */
  public function load(string $type): ?array {
    if (!isset($this->list()[$type])) {
      return NULL;
    }
    $envelope = Json::decode((string) file_get_contents($this->directory() . '/' . $type . '.json'));
    return is_array($envelope) ? $envelope : NULL;
  }

  /* Paths. */

  /**
   * Gets the directory of the fixture files.
   */
  protected function directory(): string {
    return $this->moduleExtensionList->getPath('lettermint_dev') . '/fixtures';
  }

}
