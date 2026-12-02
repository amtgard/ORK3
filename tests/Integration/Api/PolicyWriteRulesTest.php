<?php

declare(strict_types=1);

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Policy\PolicyEngine;
use Ork\Api\Policy\PolicyRegistry;
use Ork\Api\Policy\PolicySupport;
use PHPUnit\Framework\TestCase;

/**
 * The Phase 3 policy rules of W-00.2, through the PolicyEngine:
 *
 *  - U-P3-2 / P3-22: on a write (any method but GET and HEAD), authority that rests ONLY on the global-admin grant
 *    needs `admin:write` among the key's effective scopes, else 403 `insufficient_scope`. An admin who also holds a real
 *    grant passes as before; reads are unchanged; non-admins are unaffected. Every policy class is covered, and so are the
 *    domain checks the policies (and later the handler) call.
 *  - P3-04: `event(...)`/`org` type event and `attendance.scope` on an event answer 404 to a refused caller of a draft
 *    they may not see, exactly EventCapPolicy's rule.
 *  - P3-05: the `bonus_granter` fact kind and the artisan's `line_id`.
 */
final class PolicyWriteRulesTest extends TestCase
{
    use ApiReleasesConnections;

    private const WRITES = ['POST', 'PUT', 'PATCH', 'DELETE'];

    private ApiFactsFixture $fx;
    private PolicyEngine $engine;
    /** @var list<array{string,string,int}> */
    private array $denials = [];
    private int $kA;
    private int $kB;
    private int $parkA;
    private int $parkB;
    private int $offA;        // kingdom A officer (create)
    private int $offParkA;    // park A officer (edit)
    private int $offB;        // kingdom B officer (create)
    private int $admin;       // global admin, no scoped grant
    private int $adminPark;   // global admin who also holds an edit grant on park A
    private int $plainA;
    private int $plainB;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        PolicySupport::useFacts(null);
        $this->fx = ApiFactsFixture::create();
        $this->engine = (new PolicyEngine(new PolicyRegistry()))->onDenied(function ($d, $p, $r): void {
            $this->denials[] = [$d->outcome, $d->errorCode, $p->actorId];
        });
        $tag = bin2hex(random_bytes(2));
        $mk = fn (string $n) => $this->fx->insert('kingdom', ['name' => "PW$n$tag", 'abbreviation' => 'PW', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->kA = $mk('A');
        $this->kB = $mk('B');
        $park = fn (int $k) => $this->fx->insert('park', ['kingdom_id' => $k, 'name' => "PWpark$tag", 'abbreviation' => 'PP', 'active' => 'Active']);
        $this->parkA = $park($this->kA);
        $this->parkB = $park($this->kB);
        $pl = fn (int $k, int $p) => $this->fx->player(['kingdom_id' => $k, 'park_id' => $p]);
        $this->offA = $pl($this->kA, $this->parkA);
        $this->offParkA = $pl($this->kA, $this->parkA);
        $this->offB = $pl($this->kB, $this->parkB);
        $this->admin = $pl($this->kA, $this->parkA);
        $this->adminPark = $pl($this->kA, $this->parkA);
        $this->plainA = $pl($this->kA, $this->parkA);
        $this->plainB = $pl($this->kB, $this->parkB);
        $this->grant($this->offA, ['kingdom_id' => $this->kA], 'create');
        $this->grant($this->offParkA, ['park_id' => $this->parkA], 'edit');
        $this->grant($this->offB, ['kingdom_id' => $this->kB], 'create');
        $this->grant($this->admin, [], 'admin');
        $this->grant($this->adminPark, [], 'admin');
        $this->grant($this->adminPark, ['park_id' => $this->parkA], 'edit');
    }

    protected function tearDown(): void
    {
        PolicySupport::useFacts(null);
        if (isset($this->fx)) {
            $this->fx->cleanup();
        }
    }

    private function grant(int $player, array $scope, string $role): int
    {
        return $this->fx->insert('authorization', array_merge(['mundane_id' => $player, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role], $scope));
    }

    /** Key kinds: pub (publishable), secret (no admin:write), adminw (secret with admin:write), acting (acts as owner). */
    private function principal(int $actor, string $key): Principal
    {
        [$row, $scopes, $via] = match ($key) {
            'pub' => [['api_key_id' => 1, 'key_type' => 'publishable'], ['players:write'], 'session'],
            'secret' => [['api_key_id' => 2, 'key_type' => 'secret'], ['players:write', 'admin:read'], 'session'],
            'adminw' => [['api_key_id' => 3, 'key_type' => 'secret'], ['players:write', 'admin:read', 'admin:write'], 'session'],
            'acting' => [['api_key_id' => 4, 'key_type' => 'secret', 'acts_as_owner' => 1, 'owner_mundane_id' => $actor], ['players:write'], 'service_key'],
        };
        return new Principal($row, $actor, $actor > 0 ? $via : 'none', null, $scopes);
    }

    private function request(string $method, array $params = [], array $body = [], array $query = []): Request
    {
        $r = new Request($method, '/v2/x', [], [], '', [], '127.0.0.1', '01ARZ3NDEKTSV4RRFFQ69G5FAV');
        $r->params = $params;
        $r->input = ['query' => $query, 'body' => $body];
        return $r;
    }

    /** "200", or "<status> <code>" of the refusal. */
    private function answer(array $policy, int $actor, string $method = 'POST', string $key = 'pub', array $params = [], array $body = [], array $query = []): string
    {
        PolicySupport::useFacts(null); // one request
        try {
            $this->engine->enforce($policy, $this->principal($actor, $key), $this->request($method, $params, $body, $query));
            return '200';
        } catch (Problem $p) {
            return $p->status . ' ' . $p->errorCode;
        }
    }

    // ---- U-P3-2: admin-only authority on writes ---------------------------------------------------

    public function testAnAdminWithoutAScopedGrantIsRefusedEveryWriteMethodWithoutAdminWrite(): void
    {
        $park = ['name' => 'park', 'id' => 'path.park_id', 'role' => 'edit'];
        $a = ['park_id' => $this->parkB];
        foreach (self::WRITES as $m) {
            $this->assertSame('403 insufficient_scope', $this->answer($park, $this->admin, $m, 'pub', $a), "$m publishable");
            $this->assertSame('403 insufficient_scope', $this->answer($park, $this->admin, $m, 'secret', $a), "$m secret without admin:write");
            $this->assertSame('403 insufficient_scope', $this->answer($park, $this->admin, $m, 'acting', $a), "$m acting key");
            $this->assertSame('200', $this->answer($park, $this->admin, $m, 'adminw', $a), "$m secret with admin:write");
        }
        foreach (['OPTIONS', 'TRACE', 'post'] as $m) {
            $this->assertSame('403 insufficient_scope', $this->answer($park, $this->admin, $m, 'pub', $a), "$m is not a read");
        }
    }

    public function testReadsAreUnchanged(): void
    {
        $park = ['name' => 'park', 'id' => 'path.park_id', 'role' => 'edit'];
        foreach (['GET', 'HEAD'] as $m) {
            foreach (['pub', 'secret', 'acting', 'adminw'] as $k) {
                $this->assertSame('200', $this->answer($park, $this->admin, $m, $k, ['park_id' => $this->parkB]), "$m $k");
            }
        }
        $this->assertSame('200', $this->answer(['name' => 'admin'], $this->admin, 'GET', 'pub'));
    }

    public function testAnAdminHoldingARealGrantPassesOnAPublishableKey(): void
    {
        $park = fn (int $id, string $role = 'edit') => ['name' => 'park', 'id' => $id, 'role' => $role];
        $this->assertSame('200', $this->answer($park($this->parkA), $this->adminPark, 'PATCH', 'pub'));
        $this->assertSame('200', $this->answer($park($this->parkA), $this->adminPark, 'DELETE', 'acting'));
        $this->assertSame('403 insufficient_scope', $this->answer($park($this->parkB), $this->adminPark, 'PATCH', 'pub'), 'the grant is on park A only');
        $this->assertSame('403 insufficient_scope', $this->answer($park($this->parkA, 'create'), $this->adminPark, 'PATCH', 'pub'), 'an edit grant is not create');
        $this->assertSame('403 insufficient_scope', $this->answer(['name' => 'kingdom', 'id' => $this->kA, 'role' => 'edit'], $this->adminPark, 'PATCH', 'pub'), 'a park grant does not climb');
        // `any`: one real branch is enough.
        $any = ['any' => [$park($this->parkB), $park($this->parkA)]];
        $this->assertSame('200', $this->answer($any, $this->adminPark, 'POST', 'pub'));
        // `all`: every branch needs real authority.
        $all = ['all' => [$park($this->parkA), $park($this->parkB)]];
        $this->assertSame('403 insufficient_scope', $this->answer($all, $this->adminPark, 'POST', 'pub'));
        $this->assertSame('200', $this->answer($all, $this->adminPark, 'POST', 'adminw'));
    }

    public function testNonAdminsAreUnaffected(): void
    {
        $park = fn (int $id) => ['name' => 'park', 'id' => $id, 'role' => 'edit'];
        foreach (['GET', 'POST', 'DELETE'] as $m) {
            $this->assertSame('200', $this->answer($park($this->parkA), $this->offA, $m, 'pub'), $m);
            $this->assertSame('200', $this->answer($park($this->parkA), $this->offParkA, $m, 'pub'), $m);
            $this->assertSame('403 forbidden', $this->answer($park($this->parkA), $this->offB, $m, 'pub'), "$m cross-tenant stays forbidden");
            $this->assertSame('403 forbidden', $this->answer($park($this->parkA), $this->plainA, $m, 'secret'), $m);
            $this->assertSame('403 forbidden', $this->answer(['name' => 'admin'], $this->offA, $m, 'adminw'), "$m: admin:write is no authority by itself");
        }
    }

    public function testUnknownRowsAndMismatchedChildrenStay404(): void
    {
        $this->assertSame('404 not_found', $this->answer(['name' => 'park', 'id' => 2147000000, 'role' => 'edit'], $this->admin, 'POST', 'pub'));
        $court = $this->fx->insert('court', ['kingdom_id' => $this->kB, 'park_id' => 0, 'status' => 'draft']);
        $other = $this->fx->insert('court', ['kingdom_id' => $this->kB, 'park_id' => 0, 'status' => 'draft']);
        $line = $this->fx->insert('court_award', ['court_id' => $court]);
        $viaLine = ['name' => 'court.manage', 'court' => ['fact' => 'court_line', 'id' => 'path.line_id', 'field' => 'court_id', 'parent' => 'path.court_id']];
        $this->assertSame('404 not_found', $this->answer($viaLine, $this->admin, 'PATCH', 'pub', ['court_id' => $other, 'line_id' => $line]), 'a line under another court is 404 before insufficient_scope');
        $this->assertSame('403 insufficient_scope', $this->answer($viaLine, $this->admin, 'PATCH', 'pub', ['court_id' => $court, 'line_id' => $line]));
        $this->assertSame('200', $this->answer($viaLine, $this->admin, 'PATCH', 'adminw', ['court_id' => $court, 'line_id' => $line]));
    }

    public function testInsufficientScopeIsAuditedAsADenialAndExplainsItself(): void
    {
        $this->denials = [];
        PolicySupport::useFacts(null);
        try {
            $this->engine->enforce(['name' => 'kingdom', 'id' => $this->kB, 'role' => 'edit'], $this->principal($this->admin, 'pub'), $this->request('PUT'));
            $this->fail('allowed');
        } catch (Problem $p) {
            $this->assertSame([403, 'insufficient_scope'], [$p->status, $p->errorCode]);
            $this->assertStringContainsString('admin:write', (string) $p->detail);
        }
        $this->assertSame([['deny', 'insufficient_scope', $this->admin]], $this->denials);
    }

    /**
     * Every policy class that grants authority, on a write: the admin without a scoped grant is refused with
     * insufficient_scope through a publishable key and passes with admin:write; a kingdom-B officer still passes.
     */
    public function testEveryAuthorityPolicyIsCovered(): void
    {
        $eB = $this->fx->insert('event', ['kingdom_id' => $this->kB, 'park_id' => $this->parkB, 'unit_id' => 0, 'mundane_id' => $this->plainB, 'name' => 'PW event', 'status' => 'published']);
        $oB = $this->fx->insert('event_calendardetail', ['event_id' => $eB]);
        $attB = $this->fx->insert('attendance', ['mundane_id' => $this->plainB, 'park_id' => $this->parkB, 'kingdom_id' => $this->kB, 'event_id' => 0, 'event_calendardetail_id' => 0]);
        $unit = $this->fx->insert('unit', ['type' => 'Company', 'name' => 'PW unit']);
        $this->fx->insert('unit_mundane', ['unit_id' => $unit, 'mundane_id' => $this->plainB, 'active' => 'Active']);
        $this->grant($this->offB, ['unit_id' => $unit], 'create');
        $item = $this->fx->insert('calendar_item', ['kingdom_id' => $this->kB, 'park_id' => $this->parkB, 'is_officer_only' => 0, 'is_locals_only' => 0]);
        $court = $this->fx->insert('court', ['kingdom_id' => $this->kB, 'park_id' => $this->parkB, 'status' => 'draft']);
        $attempt = $this->fx->insert('qual_attempt', ['player_id' => $this->plainB, 'kingdom_id' => $this->kB, 'test_type' => 'reeve']);
        $survey = $this->fx->insert('survey', [
            'scope_type' => 'kingdom', 'scope_id' => $this->kB, 'title' => 'PW survey', 'slug' => 'pw' . bin2hex(random_bytes(6)),
            'created_by' => $this->offB, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $cases = [
            'park' => [['name' => 'park', 'id' => $this->parkB, 'role' => 'edit'], [], []],
            'kingdom' => [['name' => 'kingdom', 'id' => $this->kB, 'role' => 'create'], [], []],
            'event' => [['name' => 'event', 'id' => $eB, 'role' => 'edit'], [], []],
            'unit' => [['name' => 'unit', 'id' => $unit, 'role' => 'edit'], [], []],
            'org park' => [['name' => 'org', 'type' => 'park', 'id' => $this->parkB, 'role' => 'edit'], [], []],
            'org kingdom' => [['name' => 'org', 'type' => 'kingdom', 'id' => $this->kB, 'role' => 'edit'], [], []],
            'org event' => [['name' => 'org', 'type' => 'event', 'id' => $eB, 'role' => 'edit'], [], []],
            'org unit' => [['name' => 'org', 'type' => 'unit', 'id' => $unit, 'role' => 'edit'], [], []],
            'player.officer' => [['name' => 'player.officer', 'player' => 'path.player_id', 'role' => 'edit'], ['player_id' => $this->plainB], []],
            'self_or_officer' => [['name' => 'self_or_officer', 'player' => 'path.player_id'], ['player_id' => $this->plainB], []],
            'attendance.scope park' => [['name' => 'attendance.scope', 'park' => 'body.park_id'], [], ['park_id' => $this->parkB]],
            'attendance.scope kingdom' => [['name' => 'attendance.scope', 'kingdom' => 'body.kingdom_id'], [], ['kingdom_id' => $this->kB]],
            'attendance.scope event' => [['name' => 'attendance.scope', 'event' => 'body.event_id'], [], ['event_id' => $eB]],
            'attendance.scope occurrence' => [['name' => 'attendance.scope', 'occurrence' => 'body.occurrence_id'], [], ['occurrence_id' => $oB]],
            'attendance.scope row' => [['name' => 'attendance.scope', 'attendance' => 'path.attendance_id'], ['attendance_id' => $attB], []],
            'event.cap manage' => [['name' => 'event.cap', 'event' => 'path.event_id', 'cap' => 'manage'], ['event_id' => $eB], []],
            'event.cap attendance' => [['name' => 'event.cap', 'occurrence' => 'path.occurrence_id', 'cap' => 'attendance'], ['occurrence_id' => $oB], []],
            'calendar_item.manage' => [['name' => 'calendar_item.manage', 'item' => 'path.item_id'], ['item_id' => $item], []],
            'court.manage' => [['name' => 'court.manage', 'court' => 'path.court_id'], ['court_id' => $court], []],
            'court.scope' => [['name' => 'court.scope', 'kingdom' => 'path.kingdom_id'], ['kingdom_id' => $this->kB], []],
            'qualtest.manage' => [['name' => 'qualtest.manage', 'kingdom' => 'path.kingdom_id'], ['kingdom_id' => $this->kB], []],
            'qualtest.attempt' => [['name' => 'qualtest.attempt', 'attempt' => 'path.attempt_id'], ['attempt_id' => $attempt], []],
            'survey.create kingdom' => [['name' => 'survey.create', 'scope_type' => 'body.scope_type', 'scope_id' => 'body.scope_id'], [], ['scope_type' => 'kingdom', 'scope_id' => $this->kB]],
            'survey.manage' => [['name' => 'survey.manage', 'survey' => 'path.survey_id'], ['survey_id' => $survey], []],
            'survey.results' => [['name' => 'survey.results', 'survey' => 'path.survey_id'], ['survey_id' => $survey], []],
            'unit.officer' => [['name' => 'unit.officer', 'id' => 'path.unit_id'], ['unit_id' => $unit], []],
        ];
        foreach ($cases as $label => [$policy, $params, $body]) {
            $this->assertSame('200', $this->answer($policy, $this->admin, 'GET', 'pub', $params, $body), "$label: an admin reads (P2-28)");
            $this->assertSame('403 insufficient_scope', $this->answer($policy, $this->admin, 'POST', 'pub', $params, $body), "$label: admin, publishable");
            $this->assertSame('403 insufficient_scope', $this->answer($policy, $this->admin, 'POST', 'acting', $params, $body), "$label: admin, acting key");
            $this->assertSame('200', $this->answer($policy, $this->admin, 'POST', 'adminw', $params, $body), "$label: admin with admin:write");
            $this->assertSame('200', $this->answer($policy, $this->offB, 'POST', 'pub', $params, $body), "$label: the real officer");
        }
        // The global-only policies.
        foreach ([['name' => 'admin'], ['name' => 'org', 'type' => 'ork', 'id' => 0, 'role' => 'edit']] as $policy) {
            $this->assertSame('403 insufficient_scope', $this->answer($policy, $this->admin, 'POST', 'pub'));
            $this->assertSame('403 insufficient_scope', $this->answer($policy, $this->admin, 'POST', 'secret'));
            $this->assertSame('200', $this->answer($policy, $this->admin, 'POST', 'adminw'));
        }
        $orkSurvey = ['name' => 'survey.create', 'scope_type' => 'body.scope_type', 'scope_id' => 'body.scope_id'];
        $this->assertSame('403 insufficient_scope', $this->answer($orkSurvey, $this->admin, 'POST', 'pub', [], ['scope_type' => 'ork', 'scope_id' => 0]));
        $this->assertSame('200', $this->answer($orkSurvey, $this->admin, 'POST', 'adminw', [], ['scope_type' => 'ork', 'scope_id' => 0]));
    }

    public function testThePolicyFreePoliciesAreUntouched(): void
    {
        foreach ([['name' => 'authenticated'], ['name' => 'domain'], ['name' => 'self', 'player' => 'path.player_id']] as $policy) {
            $this->assertSame('200', $this->answer($policy, $this->admin, 'POST', 'pub', ['player_id' => $this->admin]), (string) $policy['name']);
        }
    }

    /**
     * The mask stays on for the rest of a write request, so the handler's domain call is judged the same way (a `domain`
     * route, or a domain check broader than the route's policy). A read request, the next request, and useFacts(null)
     * lift it.
     */
    public function testDomainAuthorityIsMaskedForTheRestOfTheWrite(): void
    {
        $original = \Ork3::$Lib->authorization;
        $originalGate = \Ork3::$Lib->authorizationgate;
        $this->assertTrue((bool) \Ork3::$Lib->authorization->HasAuthority($this->admin, 'Park', $this->parkB, 'edit'));

        $this->assertSame('200', $this->answer(['name' => 'domain'], $this->admin, 'POST', 'pub'));
        $this->assertTrue(PolicySupport::adminMasked());
        $auth = \Ork3::$Lib->authorization;
        $this->assertInstanceOf(\Authorization::class, $auth);
        $this->assertFalse((bool) $auth->HasAuthority($this->admin, 'Park', $this->parkB, 'edit'), 'the domain sees no global grant');
        $this->assertFalse((bool) $auth->HasAuthority($this->admin, 'admin', 0, 'edit'));
        $this->assertFalse((bool) \Ork3::$Lib->bonuscredit->isOrkAdmin($this->admin));
        $this->assertFalse((bool) \Ork3::$Lib->court->canManage($this->admin, $this->kB, $this->parkB));
        $this->assertFalse((bool) $auth->HasUnitOfficerAuthority($this->admin, $this->fx->insert('unit', ['type' => 'Company', 'name' => 'PW mask unit'])));
        $this->assertFalse(PolicySupport::isAdmin($this->admin));
        $this->assertFalse(PolicySupport::gate($this->admin, 'Park', $this->parkB, 'edit'));
        $this->assertFalse(\Ork3::$Lib->authorizationgate->check($this->admin, 'Park', $this->parkB, 'edit'), 'a handler asking the gate directly');
        $this->assertFalse(\Ork3::$Lib->authorizationgate->check($this->admin, 'admin', 0, 'edit'));
        $this->assertInstanceOf(\AuthorizationGate::class, \Ork3::$Lib->authorizationgate);
        // Context::domain hands out the masked classes too (Authorization's own writes check through $this).
        $ctx = new \Ork\Api\Kernel\Context($this->request('POST'), $this->principal($this->admin, 'pub'));
        $this->assertFalse((bool) $ctx->domain(\Authorization::class)->HasAuthority($this->admin, 'Park', $this->parkB, 'create'));
        $this->assertFalse($ctx->domain('authorizationgate')->check($this->admin, 'Park', $this->parkB, 'edit'));
        $this->assertNotInstanceOf(\Ork\Api\Policy\PolicySupport::class, $ctx->domain(\Player::class));
        $this->assertSame(0, (int) $auth->IsAuthorized(''), 'the other Authorization methods are inherited unchanged');

        // A real grant still counts inside the mask.
        $this->assertSame('200', $this->answer(['name' => 'domain'], $this->adminPark, 'POST', 'pub'));
        $this->assertTrue((bool) \Ork3::$Lib->authorization->HasAuthority($this->adminPark, 'Park', $this->parkA, 'edit'));
        $this->assertFalse((bool) \Ork3::$Lib->authorization->HasAuthority($this->adminPark, 'Park', $this->parkB, 'edit'));

        // A non-admin's write is not masked at all.
        $this->assertSame('200', $this->answer(['name' => 'domain'], $this->offA, 'POST', 'pub'));
        $this->assertFalse(PolicySupport::adminMasked());
        $this->assertSame($original, \Ork3::$Lib->authorization);

        // admin:write: not masked.
        $this->assertSame('200', $this->answer(['name' => 'domain'], $this->admin, 'POST', 'adminw'));
        $this->assertFalse(PolicySupport::adminMasked());

        // The next request (a read) lifts it, and so does useFacts(null).
        $this->answer(['name' => 'domain'], $this->admin, 'POST', 'pub');
        $this->assertTrue(PolicySupport::adminMasked());
        $this->answer(['name' => 'domain'], $this->admin, 'GET', 'pub');
        $this->assertFalse(PolicySupport::adminMasked());
        $this->assertSame($original, \Ork3::$Lib->authorization);
        $this->assertTrue(PolicySupport::isAdmin($this->admin));
        $this->answer(['name' => 'domain'], $this->admin, 'POST', 'pub');
        PolicySupport::useFacts(null);
        $this->assertFalse(PolicySupport::adminMasked());
        $this->assertSame($original, \Ork3::$Lib->authorization);
        $this->assertSame($originalGate, \Ork3::$Lib->authorizationgate);
        $ctx = new \Ork\Api\Kernel\Context($this->request('GET'), $this->principal($this->admin, 'pub'));
        $this->assertTrue((bool) $ctx->domain(\Authorization::class)->HasAuthority($this->admin, 'Park', $this->parkB, 'create'), 'unmasked again');
        $this->assertTrue(\Ork3::$Lib->authorizationgate->check($this->admin, 'Park', $this->parkB, 'edit'));
    }

    /** A mask left on by an earlier write in the same process never hides the admin from the next request's decision. */
    public function testAStaleMaskCannotLiftItself(): void
    {
        $park = ['name' => 'park', 'id' => $this->parkB, 'role' => 'edit'];
        $p = $this->principal($this->admin, 'pub');
        $this->engine->enforce(['name' => 'domain'], $p, $this->request('POST'));
        $this->assertTrue(PolicySupport::adminMasked());
        // no reset in between: the next write request is still recognised as an admin's and masked
        try {
            $this->engine->enforce($park, $p, $this->request('PATCH'));
            $this->fail('allowed');
        } catch (Problem $e) {
            $this->assertSame('insufficient_scope', $e->errorCode);
        }
        $this->engine->enforce($park, $this->principal($this->admin, 'adminw'), $this->request('PATCH'));
        $this->assertFalse(PolicySupport::adminMasked());
    }

    /** Ruling on concern 1: the read-only POSTs of PolicySupport::READ_ONLY_OPERATIONS are reads; any other id is a write. */
    public function testReadOnlyPostOperationsAreNotMasked(): void
    {
        $park = ['name' => 'park', 'id' => $this->parkB, 'role' => 'edit'];
        foreach (array_keys(PolicySupport::READ_ONLY_OPERATIONS) as $id) {
            $r = $this->request('POST');
            $r->route = ['id' => $id];
            PolicySupport::useFacts(null);
            $this->engine->enforce($park, $this->principal($this->admin, 'pub'), $r);
            $this->assertFalse(PolicySupport::adminMasked(), $id);
        }
        foreach (['createPlayerNote', 'createSession', '', 'queryreportspopulation'] as $id) {
            $r = $this->request('POST');
            $r->route = $id === '' ? null : ['id' => $id];
            PolicySupport::useFacts(null);
            try {
                $this->engine->enforce($park, $this->principal($this->admin, 'pub'), $r);
                $this->fail("$id allowed");
            } catch (Problem $e) {
                $this->assertSame('insufficient_scope', $e->errorCode, $id);
            }
        }
    }

    /**
     * Fix round 2, C1 (review probe MaskTargetProbeTest): the mask hides the ACTOR's global grant only. Domain guards
     * that protect an admin TARGET still see that target as an admin, so a masked admin holding a park grant cannot get
     * past "Only an Admin may update an Admin" (Player::UpdatePlayer) or Legend::holdsRoleBeyond.
     */
    public function testTheMaskHidesOnlyTheActorsGlobalGrant(): void
    {
        $target = $this->fx->player(['kingdom_id' => $this->kA, 'park_id' => $this->parkA]);
        $this->grant($target, [], 'admin');
        $guardFires = fn (int $requester): bool => (bool) \Ork3::$Lib->authorization->HasAuthority($target, AUTH_ADMIN, 0, AUTH_EDIT)
            && !(bool) \Ork3::$Lib->authorization->HasAuthority($requester, AUTH_ADMIN, 0, AUTH_EDIT);
        $this->assertTrue($guardFires($this->offParkA), 'unmasked: a park officer may not update an admin');

        // A masked write by the admin holding a park A grant (the policy passes on that grant).
        $this->assertSame('200', $this->answer(['name' => 'park', 'id' => $this->parkA, 'role' => 'edit'], $this->adminPark, 'PATCH', 'pub'));
        $this->assertTrue(PolicySupport::adminMasked());
        $this->assertSame($this->adminPark, PolicySupport::maskedActor());

        $auth = \Ork3::$Lib->authorization;
        $this->assertTrue((bool) $auth->HasAuthority($target, AUTH_ADMIN, 0, AUTH_EDIT), 'the TARGET admin is still an admin');
        $this->assertFalse((bool) $auth->HasAuthority($this->adminPark, AUTH_ADMIN, 0, AUTH_EDIT), 'the actor is masked');
        $this->assertTrue($guardFires($this->adminPark), 'UpdatePlayer\'s "Only an Admin may update an Admin" still fires for the masked admin');
        $this->assertTrue((bool) $auth->HasAuthority($target, 'Park', $this->parkB, 'edit'), 'another admin keeps reach everywhere');
        $this->assertTrue((bool) \Ork3::$Lib->authorizationgate->check($target, 'admin', 0, 'edit'));
        $this->assertTrue(PolicySupport::isAdmin($target));
        $this->assertFalse(PolicySupport::isAdmin($this->adminPark));
        $this->assertTrue(PolicySupport::gate($target, 'Park', $this->parkB, 'edit'));
        $this->assertFalse(PolicySupport::gate($this->adminPark, 'Park', $this->parkB, 'edit'));
        $ctx = new \Ork\Api\Kernel\Context($this->request('PATCH'), $this->principal($this->adminPark, 'pub'));
        $this->assertTrue((bool) $ctx->domain(\Authorization::class)->HasAuthority($target, AUTH_ADMIN, 0, AUTH_EDIT));
        $this->assertTrue((bool) \Ork3::$Lib->bonuscredit->isOrkAdmin($target));
        // Legend::holdsRoleBeyond: the target admin holds a role beyond the masked actor.
        $m = new ReflectionMethod(\Legend::class, 'holdsRoleBeyond');
        $m->setAccessible(true);
        $this->assertTrue((bool) $m->invoke(null, $this->adminPark, $target));
        // A non-admin target is unaffected either way, and the actor's own real grant still counts.
        $this->assertFalse((bool) $auth->HasAuthority($this->plainB, 'Park', $this->parkA, 'edit'));
        $this->assertTrue((bool) $auth->HasAuthority($this->adminPark, 'Park', $this->parkA, 'edit'));
    }

    public function testARefusedMaskedWriteLeavesTheMaskOn(): void
    {
        $this->assertSame('403 insufficient_scope', $this->answer(['name' => 'park', 'id' => $this->parkB, 'role' => 'edit'], $this->admin, 'POST', 'pub'));
        $this->assertTrue(PolicySupport::adminMasked(), 'a later handler-time authorize() of the same request is judged the same way');
        $this->assertFalse((bool) \Ork3::$Lib->authorization->HasAuthority($this->admin, 'Park', $this->parkB, 'edit'));
    }

    // ---- P3-04: the draft rule on event( ... ) and attendance.scope -----------------------------------

    public function testEventPolicyAnswersAHiddenDraftLikeAMissingRow(): void
    {
        $d = $this->fx->insert('event', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'unit_id' => 0, 'mundane_id' => $this->plainA, 'name' => 'PW draft', 'status' => 'draft']);
        $o = $this->fx->insert('event_calendardetail', ['event_id' => $d]);
        $this->fx->insert('event_staff', ['event_calendardetail_id' => $o, 'mundane_id' => $this->plainB, 'can_attendance' => 0, 'can_manage' => 0, 'can_schedule' => 1, 'can_feast' => 0]);
        $event = ['name' => 'event', 'id' => 'path.event_id', 'role' => 'edit'];
        $org = ['name' => 'org', 'type' => 'event', 'id' => 'path.event_id', 'role' => 'edit'];
        $a = ['event_id' => $d];
        foreach (['GET', 'PATCH'] as $m) {
            foreach ([$event, $org] as $p) {
                $this->assertSame('404 not_found', $this->answer($p, $this->offB, $m, 'pub', $a), "$m {$p['name']}: cross-tenant officer, hidden draft");
                $this->assertSame('403 forbidden', $this->answer($p, $this->plainB, $m, 'pub', $a), "$m {$p['name']}: staff may see the draft");
                $this->assertSame('200', $this->answer($p, $this->offA, $m, 'pub', $a), "$m {$p['name']}: kingdom officer");
                $this->assertSame('200', $this->answer($p, $this->plainA, $m, 'pub', $a), "$m {$p['name']}: the creator");
                $this->assertSame('404 not_found', $this->answer($p, $this->offB, $m, 'pub', ['event_id' => 2147000000]));
            }
        }
        $this->assertSame('200', $this->answer($event, $this->admin, 'GET', 'pub', $a), 'an admin reads a draft');
        $this->assertSame('403 insufficient_scope', $this->answer($event, $this->admin, 'PATCH', 'pub', $a), 'masked, the admin is told why');
        $this->assertSame('200', $this->answer($event, $this->admin, 'PATCH', 'adminw', $a));
        // A published event keeps the plain 403.
        $p = $this->fx->insert('event', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'unit_id' => 0, 'mundane_id' => $this->plainA, 'name' => 'PW pub', 'status' => 'published']);
        $this->assertSame('403 forbidden', $this->answer($event, $this->offB, 'PATCH', 'pub', ['event_id' => $p]));
        // Park and kingdom policies are untouched by the draft rule.
        $this->assertSame('403 forbidden', $this->answer(['name' => 'park', 'id' => $this->parkA, 'role' => 'edit'], $this->offB, 'PATCH', 'pub'));
    }

    public function testAttendanceScopeAnswersAHiddenDraftLikeAMissingRow(): void
    {
        $d = $this->fx->insert('event', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'unit_id' => 0, 'mundane_id' => $this->plainA, 'name' => 'PW draft', 'status' => 'draft']);
        $o = $this->fx->insert('event_calendardetail', ['event_id' => $d]);
        $row = $this->fx->insert('attendance', ['mundane_id' => $this->plainA, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => $d, 'event_calendardetail_id' => $o]);
        $staff = $this->fx->player(['kingdom_id' => $this->kB, 'park_id' => $this->parkB]);
        $this->fx->insert('event_staff', ['event_calendardetail_id' => $o, 'mundane_id' => $staff, 'can_attendance' => 1, 'can_manage' => 0, 'can_schedule' => 0, 'can_feast' => 0]);
        $feast = $this->fx->player(['kingdom_id' => $this->kB, 'park_id' => $this->parkB]);
        $this->fx->insert('event_staff', ['event_calendardetail_id' => $o, 'mundane_id' => $feast, 'can_attendance' => 0, 'can_manage' => 0, 'can_schedule' => 0, 'can_feast' => 1]);
        $cases = [
            'event' => [['name' => 'attendance.scope', 'event' => 'body.event_id'], [], ['event_id' => $d]],
            'occurrence' => [['name' => 'attendance.scope', 'occurrence' => 'body.occurrence_id'], [], ['occurrence_id' => $o]],
            'row' => [['name' => 'attendance.scope', 'attendance' => 'path.attendance_id'], ['attendance_id' => $row], []],
        ];
        foreach ($cases as $label => [$p, $params, $body]) {
            $this->assertSame('404 not_found', $this->answer($p, $this->offB, 'POST', 'pub', $params, $body), "$label: hidden draft");
            $this->assertSame('404 not_found', $this->answer($p, $this->plainB, 'POST', 'pub', $params, $body), "$label: stranger");
            $this->assertSame('403 forbidden', $this->answer($p, $feast, 'POST', 'pub', $params, $body), "$label: feast staff see the draft but may not take attendance");
            $this->assertSame('200', $this->answer($p, $this->offA, 'POST', 'pub', $params, $body), "$label: officer");
        }
        // Attendance staff of the draft occurrence keep their write (the policy allows staff).
        $this->assertSame('200', $this->answer($cases['occurrence'][0], $staff, 'POST', 'pub', [], ['occurrence_id' => $o]));
        $this->assertSame('200', $this->answer($cases['row'][0], $staff, 'DELETE', 'pub', ['attendance_id' => $row]));
        // A park or kingdom target is untouched.
        $this->assertSame('403 forbidden', $this->answer(['name' => 'attendance.scope', 'park' => 'body.park_id'], $this->offB, 'POST', 'pub', [], ['park_id' => $this->parkA]));
    }

    // ---- P3-05: fact kinds ---------------------------------------------------------------------------

    public function testBonusGranterFactKind(): void
    {
        $g = $this->fx->insert('bonus_credit_granter', ['kingdom_id' => $this->kA, 'mundane_id' => $this->plainA, 'category_id' => 0, 'added_by' => $this->offA, 'added_at' => '2026-12-01 00:00:00']);
        $p = ['name' => 'kingdom', 'id' => ['fact' => 'bonus_granter', 'id' => 'path.granter_id', 'field' => 'kingdom_id', 'parent' => 'path.kingdom_id'], 'role' => 'create'];
        $this->assertSame('200', $this->answer($p, $this->offA, 'DELETE', 'pub', ['kingdom_id' => $this->kA, 'granter_id' => $g]));
        $this->assertSame('404 not_found', $this->answer($p, $this->offB, 'DELETE', 'pub', ['kingdom_id' => $this->kB, 'granter_id' => $g]), 'a granter of another kingdom');
        $this->assertSame('404 not_found', $this->answer($p, $this->offA, 'DELETE', 'pub', ['kingdom_id' => $this->kA, 'granter_id' => 2147000000]));
        $this->assertSame('403 forbidden', $this->answer($p, $this->offB, 'DELETE', 'pub', ['kingdom_id' => $this->kA, 'granter_id' => $g]), 'refused on the parent before the row is read');
        $who = ['name' => 'self', 'player' => ['fact' => 'bonus_granter', 'id' => 'path.granter_id', 'field' => 'player_id']];
        $this->assertSame('200', $this->answer($who, $this->plainA, 'GET', 'pub', ['granter_id' => $g]));
    }

    public function testArtisanCarriesItsLine(): void
    {
        $court = $this->fx->insert('court', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'status' => 'draft']);
        $court2 = $this->fx->insert('court', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'status' => 'draft']);
        $line = $this->fx->insert('court_award', ['court_id' => $court]);
        $line2 = $this->fx->insert('court_award', ['court_id' => $court]);
        $lineElsewhere = $this->fx->insert('court_award', ['court_id' => $court2]);
        $art = $this->fx->insert('court_award_artisan', ['court_award_id' => $line, 'mundane_id' => $this->plainA]);
        // /courts/{court_id}/lines/{line_id}/artisans/{artisan_id}: the artisan must belong to the line, and the line to
        // the court. Authorised on path.court_id; the chain is read only after the allow.
        $p = ['name' => 'court.manage', 'court' => [
            'fact' => 'court_line',
            'id' => ['fact' => 'court_artisan', 'id' => 'path.artisan_id', 'field' => 'line_id', 'parent' => 'path.line_id'],
            'field' => 'court_id',
            'parent' => 'path.court_id',
        ]];
        $this->assertSame('200', $this->answer($p, $this->offA, 'DELETE', 'pub', ['court_id' => $court, 'line_id' => $line, 'artisan_id' => $art]));
        $this->assertSame('404 not_found', $this->answer($p, $this->offA, 'DELETE', 'pub', ['court_id' => $court, 'line_id' => $line2, 'artisan_id' => $art]), 'an artisan of another line');
        $this->assertSame('404 not_found', $this->answer($p, $this->offA, 'DELETE', 'pub', ['court_id' => $court2, 'line_id' => $line, 'artisan_id' => $art]), 'a line of another court');
        $this->assertSame('404 not_found', $this->answer($p, $this->offA, 'DELETE', 'pub', ['court_id' => $court2, 'line_id' => $lineElsewhere, 'artisan_id' => $art]));
        $this->assertSame('403 forbidden', $this->answer($p, $this->offB, 'DELETE', 'pub', ['court_id' => $court, 'line_id' => $line2, 'artisan_id' => $art]), 'a refused caller never reads the chain');
    }
}
