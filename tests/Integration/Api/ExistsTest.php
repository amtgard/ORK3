<?php

declare(strict_types=1);

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\V2\Support\Exists;
use PHPUnit\Framework\TestCase;

/** Exists against real rows (ephemeral fixtures; no login of any real account). */
final class ExistsTest extends TestCase
{
    use ApiReleasesConnections;

    private const MISS = 2147000000;

    private ApiFactsFixture $fx;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fx = ApiFactsFixture::create();
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
        }
    }

    private function ctx(): Context
    {
        return new Context(new Request('GET', '/v2/x', [], [], '', [], '203.0.113.9', 'rid'), new Principal(null, 0, 'none', null, []));
    }

    private function assert404(callable $f): void
    {
        try {
            $f();
            $this->fail('expected a 404');
        } catch (Problem $p) {
            $this->assertSame(404, $p->status);
        }
    }

    public function testKingdomParkPlayerUnit(): void
    {
        $k = $this->fx->firstKingdomId();
        $park = $this->fx->firstParkId($k);
        $player = $this->fx->player(['kingdom_id' => $k, 'park_id' => $park]);
        $unit = $this->fx->insert('unit', ['type' => 'Company', 'active' => 'Active']);
        $ctx = $this->ctx();

        $this->assertArrayHasKey('active', Exists::kingdom($ctx, $k));
        $this->assertSame($k, Exists::park($ctx, $park)['kingdom_id']);
        $this->assertNotNull(Exists::player($ctx, $player));
        $this->assertSame('Company', Exists::unit($ctx, $unit)['type']);

        $this->assert404(fn () => Exists::kingdom($ctx, self::MISS));
        $this->assert404(fn () => Exists::park($ctx, self::MISS));
        $this->assert404(fn () => Exists::player($ctx, self::MISS));
        $this->assert404(fn () => Exists::unit($ctx, self::MISS));
    }

    public function testPublishedEventOnly(): void
    {
        $k = $this->fx->firstKingdomId();
        $pub = $this->fx->insert('event', ['kingdom_id' => $k, 'name' => 'ExistsPub', 'status' => 'published']);
        $draft = $this->fx->insert('event', ['kingdom_id' => $k, 'name' => 'ExistsDraft', 'status' => 'draft']);
        $ctx = $this->ctx();

        $this->assertSame('published', Exists::publishedEvent($ctx, $pub)['status']);
        $this->assert404(fn () => Exists::publishedEvent($ctx, $draft));
        $this->assert404(fn () => Exists::publishedEvent($ctx, self::MISS));
    }
}
