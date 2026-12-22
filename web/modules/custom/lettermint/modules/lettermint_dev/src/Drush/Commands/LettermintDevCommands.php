<?php

namespace Drupal\lettermint_dev\Drush\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Site\Settings;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint_dev\Service\Fixtures;
use Drupal\lettermint_dev\Service\RequestLog;
use Drupal\lettermint_dev\Service\WebhookSender;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Drush commands of the lettermint_dev module.
 */
class LettermintDevCommands extends DrushCommands {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected Fixtures $fixtures,
    protected RequestLog $requestLog,
    protected WebhookSender $webhookSender,
  ) {
    parent::__construct();
  }

  /**
   * Creates the commands with their services.
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('lettermint_dev.fixtures'),
      $container->get('lettermint_dev.request_log'),
      $container->get('lettermint_dev.webhook_sender'),
    );
  }

  /**
   * Sends a signed fixture event to this site, as Lettermint would.
   *
   * The event gets a new ID and runs through the webhook endpoint. It is
   * logged like any delivery. Nothing of the delivery is printed except the
   * IDs and the status.
   */
  #[CLI\Command(name: 'lettermint-dev:event')]
  #[CLI\Argument(name: 'type', description: 'The event type of the fixture, such as message.delivered.')]
  #[CLI\Option(name: 'message', description: 'The UUID of a local Lettermint message the event is about.')]
  #[CLI\Option(name: 'process', description: 'Process the stored event straight away.')]
  #[CLI\Usage(name: 'drush lettermint-dev:event message.delivered --process', description: 'Send a delivered event and process it.')]
  #[CLI\Usage(name: 'drush lettermint-dev:event message.clicked --message=UUID', description: 'Send a clicked event for a local message.')]
  public function event(string $type, array $options = ['message' => self::REQ, 'process' => FALSE]): int {

    if (Settings::get('lettermint_dev') !== TRUE) {
      $error = "The development tools are off. Set \$settings['lettermint_dev'] = TRUE.";
      $this->io()->error($error);
      return static::EXIT_FAILURE;
    }

    $envelope = $this->fixtures->load($type);
    if ($envelope === NULL) {
      $types = implode(', ', array_keys($this->fixtures->list()));
      $error = 'No fixture for ' . $type . '. Available: ' . $types . '.';
      $this->io()->error($error);
      return static::EXIT_FAILURE;
    }

    $message = NULL;
    if (!empty($options['message'])) {
      $messages = $this->entityTypeManager
        ->getStorage('lettermint_message')
        ->loadByProperties(['uuid' => $options['message']]);
      $message = reset($messages);
      if (!$message instanceof LettermintMessageInterface) {
        $this->io()->error('There is no message with this UUID.');
        return static::EXIT_FAILURE;
      }
    }

    $envelope = $this->fixtures->prepare($envelope, $message, TRUE);
    $process = (bool) $options['process'];
    $row_id = $this->webhookSender->send($envelope, 'compose', $process);
    if ($row_id === NULL) {
      $this->io()->error('The webhook secret is not configured.');
      return static::EXIT_FAILURE;
    }

    $row = $this->requestLog->load($row_id);
    $trace = $row['trace'] ?? NULL;
    $processed = match (TRUE) {
      $trace === NULL => 'no',
      !empty($trace['failed']) => 'failed',
      default => 'yes',
    };
    $this->io()->definitionList(
      ['Log row' => $row_id],
      ['Envelope' => $envelope['id']],
      ['Status' => $row['status'] ?? 'unknown'],
      ['Processed' => $processed],
    );
    return static::EXIT_SUCCESS;
  }

}
