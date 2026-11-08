<?php

namespace Drupal\Tests\lettermint\Unit;

use Drupal\lettermint\Services\LinkMatcher;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the normalization of URLs in the Lettermint link matcher.
 */
#[CoversClass(LinkMatcher::class)]
#[Group('lettermint')]
class LinkMatcherTest extends UnitTestCase {

  /**
   * Tests that URLs, which differ only in form, normalize equal.
   */
  #[DataProvider('urls')]
  public function testNormalize(string $first, string $second, bool $equal): void {
    $this->assertSame($equal, LinkMatcher::normalize($first) === LinkMatcher::normalize($second));
  }

  /**
   * Provides pairs of URLs and whether they normalize equal.
   */
  public static function urls(): array {
    return [
      'case and trailing slash' => ['HTTPS://Hub.Youvo.org/projects/abc/', 'https://hub.youvo.org/projects/abc', TRUE],
      'query order' => ['https://hub.youvo.org/p?b=2&a=1', 'https://hub.youvo.org/p?a=1&b=2', TRUE],
      'percent encoding' => ['https://hub.youvo.org/p%20x', 'https://hub.youvo.org/p x', TRUE],
      'empty query' => ['https://hub.youvo.org/p?', 'https://hub.youvo.org/p', TRUE],
      'fragment' => ['https://hub.youvo.org/p#top', 'https://hub.youvo.org/p', TRUE],
      'different path' => ['https://hub.youvo.org/', 'https://hub.youvo.org/x', FALSE],
    ];
  }

}
