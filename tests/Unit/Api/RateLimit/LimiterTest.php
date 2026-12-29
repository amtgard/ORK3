<?php

declare(strict_types=1);

namespace Tests\Unit\Api\RateLimit;

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Middleware\AuthFailGuard;
use Ork\Api\Kernel\Middleware\RateLimit;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\RateLimit\ArrayStore;
use Ork\Api\RateLimit\Limiter;
use Ork\Api\RateLimit\Limits;
use Ork\Api\RateLimit\MemcachedStore;
use Ork\Api\RateLimit\Semaphore;
use Ork\Api\RateLimit\Store;
use Ork\Api\RateLimit\UsernameFold;
use PHPUnit\Framework\TestCase;

final class LimiterTest extends TestCase
{
    private int $now = 1800000000; // minute-aligned (divisible by 60 and 900)
    private ArrayStore $store;
    /** @var string[] */
    private array $logs = [];

    protected function setUp(): void
    {
        $this->now = 1800000000;
        $this->store = new ArrayStore(fn (): int => $this->now);
        $this->logs = [];
    }

    private function limiter(?Store $store = null, ?callable $calls = null): Limiter
    {
        return new Limiter($store ?? $this->store, $calls, fn (): int => $this->now, function (string $l): void {
            $this->logs[] = $l;
        });
    }

    private function principal(int $keyId, string $type = 'secret', int $perMin = 0, int $perDay = 0): Principal
    {
        return new Principal(
            ['api_key_id' => $keyId, 'key_type' => $type, 'rate_per_minute' => $perMin, 'quota_per_day' => $perDay],
            0,
            'none',
            null,
            []
        );
    }

    private function caught(callable $fn): ?Problem
    {
        try {
            $fn();
        } catch (Problem $p) {
            return $p;
        }
        return null;
    }

    public function testAnonymousPerMinuteLimitAndResetWithNewWindow(): void
    {
        $l = $this->limiter();
        for ($i = 0; $i < Limits::ANON_PER_MINUTE; $i++) {
            $h = $l->enforce(null, '203.0.113.5');
        }
        $this->assertSame('0', $h['RateLimit-Remaining']);
        $this->assertSame('60', $h['RateLimit-Limit']);
        $p = $this->caught(fn () => $l->enforce(null, '203.0.113.5'));
        $this->assertSame(429, $p?->status);
        $this->assertSame('rate_limited', $p->errorCode);
        $this->assertSame('60', $p->headers['Retry-After']);
        $this->now += 60;
        $this->assertSame('59', $l->enforce(null, '203.0.113.5')['RateLimit-Remaining']);
    }

    public function testWindowKeyFormat(): void
    {
        $this->limiter()->hitMinute('anon', '1.2.3.4', 10);
        $this->assertSame(1, $this->store->get('rl:anon:1.2.3.4:' . intdiv($this->now, 60)));
    }

    public function testCostWeightedConsumption(): void
    {
        $l = $this->limiter();
        $h = $l->enforce(null, '203.0.113.9', 25);
        $this->assertSame('35', $h['RateLimit-Remaining']);
        $this->assertNotNull($this->caught(fn () => $l->enforce(null, '203.0.113.9', 36)));
    }

    public function testAnonymousPerIpDailyCap(): void
    {
        $l = $this->limiter();
        for ($i = 0; $i < Limits::ANON_PER_DAY; $i++) {
            $this->now = 1800000000 + $i * 20; // three hits per minute window, same UTC day
            $l->enforce(null, '198.51.100.1', 1);
        }
        $this->now = 1800000000 + Limits::ANON_PER_DAY * 20;
        $p = $this->caught(fn () => $l->enforce(null, '198.51.100.1'));
        $this->assertSame('rate_limited', $p?->errorCode);
        // A different address is unaffected.
        $this->assertArrayHasKey('RateLimit-Limit', $l->enforce(null, '198.51.100.2'));
    }

    public function testTwoKeysDoNotShareABucket(): void
    {
        $l = $this->limiter();
        $a = $this->principal(1, 'secret', 2);
        $b = $this->principal(2, 'secret', 2);
        $l->enforce($a, '1.1.1.1');
        $l->enforce($a, '1.1.1.1');
        $this->assertSame(429, $this->caught(fn () => $l->enforce($a, '1.1.1.1'))?->status);
        $this->assertSame('1', $l->enforce($b, '1.1.1.1')['RateLimit-Remaining']);
    }

    public function testKeyOverridesAndTierDefaults(): void
    {
        $l = $this->limiter();
        $this->assertSame('600', $l->enforce($this->principal(5, 'secret'), '1.1.1.1')['RateLimit-Limit']);
        $this->assertSame('300', $l->enforce($this->principal(6, 'publishable'), '1.1.1.1')['RateLimit-Limit']);
        $this->assertSame('7', $l->enforce($this->principal(7, 'secret', 7), '1.1.1.1')['RateLimit-Limit']);
    }

    public function testPublishableKeyPerIpMinuteSubLimit(): void
    {
        $l = $this->limiter();
        $p = $this->principal(9, 'publishable');
        for ($i = 0; $i < Limits::PUBLISHABLE_IP_PER_MINUTE; $i++) {
            $l->enforce($p, '192.0.2.10');
        }
        $this->assertSame(429, $this->caught(fn () => $l->enforce($p, '192.0.2.10'))?->status);
        // The refused requests were refunded on the key bucket: 120 consumed, so another
        // address sees 300 - 120 - 1 remaining, not less.
        $this->assertSame('179', $l->enforce($p, '192.0.2.11')['RateLimit-Remaining']);
    }

    public function testPublishableKeyPerIpDailySubLimit(): void
    {
        $l = $this->limiter();
        $p = $this->principal(9, 'publishable');
        // 5,000/day per IP via cost-25 calls, one per minute window (200 calls, 5,000 units).
        for ($i = 0; $i < 200; $i++) {
            $this->now = 1800000000 + $i * 60;
            $l->enforce($p, '192.0.2.10', 25);
        }
        $this->now = 1800000000 + 200 * 60;
        $e = $this->caught(fn () => $l->enforce($p, '192.0.2.10', 1));
        $this->assertSame('rate_limited', $e?->errorCode);
        $this->assertArrayHasKey('RateLimit-Limit', $l->enforce($p, '192.0.2.77', 1));
    }

    public function testDailyKeyQuotaUsesInjectedCallableAndCachesIt(): void
    {
        $calls = 0;
        $used = 99;
        $l = $this->limiter(null, function (int $keyId) use (&$calls, &$used): int {
            $calls++;
            return $used;
        });
        $p = $this->principal(3, 'secret', 0, 100);
        $l->enforce($p, '1.1.1.1');
        $this->assertSame(1, $calls);
        $used = 100;
        $l->enforce($p, '1.1.1.1'); // still cached for 60 s
        $this->assertSame(1, $calls);
        $this->now += 61;
        $e = $this->caught(fn () => $l->enforce($p, '1.1.1.1'));
        $this->assertSame(2, $calls);
        $this->assertSame(429, $e?->status);
        $this->assertSame('quota_exceeded', $e->errorCode);
        $this->assertArrayHasKey('Retry-After', $e->headers);
    }

    public function testIpv6SharesBucketWithinSlash64(): void
    {
        $this->assertSame(Limiter::ipBucketId('2001:db8:1:2:aaaa::1'), Limiter::ipBucketId('2001:db8:1:2:bbbb:cccc:dddd:eeee'));
        $this->assertNotSame(Limiter::ipBucketId('2001:db8:1:2::1'), Limiter::ipBucketId('2001:db8:1:3::1'));
        $this->assertSame('203.0.113.7', Limiter::ipBucketId('203.0.113.7'));
        $this->assertSame('203.0.113.7', Limiter::ipBucketId('::ffff:203.0.113.7'));
        $l = $this->limiter();
        for ($i = 0; $i < Limits::ANON_PER_MINUTE; $i++) {
            $l->enforce(null, '2001:db8:1:2::' . dechex($i + 1));
        }
        $this->assertNotNull($this->caught(fn () => $l->enforce(null, '2001:db8:1:2:ffff::9')));
    }

    public function testUsernameFoldSharesOneBucket(): void
    {
        $a = UsernameFold::bucketId('Bob');
        $this->assertSame($a, UsernameFold::bucketId('bob '));
        $this->assertSame($a, UsernameFold::bucketId('BÖB'));
        $this->assertNotSame($a, UsernameFold::bucketId('Rob'));
        $this->assertSame('bob', UsernameFold::fold(' BÖB '));
    }

    public function testLoginRegisterAndUsernameBucketsFailClosedWhenStoreThrows(): void
    {
        $l = $this->limiter($this->brokenStore());
        $p = $this->caught(fn () => $l->loginGate('1.1.1.1', 'u1'));
        $this->assertSame(503, $p?->status);
        $this->assertSame('unavailable', $p->errorCode);
        $this->assertSame(503, $this->caught(fn () => $l->registerGate('1.1.1.1'))?->status);
        $this->assertSame(503, $this->caught(fn () => $l->usernameAvailabilityGate('1.1.1.1', 5))?->status);
    }

    public function testAuthFailBucketFailsOpenWhenStoreThrows(): void
    {
        $l = $this->limiter($this->brokenStore());
        $l->authFailGate('1.1.1.1');
        $l->authFailed('1.1.1.1');
        $this->assertNotEmpty($this->logs);

        $guard = new AuthFailGuard($l);
        foreach (['authorization' => 'Bearer x', 'x-ork-key' => 'k'] as $h => $v) {
            $req = new Request('GET', '/v2/ping', [], [$h => $v], '', [], '1.1.1.1', '01ARZ3NDEKTSV4RRFFQ69G5FAV');
            $this->assertSame(200, $guard->handle($req, fn () => new Response(200))->status);
            $this->assertSame(401, $guard->handle($req, fn () => new Response(401))->status);
        }
        $keyless = new Request('GET', '/v2/ping', [], [], '', [], '1.1.1.1', '01ARZ3NDEKTSV4RRFFQ69G5FAV');
        $this->assertSame(200, $guard->handle($keyless, fn () => new Response(200))->status);
    }

    public function testOtherBucketsFailOpenAndLogOncePerMinute(): void
    {
        $l = $this->limiter($this->brokenStore());
        $l->enforce(null, '1.1.1.1');
        $l->enforce(null, '1.1.1.1');
        $this->assertCount(1, $this->logs);
        $this->now += 60;
        $l->enforce(null, '1.1.1.1');
        $this->assertCount(2, $this->logs);
    }

    public function testConcurrentLoginAttemptsCannotExceedUsernameLimit(): void
    {
        $l = $this->limiter();
        // 50 simultaneous attempts from distinct IPs: all reach the gate before any
        // credential check (and so any loginFailed) has happened.
        $passed = 0;
        for ($i = 0; $i < 50; $i++) {
            if ($this->caught(fn () => $l->loginGate('10.0.0.' . $i, 'u1')) === null) {
                $passed++;
            }
        }
        $this->assertSame(Limits::LOGIN_USER_FAILURES, $passed);
        $p = $this->caught(fn () => $l->loginGate('10.0.1.1', 'u1'));
        $this->assertSame('rate_limited', $p?->errorCode);
        $this->assertLessThanOrEqual(900, (int) $p->headers['Retry-After']);
        $this->assertNull($this->caught(fn () => $l->loginGate('10.0.1.2', 'other')));
        $this->now += 900; // next window
        $this->assertNull($this->caught(fn () => $l->loginGate('10.0.1.3', 'u1')));
    }

    public function testSuccessfulLoginClearsUsernameCounter(): void
    {
        $l = $this->limiter();
        for ($i = 0; $i < 4; $i++) {
            $l->loginGate('10.0.0.' . $i, 'u1');
        }
        $l->loginSucceeded('u1');
        for ($i = 0; $i < 5; $i++) {
            $l->loginGate('10.0.2.' . $i, 'u1');
        }
        $this->assertNotNull($this->caught(fn () => $l->loginGate('10.0.3.1', 'u1')));
    }

    public function testRefusalRefundsEarlierBucketsOnAnonymousPath(): void
    {
        $l = $this->limiter();
        for ($i = 0; $i < Limits::ANON_PER_DAY; $i++) {
            $this->now = 1800000000 + $i * 20;
            $l->enforce(null, '198.51.100.1');
        }
        $this->now = 1800000000 + Limits::ANON_PER_DAY * 20;
        $before = $this->store->get('rl:anon:198.51.100.1:' . intdiv($this->now, 60));
        $this->assertNotNull($this->caught(fn () => $l->enforce(null, '198.51.100.1')));
        $this->assertSame($before, $this->store->get('rl:anon:198.51.100.1:' . intdiv($this->now, 60)));
    }

    public function testQuotaRefusalRefundsKeyBucket(): void
    {
        $l = $this->limiter(null, fn (int $k): int => 100);
        $p = $this->principal(3, 'secret', 0, 100);
        $this->assertNotNull($this->caught(fn () => $l->enforce($p, '1.1.1.1')));
        $this->assertSame(0, $this->store->get('rl:key:3:' . intdiv($this->now, 60)));
    }

    public function testRegisterHourWindow(): void
    {
        $l = $this->limiter();
        for ($i = 0; $i < Limits::REGISTER_IP_PER_HOUR; $i++) {
            $this->now = 1800000000 + $i * 300;
            $l->registerGate('203.0.113.1');
        }
        $p = $this->caught(fn () => $l->registerGate('203.0.113.1'));
        $this->assertSame('rate_limited', $p?->errorCode);
        $this->assertNull($this->caught(fn () => $l->registerGate('203.0.113.2')));
        $this->now = 1800000000 + 3600; // next hour
        $this->assertNull($this->caught(fn () => $l->registerGate('203.0.113.1')));
        $this->assertSame(1, $this->store->get('rl:register:203.0.113.1:h' . gmdate('YmdH', $this->now)));
    }

    public function testUsernameAvailabilityPerActorHourLimit(): void
    {
        $l = $this->limiter();
        // Different IPs so the 5/hour per-IP username-availability bucket is not the one that binds.
        for ($i = 0; $i < Limits::USERNAME_AVAILABILITY_ACTOR_PER_HOUR; $i++) {
            $l->usernameAvailabilityGate('203.0.113.' . $i, 42);
        }
        $this->assertSame('rate_limited', $this->caught(fn () => $l->usernameAvailabilityGate('203.0.114.1', 42))?->errorCode);
        $this->assertNull($this->caught(fn () => $l->usernameAvailabilityGate('203.0.114.2', 43)));
        // The refused call refunded its IP slot.
        $this->assertSame(0, $this->store->get('rl:username_avail_ip:203.0.114.1:h' . gmdate('YmdH', $this->now)));
        // Per-IP: 5/hour, anonymous; its own bucket, so registration keeps its allowance.
        $this->assertNull($this->caught(fn () => $l->registerGate('203.0.115.1')));
        for ($i = 0; $i < 5; $i++) {
            $l->usernameAvailabilityGate('203.0.115.1', 0);
        }
        $this->assertNotNull($this->caught(fn () => $l->usernameAvailabilityGate('203.0.115.1', 0)));
    }

    public function testLoginIpLimit(): void
    {
        $l = $this->limiter();
        for ($i = 0; $i < Limits::LOGIN_IP_PER_MINUTE; $i++) {
            $l->loginGate('8.8.8.8', 'x' . $i);
        }
        $this->assertSame(429, $this->caught(fn () => $l->loginGate('8.8.8.8', 'y'))?->status);
    }

    public function testLoginKeyAndSiteThresholdsFireOnce(): void
    {
        $l = $this->limiter();
        $fired = 0;
        for ($i = 1; $i <= 205; $i++) {
            $r = $l->loginFailed('user' . $i, 77);
            $fired += $r['key_threshold'] ? 1 : 0;
        }
        $this->assertSame(1, $fired);
    }

    public function testUpstreamDailyCap(): void
    {
        $l = $this->limiter();
        for ($i = 0; $i < ORK_API_GEOCODE_DAILY_GLOBAL; $i++) {
            $this->assertTrue($l->consumeUpstream('geocode'));
        }
        $this->assertFalse($l->consumeUpstream('geocode'));
        $this->assertTrue($l->consumeUpstream('weather_archive'));
        $this->now += 86400;
        $this->assertTrue($l->consumeUpstream('geocode'));
    }

    public function testSemaphoreSlotsLeaseAndBusy(): void
    {
        $s = new Semaphore($this->store);
        $t = [];
        for ($i = 0; $i < 4; $i++) {
            $t[] = $s->acquire('report', 4);
            $this->assertNotNull($t[$i]);
        }
        $this->assertNull($s->acquire('report', 4));
        $e = $this->caught(fn () => $s->guard('report', 4, fn () => 1));
        $this->assertSame(503, $e?->status);
        $this->assertSame('busy', $e->errorCode);
        $s->release($t[0]);
        $this->assertSame(7, $s->guard('report', 4, fn () => 7));
        $this->now += 31; // leases expire
        $this->assertNotNull($s->acquire('report', 4));
    }

    public function testSemaphoreExplorerLeaseOutlivesThreeTenSecondStatements(): void
    {
        // A population run is three statements of up to 10 s each: its slot must still be held at 40 s.
        $this->assertGreaterThanOrEqual(45, Limits::EXPLORER_LEASE);
        $this->assertGreaterThan(Limits::SEMAPHORE_LEASE, Limits::EXPLORER_LEASE);
        $s = new Semaphore($this->store);
        $held = [];
        for ($i = 0; $i < Limits::EXPLORER_CONCURRENCY; $i++) {
            $held[] = $s->acquire('explorer', Limits::EXPLORER_CONCURRENCY, Limits::EXPLORER_LEASE);
        }
        $this->now += 40;
        $this->assertNull($s->acquire('explorer', Limits::EXPLORER_CONCURRENCY, Limits::EXPLORER_LEASE), 'the slots are still held after 40 s');
        $this->now += 6; // 46 s: past the explorer lease
        $this->assertNotNull($s->acquire('explorer', Limits::EXPLORER_CONCURRENCY, Limits::EXPLORER_LEASE));
        // A default-lease slot still lapses at 30 s.
        $s->acquire('report', 1);
        $this->now += 31;
        $this->assertNotNull($s->acquire('report', 1));
    }

    public function testAnErrorRaisedAfterTheLimiterStillCarriesTheRateLimitHeaders(): void
    {
        $req = new Request('GET', '/v2/ping', [], [], '', [], '203.0.113.51', '01ARZ3NDEKTSV4RRFFQ69G5FAV');
        $mw = new RateLimit($this->limiter());
        try {
            $mw->handle($req, function (Request $r): Response {
                throw new Problem(403, 'forbidden', 'Forbidden', 'no', [], ['X-Keep' => '1']);
            });
            $this->fail('the Problem must pass through');
        } catch (Problem $p) {
            $this->assertSame(403, $p->status);
            $this->assertSame('60', $p->headers['RateLimit-Limit']);
            $this->assertArrayHasKey('RateLimit-Remaining', $p->headers);
            $this->assertArrayHasKey('RateLimit-Reset', $p->headers);
            $this->assertSame('1', $p->headers['X-Keep']);
        }
    }

    public function testRateLimitMiddlewareAddsHeadersAndAuthFailGuardCounts401(): void
    {
        $req = new Request('GET', '/v2/ping', [], [], '', [], '203.0.113.50', '01ARZ3NDEKTSV4RRFFQ69G5FAV');
        $mw = new RateLimit($this->limiter());
        $resp = $mw->handle($req, fn (Request $r) => new Response(200));
        $this->assertSame('60', $resp->headers['RateLimit-Limit']);

        $guard = new AuthFailGuard($this->limiter());
        $req = new Request('GET', '/v2/ping', [], ['authorization' => 'Bearer x'], '', [], '203.0.113.50', '01ARZ3NDEKTSV4RRFFQ69G5FAV');
        for ($i = 0; $i < Limits::AUTH_FAIL_PER_MINUTE; $i++) {
            $i % 2 === 0
                ? $guard->handle($req, fn () => new Response(401))
                : $this->caught(fn () => $guard->handle($req, fn () => throw new Problem(401, 'invalid_key', 't')));
        }
        $p = $this->caught(fn () => $guard->handle($req, fn () => new Response(200)));
        $this->assertSame(429, $p?->status);
        $other = new Request('GET', '/v2/ping', [], ['authorization' => 'Bearer x'], '', [], '203.0.113.51', '01ARZ3NDEKTSV4RRFFQ69G5FAV');
        $this->assertSame(200, $guard->handle($other, fn () => new Response(200))->status);
    }

    public function testASlotTokenIsNeverReadBackAsANumber(): void
    {
        $store = $this->createMock(\Ork\Api\RateLimit\Store::class);
        $store->method('add')->willReturn(true);
        $token = (new \Ork\Api\RateLimit\Semaphore($store))->acquire('report', 1);
        $this->assertFalse(is_numeric(explode(':', (string) $token)[2]));
    }

    public function testMemcachedStubIncrementAndAddSemantics(): void
    {
        require_once dirname(__DIR__, 3) . '/Support/MemcachedStub.php';
        $m = new \MemcachedStub();
        $this->assertFalse($m->increment('k'));
        $this->assertFalse($m->decrement('k'));
        $this->assertTrue($m->add('k', 5, 120));
        $this->assertFalse($m->add('k', 9, 120));
        $this->assertSame(6, $m->increment('k'));
        $this->assertSame(10, $m->increment('k', 4));
        $this->assertSame(7, $m->decrement('k', 3));

        if (!class_exists('Memcached')) {
            class_alias(\MemcachedStub::class, 'Memcached');
        }
        // The real extension would need a server, so its client is backed by the stub here.
        $client = new class ($m) extends \Memcached {
            public function __construct(private \MemcachedStub $stub)
            {
            }

            public function increment(string $key, int $offset = 1, int $initial_value = 0, int $expiry = 0): int|false
            {
                return $this->stub->increment($key, $offset);
            }

            public function add(string $key, mixed $value, int $expiration = 0): bool
            {
                return $this->stub->add($key, $value, $expiration);
            }
        };
        $store = new MemcachedStore($client);
        $this->assertSame(1, $store->increment('rl:x', 1, 120));
        $this->assertSame(3, $store->increment('rl:x', 2, 120));
    }

    private function brokenStore(): Store
    {
        return new class () implements Store {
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
    }
}
