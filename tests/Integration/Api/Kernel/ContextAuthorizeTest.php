<?php

declare(strict_types=1);

namespace Tests\Integration\Api\Kernel;

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\KernelFactory;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Policy\PolicyEngine;
use Ork\Api\Policy\PolicyRegistry;
use Ork\Api\Policy\PolicySupport;
use Ork\Api\RateLimit\ArrayStore;
use PHPUnit\Framework\TestCase;

/** R-00.2 (P2-01c): Context::authorize refusals, the fact-reference 404 conversion, hidden, and the engine override. */
final class ContextAuthorizeTest extends TestCase
{
    private mixed $gate = null;
    private \ApiFactsFixture $fx;
    private int $kingdom;
    private int $park;
    private int $actor;
    private int $admin;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->fx = \ApiFactsFixture::create();
        $tag = bin2hex(random_bytes(2));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "KA$tag", 'abbreviation' => 'KA', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "KApark$tag", 'abbreviation' => 'KP', 'active' => 'Active']);
        $this->actor = $this->fx->player(['kingdom_id' => 0, 'park_id' => 0]);
        $this->admin = $this->fx->player(['kingdom_id' => 0, 'park_id' => 0]);
        $this->fx->updatePlayer($this->actor, ['restricted' => 0]);
        $this->fx->updatePlayer($this->admin, ['restricted' => 0]);
        $this->gate = \Ork3::$Lib->authorizationgate ?? null;
        $admin = $this->admin;
        \Ork3::$Lib->authorizationgate = new class ($admin) {
            public function __construct(private int $admin)
            {
            }

            public function check(int $mundaneId, string $type, $id, ?string $role): bool
            {
                return $mundaneId === $this->admin; // the admin holds every authority, anyone else none
            }
        };
        PolicySupport::useFacts(null);
        KernelFactory::middleware(['ops' => []], [], ['store' => new ArrayStore()]);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
        }
        \Ork3::$Lib->authorizationgate = $this->gate;
        PolicySupport::useFacts(null);
        Context::useShared(null, null, null);
        Context::useLimiter(null);
    }

    private function ctx(int $actor, array $query = []): Context
    {
        $req = new Request('GET', '/x', [], [], '', [], '203.0.113.1', 'rid');
        $req->input['query'] = $query;
        return new Context($req, new Principal(['api_key_id' => 1], $actor, 'session', 't', ['players:read']));
    }

    private function statusOf(callable $f): ?int
    {
        try {
            $f();
            return null;
        } catch (Problem $e) {
            return $e->status;
        }
    }

    public function testNonAdminActorIsRefusedWith403AndAdminPasses(): void
    {
        $this->assertSame(403, $this->statusOf(fn () => $this->ctx($this->actor)->authorize(['name' => 'admin'])));
        $this->assertNull($this->statusOf(fn () => $this->ctx($this->admin)->authorize(['name' => 'admin'])));
    }

    public function testFactReferenceGivesTheSameStatusForAnExistingAndAMissingRow(): void
    {
        $policy = ['name' => 'kingdom', 'id' => ['fact' => 'park', 'id' => 'query.park_id', 'field' => 'kingdom_id'], 'role' => 'edit'];
        $existing = $this->statusOf(fn () => $this->ctx($this->actor, ['park_id' => $this->park])->authorize($policy));
        $missing = $this->statusOf(fn () => $this->ctx($this->actor, ['park_id' => 4294967290])->authorize($policy));
        $this->assertSame(404, $existing, 'the engine converts the denial of a read row to 404');
        $this->assertSame($missing, $existing);
        $this->assertNull($this->statusOf(fn () => $this->ctx($this->admin, ['park_id' => $this->park])->authorize($policy)));
    }

    public function testResolvedLiteralLeaksExistenceUnlessHidden(): void
    {
        $literal = ['name' => 'kingdom', 'id' => $this->kingdom, 'role' => 'edit'];
        $this->assertSame(403, $this->statusOf(fn () => $this->ctx($this->actor)->authorize($literal)), 'the hazard hidden: true exists for');
        $this->assertSame(404, $this->statusOf(fn () => $this->ctx($this->actor)->authorize($literal, hidden: true)));
        $this->assertSame(404, $this->statusOf(fn () => $this->ctx($this->actor)->authorize(['name' => 'kingdom', 'id' => 4294967290, 'role' => 'edit'], hidden: true)));
        $this->assertNull($this->statusOf(fn () => $this->ctx($this->admin)->authorize($literal, hidden: true)));
    }

    public function testTheKernelsEngineOverrideIsTheOneUsed(): void
    {
        $denied = [];
        $engine = (new PolicyEngine(new PolicyRegistry()))->onDenied(static function ($decision) use (&$denied): void {
            $denied[] = $decision->errorCode;
        });
        KernelFactory::middleware(['ops' => []], [], ['store' => new ArrayStore(), 'engine' => $engine]);
        $this->assertSame(403, $this->statusOf(fn () => $this->ctx($this->actor)->authorize(['name' => 'admin'])));
        $this->assertSame(['forbidden'], $denied, 'the override engine saw the denial');
    }
}
