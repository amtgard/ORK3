<?php

declare(strict_types=1);

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\KernelFactory;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\RateLimit\ArrayStore;
use Ork\Api\RateLimit\Limits;
use Ork\Api\RateLimit\Semaphore;
use PHPUnit\Framework\TestCase;

/** DB-free: the accessors R-00.2 adds to Context (P2-01 a, b, c, d). */
final class ContextSharedTest extends TestCase
{
    protected function tearDown(): void
    {
        Context::useShared(null, null, null);
        Context::useLimiter(null);
        Context::useBuildVersion(null);
    }

    private function ctx(?Principal $p = null): Context
    {
        $req = new Request('GET', '/v2/x', [], [], '', [], '203.0.113.9', 'rid');
        return new Context($req, $p ?? new Principal(null, 0, 'none', null, []));
    }

    private function ctxFor(string $opId): Context
    {
        $req = new Request('GET', '/v2/x', [], [], '', [], '203.0.113.9', 'rid');
        $req->route = ['id' => $opId];
        return new Context($req, new Principal(null, 0, 'none', null, []));
    }

    public function testSharedHelpersAllThrowWhenNoKernelWasBuilt(): void
    {
        Context::useShared(null, null, null);
        foreach ([
            fn () => $this->ctx()->semaphore(),
            fn () => $this->ctxFor('op')->cached([], 60, fn () => []),
            fn () => $this->ctx()->authorize(['name' => 'public']),
        ] as $call) {
            try {
                $call();
                $this->fail('expected a LogicException');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('build the kernel with KernelFactory', $e->getMessage());
            }
        }
    }

    public function testKernelFactoryWiresTheSemaphoreOnTheLimitersStore(): void
    {
        $store = new ArrayStore();
        KernelFactory::middleware(['ops' => []], [], ['store' => $store]);
        $s = $this->ctx()->semaphore();
        $this->assertInstanceOf(Semaphore::class, $s);
        $this->assertNotNull($s->acquire('report', 1));
        $this->assertNull($s->acquire('report', 1), 'one slot, taken');
        $this->assertNotNull($store->get('sem:report:0'), 'same Store as the limiter');
    }

    public function testCachedComputesOnceAndIsolatesOperations(): void
    {
        KernelFactory::middleware(['ops' => []], [], ['store' => new ArrayStore()]);
        Context::useBuildVersion('v1');
        $n = 0;
        $compute = function () use (&$n): array {
            return ['n' => ++$n];
        };
        $a = $this->ctxFor('opA');
        $this->assertSame(['n' => 1], $a->cached(['x' => 1], 60, $compute));
        $this->assertSame(['n' => 1], $this->ctxFor('opA')->cached(['x' => 1], 60, $compute));
        $this->assertSame(['n' => 2], $this->ctxFor('opB')->cached(['x' => 1], 60, $compute), 'another operation never shares a key');
        $this->assertSame(['n' => 3], $a->cached(['x' => 2], 60, $compute), 'other params, other entry');
        $this->assertSame([], $a->cached(['e' => 1], 60, fn () => []));
        $this->assertSame([], $a->cached(['e' => 1], 60, fn () => ['not' => 'run']), 'an empty array is a hit');
    }

    public function testCachedKeyChangesWithTheBuildVersion(): void
    {
        KernelFactory::middleware(['ops' => []], [], ['store' => new ArrayStore()]);
        $n = 0;
        $compute = function () use (&$n): array {
            return ['n' => ++$n];
        };
        Context::useBuildVersion('build-1');
        $this->assertSame(['n' => 1], $this->ctxFor('op')->cached([], 60, $compute));
        Context::useBuildVersion('build-2');
        $this->assertSame(['n' => 2], $this->ctxFor('op')->cached([], 60, $compute), 'a new build never serves the old shape');
        Context::useBuildVersion('build-1');
        $this->assertSame(['n' => 1], $this->ctxFor('op')->cached([], 60, $compute));
        Context::useBuildVersion(null);
        $this->ctxFor('op')->cached([], 60, $compute); // computes a version from the generated tables without error
        $this->assertGreaterThanOrEqual(3, $n);
    }

    public function testCachedClampsTheTtl(): void
    {
        $now = 1000;
        $store = new ArrayStore(static function () use (&$now): int {
            return $now;
        });
        KernelFactory::middleware(['ops' => []], [], ['store' => $store]);
        Context::useBuildVersion('v');
        $n = 0;
        $compute = function () use (&$n): array {
            return ['n' => ++$n];
        };
        $this->ctxFor('low')->cached([], -50, $compute); // clamped up to 1 s
        $now += 2;
        $this->assertSame(['n' => 2], $this->ctxFor('low')->cached([], -50, $compute), 'expired after the 1 s minimum');
        $this->assertSame(['n' => 3], $this->ctxFor('high')->cached([], 10 * 86400, $compute)); // clamped to a day
        $now += 86400 - 1;
        $this->assertSame(['n' => 3], $this->ctxFor('high')->cached([], 10 * 86400, $compute), 'still cached just inside a day');
        $now += 2;
        $this->assertSame(['n' => 4], $this->ctxFor('high')->cached([], 10 * 86400, $compute), 'gone after a day, not after ten');
    }

    public function testCachedNeedsAMatchedRoute(): void
    {
        KernelFactory::middleware(['ops' => []], [], ['store' => new ArrayStore()]);
        $this->expectException(\LogicException::class);
        $this->ctx()->cached([], 60, fn () => []);
    }

    public function testAuthorizeAllowsPublicAndRefusesNoActorWith401(): void
    {
        KernelFactory::middleware(['ops' => []], [], ['store' => new ArrayStore()]);
        $this->ctx()->authorize(['name' => 'public']);
        try {
            $this->ctx()->authorize(['name' => 'authenticated']);
            $this->fail('no actor must be refused');
        } catch (Problem $e) {
            $this->assertSame(401, $e->status);
            $this->assertSame('actor_required', $e->errorCode);
        }
        try {
            $this->ctx()->authorize(['name' => 'authenticated'], hidden: true);
            $this->fail('no actor must be refused');
        } catch (Problem $e) {
            $this->assertSame(404, $e->status);
            $this->assertSame('not_found', $e->errorCode);
        }
    }

    public function testAuthorizeChecksTheLiteralAgainstTheDeclaredArgs(): void
    {
        KernelFactory::middleware(['ops' => []], [], ['store' => new ArrayStore()]);
        $this->expectException(\LogicException::class);
        $this->ctx()->authorize(['name' => 'public', 'nonsense' => 1]);
    }

    public function testLoggerIsSharedBySemaphoreAndResultCache(): void
    {
        $lines = [];
        $boom = new class () implements \Ork\Api\RateLimit\Store {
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
        KernelFactory::middleware(['ops' => []], [], ['store' => $boom, 'logger' => static function (string $l) use (&$lines): void {
            $lines[] = $l;
        }]);
        $this->assertSame('', $this->ctx()->semaphore()->acquire('report', 1), 'fails open');
        $this->assertSame(['n' => 1], $this->ctxFor('op')->cached([], 60, fn () => ['n' => 1]));
        $this->assertCount(3, $lines, 'semaphore, cache get and cache set each log');
    }

    public function testExplorerAndArchiveCapsAreTunableDefaults(): void
    {
        $this->assertSame(300, Limits::EXPLORER_PER_ACTOR_DAY);
        $this->assertSame(50, Limits::DISTANCE_MATRIX_PER_ACTOR_DAY);
        $this->assertSame(50, Limits::WEATHER_ARCHIVE_PER_ACTOR_DAY);
    }
}
