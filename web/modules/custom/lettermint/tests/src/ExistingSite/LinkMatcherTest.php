<?php

namespace Drupal\Tests\lettermint\ExistingSite;

use Drupal\lettermint\Entity\LettermintMessage;
use Drupal\lettermint\Entity\LettermintMessageInterface;
use Drupal\lettermint\Entity\LettermintMessageLink;
use Drupal\lettermint\Entity\LettermintMessageLinkInterface;
use Drupal\lettermint\Services\LinkMatcher;
use PHPUnit\Framework\Attributes\Group;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests matching clicked URLs to the links of a message.
 */
#[Group('lettermint')]
class LinkMatcherTest extends ExistingSiteBase {

  /**
   * Tests exact and normalized matches, misses and other messages' links.
   */
  public function testMatch(): void {

    $matcher = \Drupal::service('lettermint.link_matcher');
    $this->assertInstanceOf(LinkMatcher::class, $matcher);

    $message = $this->createMessage();
    $first = $this->createLink($message, 'https://hub.youvo.org/projects/abc?x=1', 1);
    $second = $this->createLink($message, 'https://hub.youvo.org/projects/def', 2);

    // The other message holds the very URL that gets clicked.
    $other = $this->createMessage();
    $this->createLink($other, 'https://hub.youvo.org/other', 1);

    $this->assertSame($first->id(), $matcher->match($message, 'https://hub.youvo.org/projects/abc?x=1')?->id());
    $this->assertSame($second->id(), $matcher->match($message, 'https://hub.youvo.org/projects/def/')?->id());
    $this->assertNull($matcher->match($message, 'https://youvo.org/imprint'));
    $this->assertNull($matcher->match($message, 'https://hub.youvo.org/other'));
  }

  /**
   * Creates a saved message.
   */
  protected function createMessage(): LettermintMessageInterface {
    $message = LettermintMessage::create([
      'message_type' => 'transactional',
      'email' => 'links@example.com',
    ]);
    $message->save();
    $this->markEntityForCleanup($message);
    return $message;
  }

  /**
   * Creates a saved link of the message.
   */
  protected function createLink(LettermintMessageInterface $message, string $url, int $position): LettermintMessageLinkInterface {
    $link = LettermintMessageLink::create([
      'message' => $message->id(),
      'destination_url' => $url,
      'position' => $position,
    ]);
    $link->save();
    $this->markEntityForCleanup($link);
    return $link;
  }

}
