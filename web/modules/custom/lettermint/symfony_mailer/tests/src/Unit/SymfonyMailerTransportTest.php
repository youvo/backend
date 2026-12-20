<?php

namespace Drupal\Tests\lettermint_symfony_mailer\Unit;

use Drupal\lettermint_symfony_mailer\Service\SymfonyMailerTransport;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests which transport DSNs send through Lettermint.
 */
#[CoversClass(SymfonyMailerTransport::class)]
#[Group('lettermint_symfony_mailer')]
class SymfonyMailerTransportTest extends UnitTestCase {

  /**
   * Tests whether a DSN counts as Lettermint.
   */
  #[DataProvider('providerDsns')]
  public function testIsLettermintDsn(string $dsn, bool $expected): void {
    $transport = new SymfonyMailerTransport();
    $this->assertSame($expected, $transport->isLettermintDsn($dsn));
  }

  /**
   * Provides DSNs and whether they count as Lettermint.
   *
   * @return array<string, array{string, bool}>
   *   The DSN and the expected result, keyed by case.
   */
  public static function providerDsns(): array {
    $lettermint = 'smtp://lettermint:lm_token@smtp.lettermint.co:587';
    $other = 'smtp://user:pass@mail.example.org:25';
    return [
      'Lettermint host' => [$lettermint, TRUE],
      'upper case host' => ['smtp://SMTP.Lettermint.CO', TRUE],
      'bare domain' => ['smtp://lettermint.co', TRUE],
      'other host' => [$other, FALSE],
      'lookalike suffix' => ['smtp://smtp.lettermint.co.example.org', FALSE],
      'lookalike prefix' => ['smtp://notlettermint.co', FALSE],
      'empty' => ['', FALSE],
      'failover, Lettermint first' => ["failover($lettermint $other)", TRUE],
      'failover, Lettermint second' => ["failover($other $lettermint)", FALSE],
      'failover with retry period' => ["failover($lettermint sendmail://default)?retry_period=15", TRUE],
      'roundrobin, all Lettermint' => ["roundrobin($lettermint smtp://smtp.lettermint.co:2587)", TRUE],
      'roundrobin, mixed' => ["roundrobin($lettermint $other)", FALSE],
      'nested' => ["failover(roundrobin($lettermint $lettermint) $other)", FALSE],
    ];
  }

}
