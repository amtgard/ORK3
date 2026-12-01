<?php

declare(strict_types=1);

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\KernelFactory;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\ResultCache;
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
    }

    private function ctx(?Principal $p = null): Context
    {
        $req = new Request('GET', '/v2/x', [], [], '', [], '203.0.113.9', 'rid');
        return new Context($req, $p ?? new Principal(null, 0, 'none', null, []));
    }

    public function testAccessorsThrowWhenNoKernelWasBuilt(): void
    {
        Context::useShared(null, null, null);
        $this->expectException(\LogicException::class);
        $this->ctx()->semaphore();
    }

    public function testResultCacheThrowsWhenNoKernelWasBuilt(): void
    {
        Context::useShared(null, null, null);
        $this->expectException(\LogicException::class);
        $this->ctx()->resultCache();
    }

    public function testKernelFactoryWiresSemaphoreAndResultCacheOnTheLimitersStore(): void
    {
        $store = new ArrayStore();
        KernelFactory::middleware(['ops' => []], [], ['store' => $store]);
        $ctx = $this->ctx();
        $this->assertInstanceOf(Semaphore::class, $ctx->semaphore());
        $this->assertInstanceOf(ResultCache::class, $ctx->resultCache());

        $t = $ctx->semaphore()->acquire('report', 1);
        $this->assertNotNull($t);
        $this->assertNull($ctx->semaphore()->acquire('report', 1), 'one slot, taken');
        $this->assertNotNull($store->get('sem:report:0'), 'same Store as the limiter');
        $ctx->resultCache()->set('op', ['a' => 1], ['v' => 1], 60);
        $this->assertSame(['v' => 1], $ctx->resultCache()->get('op', ['a' => 1]));
        $this->assertNotNull($store->get('rc:op:' . sha1('{"a":1}')));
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
    }

    public function testAuthorizeChecksTheLiteralAgainstTheDeclaredArgs(): void
    {
        KernelFactory::middleware(['ops' => []], [], ['store' => new ArrayStore()]);
        $this->expectException(\LogicException::class);
        $this->ctx()->authorize(['name' => 'public', 'nonsense' => 1]);
    }

    public function testAuthorizeUsesTheKernelsEngineOverride(): void
    {
        $engine = new Ork\Api\Policy\PolicyEngine(new Ork\Api\Policy\PolicyRegistry());
        KernelFactory::middleware(['ops' => []], [], ['store' => new ArrayStore(), 'engine' => $engine]);
        $this->ctx()->authorize(['name' => 'public']);
        $this->addToAssertionCount(1);
    }

    public function testExplorerAndArchiveCapsAreTunableDefaults(): void
    {
        $this->assertSame(300, Limits::EXPLORER_PER_ACTOR_DAY);
        $this->assertSame(50, Limits::DISTANCE_MATRIX_PER_ACTOR_DAY);
        $this->assertSame(50, Limits::WEATHER_ARCHIVE_PER_ACTOR_DAY);
    }
}
