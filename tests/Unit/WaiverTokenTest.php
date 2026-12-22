<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Waiver::signToken / parseSignToken / cleanToken: the pure per-player QR token helpers. No database. */
final class WaiverTokenTest extends TestCase
{
    private const KEY = 'k-test-key-0123456789';
    private const NOW = 1800000000;

    public function testRoundTrip(): void
    {
        $t = Waiver::signToken(123, 45, self::NOW + 100, self::KEY);
        $this->assertMatchesRegularExpression('/^123\.45\.1800000100\.[0-9a-f]{32}$/', $t);
        $this->assertSame(
            ['MundaneId' => 123, 'KingdomId' => 45, 'ExpiresAt' => self::NOW + 100],
            Waiver::parseSignToken($t, self::KEY, self::NOW)
        );
    }

    public function testWrongKeyRejected(): void
    {
        $t = Waiver::signToken(1, 2, self::NOW + 100, self::KEY);
        $this->assertNull(Waiver::parseSignToken($t, 'other-key', self::NOW));
    }

    public function testFlippedDigitInEachFieldRejected(): void
    {
        $t = Waiver::signToken(123, 45, self::NOW + 100, self::KEY);
        [$m, $k, $e, $s] = explode('.', $t);
        foreach ([[$m + 1, $k, $e, $s], [$m, $k + 1, $e, $s], [$m, $k, $e + 1, $s]] as $parts) {
            $this->assertNull(Waiver::parseSignToken(implode('.', $parts), self::KEY, self::NOW));
        }
        $s[0] = $s[0] === 'a' ? 'b' : 'a';
        $this->assertNull(Waiver::parseSignToken("$m.$k.$e.$s", self::KEY, self::NOW));
    }

    public function testExpiredRejected(): void
    {
        $t = Waiver::signToken(1, 2, self::NOW, self::KEY);
        $this->assertNull(Waiver::parseSignToken($t, self::KEY, self::NOW));
        $this->assertNull(Waiver::parseSignToken($t, self::KEY, self::NOW + 1));
        $this->assertNotNull(Waiver::parseSignToken($t, self::KEY, self::NOW - 1));
    }

    public function testMalformedShapesRejected(): void
    {
        foreach (['', '1.2.3', '1.2.3.abc', 'a.b.c.d', '1.2.3.' . str_repeat('g', 32), '1.2.3.' . str_repeat('a', 31),
                  '1.2.3.' . str_repeat('a', 33), '1.2.3.4.' . str_repeat('a', 32), '..1.' . str_repeat('a', 32)] as $bad) {
            $this->assertNull(Waiver::parseSignToken($bad, self::KEY, self::NOW), $bad);
        }
    }

    public function testCleanToken(): void
    {
        $this->assertSame('12.34.56.abcdef', Waiver::cleanToken(" 12.34.56.ABCDEF\n"));
        $this->assertSame('12.3.4.ab', Waiver::cleanToken('12.3.4.ab<xyz>'));
        $this->assertSame(80, strlen(Waiver::cleanToken(str_repeat('a', 200))));
        $this->assertSame('', Waiver::cleanToken('xyz!'));
    }
}
