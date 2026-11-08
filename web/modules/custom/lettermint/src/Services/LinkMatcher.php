<?php

namespace Drupal\lettermint\Services;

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
   * lets modules resolve URLs that the provider has rewritten.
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
    $links = array_filter(
      $storage->loadMultiple($ids),
      fn ($link) => $link instanceof LettermintMessageLinkInterface,
    );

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

    $resolved = $this->moduleHandler->invokeAll('lettermint_message_link_resolve', [$message, $url]);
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
   * The result is only compared, never used as a URL, so decoded characters
   * are not encoded again.
   */
  public static function normalize(string $url): string {

    $parts = parse_url($url);
    if ($parts === FALSE) {
      return $url;
    }

    $result = '';
    if (isset($parts['scheme'])) {
      $result .= strtolower($parts['scheme']) . ':';
    }
    if (isset($parts['host'])) {
      $result .= '//';
      if (isset($parts['user'])) {
        $result .= $parts['user'] . (isset($parts['pass']) ? ':' . $parts['pass'] : '') . '@';
      }
      $result .= strtolower($parts['host']);
      if (isset($parts['port'])) {
        $result .= ':' . $parts['port'];
      }
    }

    $path = rawurldecode($parts['path'] ?? '');
    if ($path !== '/') {
      $path = rtrim($path, '/');
    }
    $result .= $path;

    $pairs = [];
    foreach (explode('&', $parts['query'] ?? '') as $pair) {
      if ($pair === '') {
        continue;
      }
      [$key, $value] = array_pad(explode('=', $pair, 2), 2, NULL);
      $pairs[] = [rawurldecode($key), $value === NULL ? NULL : rawurldecode($value)];
    }
    if ($pairs) {
      // The sort is stable, so repeated keys keep their order.
      usort($pairs, fn (array $a, array $b) => $a[0] <=> $b[0]);
      $result .= '?' . implode('&', array_map(
        fn (array $pair) => $pair[1] === NULL ? $pair[0] : $pair[0] . '=' . $pair[1],
        $pairs,
      ));
    }

    return $result;
  }

}
