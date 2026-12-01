<?php

declare(strict_types=1);

use Ork\Api\Kernel\ResultCache;
use Ork\Api\RateLimit\ArrayStore;
use Ork\Api\RateLimit\Store;
use PHPUnit\Framework\TestCase;

/** DB-free: R-00.2 ResultCache (P2-01b). */
final class ResultCacheTest extends TestCase
{
    public function testRoundTripIgnoresParameterOrder(): void
    {
        $c = new ResultCache(new ArrayStore());
        $this->assertNull($c->get('reportOp', ['a' => 1]));
        $c->set('reportOp', ['b' => [2, 3], 'a' => 1], ['rows' => [['x' => 'é/1']]], 60);
        $this->assertSame(['rows' => [['x' => 'é/1']]], $c->get('reportOp', ['a' => 1, 'b' => [2, 3]]));
        $this->assertNull($c->get('reportOp', ['a' => 1, 'b' => [3, 2]]), 'list order is significant');
        $this->assertNull($c->get('otherOp', ['a' => 1, 'b' => [2, 3]]), 'keyed by operation');
    }

    public function testInvalidUtf8InParamsIsAMissAndANoOpNeverASharedKey(): void
    {
        $c = new ResultCache(new ArrayStore());
        $c->set('op', ['q' => "\xff\xfe"], ['v' => 'A'], 60);
        $this->assertNull($c->get('op', ['q' => null]), 'invalid UTF-8 must not collide with null');
        $this->assertNull($c->get('op', ['q' => "\xff\xfe"]));
        $c->set('op', ['q' => null], ['v' => 'B'], 60);
        $this->assertSame(['v' => 'B'], $c->get('op', ['q' => null]));
        $c->set('latin', [], ['s' => "caf\xe9"], 60);
        $this->assertNull($c->get('latin', []), 'an unencodable payload is not stored');
    }

    public function testExpires(): void
    {
        $now = 1000;
        $c = new ResultCache(new ArrayStore(static function () use (&$now): int {
            return $now;
        }));
        $c->set('op', [], ['v' => 1], 10);
        $this->assertSame(['v' => 1], $c->get('op', []));
        $now += 11;
        $this->assertNull($c->get('op', []));
    }

    public function testSkipsValuesOverTheSizeLimitAndNonPositiveTtl(): void
    {
        $c = new ResultCache(new ArrayStore());
        $c->set('big', [], ['blob' => str_repeat('a', ResultCache::MAX_BYTES)], 60);
        $this->assertNull($c->get('big', []));
        $c->set('small', [], ['blob' => str_repeat('a', 1000)], 60);
        $this->assertNotNull($c->get('small', []));
        $c->set('zero', [], ['v' => 1], 0);
        $this->assertNull($c->get('zero', []));
    }

    public function testFailsOpenWhenTheStoreThrowsOrHoldsGarbage(): void
    {
        $logged = [];
        $boom = new class () implements Store {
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
        $c = new ResultCache($boom, static function (string $m) use (&$logged): void {
            $logged[] = $m;
        });
        $c->set('op', [], ['v' => 1], 60);
        $this->assertNull($c->get('op', []));
        $this->assertCount(2, $logged);

        $store = new ArrayStore();
        $c = new ResultCache($store);
        $c->set('op', [], ['v' => 1], 60);
        $key = 'rc:op:' . sha1('[]');
        $this->assertNotNull($store->get($key), 'key layout');
        $store->set($key, '{not json', 60);
        $this->assertNull($c->get('op', []));
        $store->set($key, 7, 60);
        $this->assertNull($c->get('op', []));
    }
}
