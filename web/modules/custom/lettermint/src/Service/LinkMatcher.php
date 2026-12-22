<?php

namespace Drupal\lettermint\Service;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintMessageLinkInterface;

/**
 * Finds the link of a message that a click refers to.
 */
class LinkMatcher {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * Finds the link of the message that was clicked.
   *
   * Tries an exact match, then a match of the normalized forms and finally
   * lets modules resolve URLs that Lettermint has rewritten.
   */
  public function match(LettermintMessageInterface $message, string $url): ?LettermintMessageLinkInterface {

    if ($message->id() === NULL) {
      return NULL;
    }

    $storage = $this->entityTypeManager->getStorage('lettermint_message_link');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('message', $message->id())
      ->execute();
    /** @var \Drupal\lettermint\Entity\LettermintMessageLinkInterface[] $links */
    $links = $storage->loadMultiple($ids);

    foreach ($links as $link) {
      if ($link->getDestinationUrl() === $url) {
        return $link;
      }
    }

    $normalized = static::normalize($url);
    foreach ($links as $link) {
      if (static::normalize($link->getDestinationUrl()) === $normalized) {
        return $link;
      }
    }

    $resolved = $this->moduleHandler
      ->invokeAll('lettermint_message_link_resolve', [$message, $url]);
    foreach ($resolved as $link) {
      if ($link instanceof LettermintMessageLinkInterface && $link->getMessageEntityId() === (int) $message->id()) {
        return $link;
      }
    }

    return NULL;
  }

  /**
   * Normalizes a URL, so that equivalent forms of it compare equal.
   *
   * Drops the fragment and a trailing slash, decodes the path and sorts the
   * query parameters.
   */
  public static function normalize(string $url): string {
    $parts = UrlHelper::parse($url);
    $normalized = rtrim(rawurldecode((string) $parts['path']), '/');
    if ($parts['query']) {
      ksort($parts['query']);
      $normalized .= '?' . UrlHelper::buildQuery($parts['query']);
    }
    return $normalized;
  }

}
