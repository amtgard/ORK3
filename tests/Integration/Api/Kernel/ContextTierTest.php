<?php

declare(strict_types=1);

namespace Tests\Integration\Api\Kernel;

use Ork\Api\Auth\Principal;
use Ork\Api\Auth\PrincipalFactory;
use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Subject;
use Ork\Api\Kernel\Tier;
use Ork\Api\Policy\PolicySupport;
use PHPUnit\Framework\TestCase;

/** G-17: the admin tier needs admin:read among the effective scopes; otherwise the tier is capped at officer. */
final class ContextTierTest extends TestCase
{
    private mixed $gate = null;

    protected function setUp(): void
    {
        $this->gate = \Ork3::$Lib->authorizationgate ?? null;
        \Ork3::$Lib->authorizationgate = new class () {
            public function check(int $mundaneId, string $type, $id, ?string $role): bool
            {
                return $type === 'admin';
            }
        };
        PolicySupport::useFacts(null);
    }

    protected function tearDown(): void
    {
        \Ork3::$Lib->authorizationgate = $this->gate;
    }

    private function context(array $scopes, int $actor = 7): Context
    {
        $req = new Request('GET', '/x', [], [], '', [], '203.0.113.1', 'rid');
        return new Context($req, new Principal(['api_key_id' => 1], $actor, 'session', 't', $scopes));
    }

    public function testAdminWithoutAdminReadScopeIsCappedAtOfficer(): void
    {
        $tiers = $this->context(['players:read'])->tierFor(Subject::player(99));
        $this->assertSame([Tier::PUBLIC, Tier::AUTHENTICATED, Tier::SELF, Tier::OFFICER], $tiers);
    }

    public function testAdminWithAdminReadScopeHoldsEveryTier(): void
    {
        $tiers = $this->context(['admin:read'])->tierFor(Subject::player(99));
        $this->assertSame([Tier::PUBLIC, Tier::AUTHENTICATED, Tier::SELF, Tier::OFFICER, Tier::ADMIN], $tiers);
    }

    private function chain(array $key): array
    {
        $req = new Request('GET', '/x', [], [], '', [], '203.0.113.1', 'rid');
        $p = PrincipalFactory::withActor(PrincipalFactory::forKey($key, true), 7, 'session', 't');
        return (new Context($req, $p))->tierFor(Subject::player(99));
    }

    public function testPublishableKeyHeldByAnAdminNeverReachesAdminTier(): void
    {
        $tiers = $this->chain(['api_key_id' => 1, 'key_type' => 'publishable', 'scopes' => ['players:read', 'admin:read']]);
        $this->assertNotContains(Tier::ADMIN, $tiers);
        $this->assertContains(Tier::OFFICER, $tiers);
    }

    public function testActingKeyOfAnAdminOwnerHoldsAdminOnlyWithAdminRead(): void
    {
        $with = $this->chain(['api_key_id' => 2, 'key_type' => 'secret', 'acts_as_owner' => 1, 'scopes' => ['players:read', 'admin:read']]);
        $this->assertContains(Tier::ADMIN, $with);
        $without = $this->chain(['api_key_id' => 2, 'key_type' => 'secret', 'acts_as_owner' => 1, 'scopes' => ['players:read']]);
        $this->assertNotContains(Tier::ADMIN, $without);
        $this->assertContains(Tier::OFFICER, $without);
    }
}
