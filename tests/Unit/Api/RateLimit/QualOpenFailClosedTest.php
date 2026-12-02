<?php

declare(strict_types=1);

namespace Tests\Unit\Api\RateLimit;

use Ork\Api\Kernel\Problem;
use Ork\Api\RateLimit\Limiter;
use Ork\Api\RateLimit\Limits;
use Ork\Api\RateLimit\Store;
use PHPUnit\Framework\TestCase;

/**
 * W-21 fix round (M-2): the daily cap on starting qualification tests (bucket `qual_open`) fails CLOSED. With the store down a
 * fail-open cap would let a script start unlimited attempts and harvest the bank, so the limiter answers 503 instead.
 */
final class QualOpenFailClosedTest extends TestCase
{
    public function testTheQualOpenBucketIsFailClosed(): void
    {
        $this->assertContains('qual_open', Limits::FAIL_CLOSED);
    }

    public function testAStoreFailureOnTheOpenCapIs503(): void
    {
        $store = new class () implements Store {
            public function increment(string $key, int $by, int $ttl): int
            {
                throw new \RuntimeException('down');
            }
            public function decrement(string $key, int $by): void
            {
                throw new \RuntimeException('down');
            }
            public function add(string $key, int|string $value, int $ttl): bool
            {
                throw new \RuntimeException('down');
            }
            public function set(string $key, int|string $value, int $ttl): void
            {
                throw new \RuntimeException('down');
            }
            public function get(string $key): int|string|null
            {
                throw new \RuntimeException('down');
            }
            public function delete(string $key): void
            {
                throw new \RuntimeException('down');
            }
        };
        $limiter = new Limiter($store, null, static fn (): int => 1800000000, static function (string $l): void {
        });
        try {
            $limiter->hitDay('qual_open', '7', 20);
            $this->fail('a store failure on qual_open must not allow the request');
        } catch (Problem $p) {
            $this->assertSame(503, $p->status);
            $this->assertSame('unavailable', $p->errorCode);
        }
    }
}
