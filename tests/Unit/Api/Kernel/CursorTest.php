<?php

declare(strict_types=1);

namespace Ork\Tests\Unit\Api\Kernel;

use Ork\Api\Kernel\Cursor;
use Ork\Api\Kernel\Problem;
use PHPUnit\Framework\TestCase;

final class CursorTest extends TestCase
{
    private ?string $env;

    protected function setUp(): void
    {
        $e = getenv('ENVIRONMENT');
        $this->env = $e === false ? null : $e;
        putenv('ENVIRONMENT=TEST');
        $this->override(null);
    }

    protected function tearDown(): void
    {
        $this->env === null ? putenv('ENVIRONMENT') : putenv('ENVIRONMENT=' . $this->env);
        $this->override(null);
    }

    private function override(?string $v): void
    {
        $p = new \ReflectionProperty(Cursor::class, 'secretOverride');
        $p->setAccessible(true);
        $p->setValue(null, $v);
    }

    private function assertInvalid(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Expected Problem');
        } catch (Problem $p) {
            $this->assertSame(400, $p->status);
            $this->assertSame('invalid_cursor', $p->errorCode);
        }
    }

    public function testRoundTripAndFilterOrderInsensitive(): void
    {
        $c = Cursor::encode(['id' => 42], 'listPlayers', ['a' => 1, 'b' => ['x' => 'y', 'z' => 2]]);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $c);
        $this->assertSame(['id' => 42], Cursor::decode($c, 'listPlayers', ['b' => ['z' => '2', 'x' => 'y'], 'a' => '1']));
    }

    public function testTamperingRejected(): void
    {
        $c = Cursor::encode(['id' => 1], 'op', []);
        $flip = $c[5] === 'A' ? 'B' : 'A';
        $this->assertInvalid(fn () => Cursor::decode(substr($c, 0, 5) . $flip . substr($c, 6), 'op', []));
        $this->assertInvalid(fn () => Cursor::decode('', 'op', []));
        $this->assertInvalid(fn () => Cursor::decode('!!!', 'op', []));
        $this->assertInvalid(fn () => Cursor::decode(substr($c, 0, -2), 'op', []));
    }

    public function testOperationAndFilterMismatchRejected(): void
    {
        $c = Cursor::encode(['id' => 1], 'opA', ['q' => 'a']);
        $this->assertInvalid(fn () => Cursor::decode($c, 'opB', ['q' => 'a']));
        $this->assertInvalid(fn () => Cursor::decode($c, 'opA', ['q' => 'b']));
    }

    public function testDifferentSecretRejected(): void
    {
        $c = Cursor::encode(['id' => 1], 'op', []);
        $this->override(str_repeat('k', 40));
        $this->assertInvalid(fn () => Cursor::decode($c, 'op', []));
    }

    public function testDevSecretRefusedWhenEnvironmentUnset(): void
    {
        putenv('ENVIRONMENT');
        $this->assertInvalid(fn () => Cursor::encode(['id' => 1], 'op', []));
        $this->assertInvalid(fn () => Cursor::decode('AAAAAAAAAAAAAAAAAAAAAAAAAA', 'op', []));
        putenv('ENVIRONMENT=PROD');
        $this->assertInvalid(fn () => Cursor::encode(['id' => 1], 'op', []));
    }

    public function testEmptyAndShortSecretsRefusedOutsideDev(): void
    {
        putenv('ENVIRONMENT=PROD');
        foreach (['', 'short-secret'] as $s) {
            $this->override($s);
            $this->assertInvalid(fn () => Cursor::encode([], 'op', []));
        }
    }

    public function testStrongSecretAcceptedInProd(): void
    {
        putenv('ENVIRONMENT=PROD');
        $this->override(str_repeat('s', 48));
        $c = Cursor::encode(['n' => 3], 'op', []);
        $this->assertSame(['n' => 3], Cursor::decode($c, 'op', []));
    }

    public function testNonCanonicalBase64OfAValidCursorIsRejected(): void
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
        $found = false;
        // A different last character can decode to the same bytes when the encoding leaves unused trailing bits.
        for ($n = 0; $n < 40 && !$found; $n++) {
            $c = Cursor::encode(['id' => $n], 'listPlayers', ['a' => 1]);
            $this->assertSame($c, Cursor::encode(['id' => $n], 'listPlayers', ['a' => 1]));
            if (strlen($c) % 4 === 0) {
                continue;
            }
            $bytes = base64_decode(strtr($c, '-_', '+/'), true);
            foreach (str_split($alphabet) as $ch) {
                $alt = substr($c, 0, -1) . $ch;
                if ($alt !== $c && base64_decode(strtr($alt, '-_', '+/'), true) === $bytes) {
                    $found = true;
                    $this->assertSame(['id' => $n], Cursor::decode($c, 'listPlayers', ['a' => 1]));
                    $this->assertInvalid(fn () => Cursor::decode($alt, 'listPlayers', ['a' => 1]));
                    break;
                }
            }
        }
        $this->assertTrue($found, 'no non-canonical twin found to test with');
    }
}
