<?php

declare(strict_types=1);

namespace Tests\Integration\Api\Kernel;

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\KernelFactory;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Policy\PolicySupport;
use Ork\Api\RateLimit\ArrayStore;
use PHPUnit\Framework\TestCase;

/** R-00.2 (P2-01c): Context::authorize refuses a signed-in non-admin with 403. */
final class ContextAuthorizeTest extends TestCase
{
    private mixed $gate = null;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->gate = \Ork3::$Lib->authorizationgate ?? null;
        \Ork3::$Lib->authorizationgate = new class () {
            public static int $adminId = 0;

            public function check(int $mundaneId, string $type, $id, ?string $role): bool
            {
                return $mundaneId === self::$adminId && $type === 'admin';
            }
        };
        PolicySupport::useFacts(null);
        KernelFactory::middleware(['ops' => []], [], ['store' => new ArrayStore()]);
    }

    protected function tearDown(): void
    {
        \Ork3::$Lib->authorizationgate = $this->gate;
        PolicySupport::useFacts(null);
        Context::useShared(null, null, null);
        Context::useLimiter(null);
    }

    /** @return list<int> two ordinary players (read-only lookup) */
    private function players(): array
    {
        $pdo = new \PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD);
        // read-only: two ordinary players
        $id = $pdo->query('SELECT mundane_id FROM ' . DB_PREFIX . 'mundane WHERE suspended = 0 AND restricted = 0 ORDER BY mundane_id LIMIT 2')->fetchAll(\PDO::FETCH_COLUMN);
        if (count($id) < 2) {
            $this->markTestSkipped('No ordinary player in the sandbox.');
        }
        return array_map('intval', $id);
    }

    public function testNonAdminActorIsRefusedWith403AndAdminPasses(): void
    {
        $req = new Request('GET', '/x', [], [], '', [], '203.0.113.1', 'rid');
        [$actor, $admin] = $this->players();
        \Ork3::$Lib->authorizationgate::$adminId = $admin;
        PolicySupport::useFacts(null);
        $ctx = new Context($req, new Principal(['api_key_id' => 1], $actor, 'session', 't', ['players:read']));
        try {
            $ctx->authorize(['name' => 'admin']);
            $this->fail('a non-admin must be refused');
        } catch (Problem $e) {
            $this->assertSame(403, $e->status);
        }
        (new Context($req, new Principal(['api_key_id' => 1], $admin, 'session', 't', ['players:read'])))->authorize(['name' => 'admin']);
        $this->addToAssertionCount(1);
    }
}
