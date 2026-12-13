<?php

declare(strict_types=1);

use Ork\Api\Auth\Principal;
use Ork\Api\Kernel\Middleware\PolicyCheck;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;
use Ork\Api\Kernel\Response;
use Ork\Api\Policy\Policy;
use Ork\Api\Policy\PolicyEngine;
use Ork\Api\Policy\PolicyRegistry;
use Ork\Api\Policy\PolicySupport;
use PHPUnit\Framework\TestCase;

/**
 * PolicyEngine and the policies (F-18). Kingdoms A and B, a principality P under A, a park in
 * each, and players whose authorization rows are inserted directly; no login of any real account.
 */
final class PolicyTest extends TestCase
{
    use ApiReleasesConnections;

    private ApiFactsFixture $fx;
    private PolicyEngine $engine;
    /** @var list<array> */
    private array $denials = [];
    private int $kA;
    private int $kB;
    private int $kP;
    private int $parkA;
    private int $parkB;
    private int $parkP;
    private int $offA;       // kingdom A officer (create)
    private int $offParkA;   // park A officer (edit)
    private int $offP;       // principality P officer (create)
    private int $offB;       // kingdom B officer
    private int $admin;      // global admin
    private int $plainA;     // home park A, no authority
    private int $plainB;     // home park B, no authority

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        PolicySupport::useFacts(null);
        $this->fx = ApiFactsFixture::create();
        $this->engine = (new PolicyEngine(new PolicyRegistry()))->onDenied(function ($d, $p, $r): void {
            $this->denials[] = [$d->outcome, $p->actorId];
        });
        $tag = bin2hex(random_bytes(2));
        $mk = fn (string $n, int $parent = 0) => $this->fx->insert('kingdom', ['name' => "PT$n$tag", 'abbreviation' => 'PT', 'parent_kingdom_id' => $parent, 'active' => 'Active']);
        $this->kA = $mk('A');
        $this->kB = $mk('B');
        $this->kP = $mk('P', $this->kA);
        $park = fn (int $k) => $this->fx->insert('park', ['kingdom_id' => $k, 'name' => "PTpark$tag", 'abbreviation' => 'PP', 'active' => 'Active']);
        $this->parkA = $park($this->kA);
        $this->parkB = $park($this->kB);
        $this->parkP = $park($this->kP);
        $pl = fn (int $k, int $p) => $this->fx->player(['kingdom_id' => $k, 'park_id' => $p]);
        $this->offA = $pl($this->kA, $this->parkA);
        $this->offParkA = $pl($this->kA, $this->parkA);
        $this->offP = $pl($this->kP, $this->parkP);
        $this->offB = $pl($this->kB, $this->parkB);
        $this->admin = $pl($this->kA, $this->parkA);
        $this->plainA = $pl($this->kA, $this->parkA);
        $this->plainB = $pl($this->kB, $this->parkB);
        $this->grant($this->offA, ['kingdom_id' => $this->kA], 'create');
        $this->grant($this->offParkA, ['park_id' => $this->parkA], 'edit');
        $this->grant($this->offP, ['kingdom_id' => $this->kP], 'create');
        $this->grant($this->offB, ['kingdom_id' => $this->kB], 'create');
        $this->grant($this->admin, [], 'admin');
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
        }
        PolicySupport::useFacts(null);
    }

    private function grant(int $player, array $scope, string $role): int
    {
        return $this->fx->insert('authorization', array_merge(['mundane_id' => $player, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role], $scope));
    }

    private function principal(int $actor, bool $key = true): Principal
    {
        return new Principal($key ? ['api_key_id' => 1] : null, $actor, $actor > 0 ? 'session' : 'none', null, []);
    }

    private function request(array $params = [], array $body = [], array $query = []): Request
    {
        $r = new Request('GET', '/v2/x', [], [], '', [], '127.0.0.1', '01ARZ3NDEKTSV4RRFFQ69G5FAV');
        $r->params = $params;
        $r->input = ['query' => $query, 'body' => $body];
        return $r;
    }

    /** HTTP status the engine would answer: 200 when allowed. */
    private function http(array $policy, int $actor, array $params = [], array $body = [], array $query = [], bool $key = true): int
    {
        try {
            $this->engine->enforce($policy, $this->principal($actor, $key), $this->request($params, $body, $query));
            return 200;
        } catch (Problem $p) {
            return $p->status;
        }
    }

    private function code(array $policy, int $actor, array $params = [], bool $key = true): string
    {
        try {
            $this->engine->enforce($policy, $this->principal($actor, $key), $this->request($params));
            return '';
        } catch (Problem $p) {
            return $p->errorCode;
        }
    }

    // ---- registry and engine plumbing ----------------------------------------------------

    public function testEveryNameResolvesToAClassWithThatName(): void
    {
        $registry = new PolicyRegistry();
        $this->assertSame(PolicyRegistry::NAMES, $registry->names());
        foreach (PolicyRegistry::NAMES as $name) {
            $policy = $registry->get($name);
            $this->assertInstanceOf(Policy::class, $policy);
            $this->assertSame($name, $policy::NAME);
        }
    }

    public function testUnknownPolicyNameThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new PolicyRegistry())->get('nope');
    }

    public function testPolicyCheckMiddlewareRunsEngineThenNext(): void
    {
        $mw = new PolicyCheck($this->engine);
        $r = $this->request();
        $r->route = ['policy' => ['name' => 'public']];
        $r->principal = $this->principal(0);
        $this->assertSame(204, $mw->handle($r, fn () => new Response(204))->status);
        $r->route = ['policy' => ['name' => 'admin']];
        try {
            $mw->handle($r, fn () => new Response(204));
            $this->fail('expected a Problem');
        } catch (Problem $p) {
            $this->assertSame(401, $p->status);
        }
    }

    // ---- gate/facts-only policies: positive and cross-tenant ------------------------------

    public function testPublic(): void
    {
        $this->assertSame(200, $this->http(['name' => 'public'], 0, key: false));
    }

    public function testKeyRequiresKeyAndDoesNotHideRestrictedPlayers(): void
    {
        $this->assertSame(401, $this->http(['name' => 'key'], 0, key: false));
        $this->assertSame('key_required', $this->code(['name' => 'key'], 0, key: false));
        $this->assertSame(200, $this->http(['name' => 'key'], 0));
        $policy = ['name' => 'key', 'player' => 'path.player_id'];
        $this->assertSame(200, $this->http($policy, 0, ['player_id' => $this->plainA]));
        $this->assertSame(404, $this->http($policy, 0, ['player_id' => 2147000000]));
        // Website parity: `restricted` hides names and email (presenter rules), never the profile.
        $restricted = $this->fx->player(['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'restricted' => 1]);
        $this->assertSame(200, $this->http($policy, 0, ['player_id' => $restricted]));
        $this->assertSame(200, $this->http($policy, $this->plainB, ['player_id' => $restricted]));
    }

    public function testAuthenticatedAndRestrictedActors(): void
    {
        $this->assertSame(401, $this->http(['name' => 'authenticated'], 0));
        $this->assertSame(200, $this->http(['name' => 'authenticated'], $this->plainA));
        $box = $this->fx->player(['penalty_box' => 1]);
        $this->assertSame('account_restricted', $this->code(['name' => 'authenticated'], $box));
        foreach (['suspended' => ['suspended' => 1, 'suspended_until' => date('Y-m-d', strtotime('+3 days'))], 'legend' => ['is_legend' => 1]] as $set) {
            $this->assertSame(403, $this->http(['name' => 'domain'], $this->fx->player($set)));
        }
        $past = $this->fx->player(['suspended' => 1, 'suspended_until' => date('Y-m-d', strtotime('-3 days'))]);
        $this->assertSame(200, $this->http(['name' => 'domain'], $past));
        // Restricted actors hold no officer authority either.
        $this->fx->updatePlayer($this->offA, ['penalty_box' => 1]);
        $this->assertSame(403, $this->http(['name' => 'kingdom', 'id' => $this->kA, 'role' => 'edit'], $this->offA));
    }

    public function testDomain(): void
    {
        $this->assertSame(401, $this->http(['name' => 'domain'], 0));
        $this->assertSame(200, $this->http(['name' => 'domain'], $this->plainA));
    }

    public function testSelf(): void
    {
        $p = ['name' => 'self', 'player' => 'path.player_id'];
        $this->assertSame(200, $this->http($p, $this->plainA, ['player_id' => $this->plainA]));
        $this->assertSame(403, $this->http($p, $this->offA, ['player_id' => $this->plainA]), 'officers are not self');
        $this->assertSame(403, $this->http($p, $this->plainB, ['player_id' => $this->plainA]));
        $this->assertSame(401, $this->http($p, 0, ['player_id' => $this->plainA]));
        $this->assertSame(404, $this->http($p, $this->plainA, ['player_id' => 0]));
    }

    public function testSelfOrOfficer(): void
    {
        $p = ['name' => 'self_or_officer', 'player' => 'path.player_id'];
        $a = ['player_id' => $this->plainA];
        $this->assertSame(200, $this->http($p, $this->plainA, $a));
        $this->assertSame(200, $this->http($p, $this->offA, $a));
        $this->assertSame(200, $this->http($p, $this->offParkA, $a));
        $this->assertSame(200, $this->http($p, $this->admin, $a));
        $this->assertSame(403, $this->http($p, $this->offB, $a), 'officer of kingdom B, player of kingdom A');
        $this->assertSame(403, $this->http($p, $this->plainB, $a));
        $this->assertSame(404, $this->http($p, $this->offA, ['player_id' => 2147000000]));
    }

    public function testPlayerOfficer(): void
    {
        $edit = ['name' => 'player.officer', 'player' => 'path.player_id', 'role' => 'edit'];
        $create = ['name' => 'player.officer', 'player' => 'path.player_id', 'role' => 'create'];
        $a = ['player_id' => $this->plainA];
        $this->assertSame(200, $this->http($create, $this->offA, $a));
        $this->assertSame(200, $this->http($edit, $this->offParkA, $a));
        $this->assertSame(403, $this->http($create, $this->offParkA, $a), 'an edit grant is not create');
        $this->assertSame(200, $this->http($edit, $this->admin, $a));
        $this->assertSame(403, $this->http($edit, $this->offB, $a));
        $this->assertSame(403, $this->http($edit, $this->plainA, $a));
    }

    public function testParkKingdomAndOrgScopes(): void
    {
        $park = fn (int $id, string $role = 'edit') => ['name' => 'park', 'id' => $id, 'role' => $role];
        $kingdom = fn (int $id, string $role = 'edit') => ['name' => 'kingdom', 'id' => $id, 'role' => $role];
        $this->assertSame(200, $this->http($park($this->parkA), $this->offA));
        $this->assertSame(200, $this->http($park($this->parkA), $this->offParkA));
        $this->assertSame(403, $this->http($park($this->parkA, 'create'), $this->offParkA));
        $this->assertSame(403, $this->http($park($this->parkB), $this->offA), 'cross-tenant park');
        $this->assertSame(403, $this->http($park($this->parkA), $this->offB));
        $this->assertSame(404, $this->http($park(2147000000), $this->offA));
        $this->assertSame(200, $this->http($kingdom($this->kA), $this->offA));
        $this->assertSame(403, $this->http($kingdom($this->kB), $this->offA), 'cross-tenant kingdom');
        $this->assertSame(404, $this->http($kingdom(2147000000), $this->admin));
        $org = fn (string $t, int $id) => ['name' => 'org', 'type' => $t, 'id' => $id, 'role' => 'edit'];
        $this->assertSame(200, $this->http($org('park', $this->parkA), $this->offA));
        $this->assertSame(403, $this->http($org('park', $this->parkB), $this->offA));
        $this->assertSame(200, $this->http($org('kingdom', $this->kA), $this->offA));
        $this->assertSame(403, $this->http($org('kingdom', $this->kB), $this->offA));
        $this->assertSame(200, $this->http($org('ork', 0), $this->admin));
        $this->assertSame(403, $this->http($org('ork', 0), $this->offA));
    }

    public function testPrincipalityTraversal(): void
    {
        $park = fn (int $id) => ['name' => 'park', 'id' => $id, 'role' => 'edit'];
        $kingdom = fn (int $id) => ['name' => 'kingdom', 'id' => $id, 'role' => 'edit'];
        // The parent kingdom's officer reaches the principality and its park.
        $this->assertSame(200, $this->http($kingdom($this->kP), $this->offA));
        $this->assertSame(200, $this->http($park($this->parkP), $this->offA));
        // The principality's officer does not reach the parent's kingdom or park.
        $this->assertSame(403, $this->http($kingdom($this->kA), $this->offP));
        $this->assertSame(403, $this->http($park($this->parkA), $this->offP));
        $this->assertSame(200, $this->http($park($this->parkP), $this->offP));
        $self = ['name' => 'self_or_officer', 'player' => 'path.player_id'];
        $inP = $this->fx->player(['kingdom_id' => $this->kP, 'park_id' => $this->parkP]);
        $this->assertSame(200, $this->http($self, $this->offA, ['player_id' => $inP]));
        $this->assertSame(403, $this->http($self, $this->offP, ['player_id' => $this->plainA]));
    }

    public function testEventAndUnit(): void
    {
        $owner = $this->plainA;
        $e = $this->fx->insert('event', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'unit_id' => 0, 'mundane_id' => $owner, 'name' => 'PT event', 'status' => 'published']);
        $event = ['name' => 'event', 'id' => 'path.event_id', 'role' => 'edit'];
        $this->assertSame(200, $this->http($event, $this->offA, ['event_id' => $e]));
        $this->assertSame(200, $this->http($event, $owner, ['event_id' => $e]), 'event owner');
        $this->assertSame(403, $this->http($event, $this->offB, ['event_id' => $e]));
        $this->assertSame(404, $this->http($event, $this->offA, ['event_id' => 2147000000]));
        $u = $this->fx->insert('unit', ['type' => 'Company', 'name' => 'PT unit']);
        $this->grant($this->plainA, ['unit_id' => $u], 'create');
        $unit = ['name' => 'unit', 'id' => $u, 'role' => 'edit'];
        $this->assertSame(200, $this->http($unit, $this->plainA));
        $this->assertSame(403, $this->http($unit, $this->offB));
        $this->assertSame(404, $this->http(['name' => 'unit', 'id' => 2147000000, 'role' => 'edit'], $this->plainA));
    }

    public function testAttendanceScope(): void
    {
        $e = $this->fx->insert('event', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'unit_id' => 0, 'mundane_id' => $this->plainA, 'name' => 'PT event', 'status' => 'published']);
        $o = $this->fx->insert('event_calendardetail', ['event_id' => $e]);
        $row = $this->fx->insert('attendance', ['mundane_id' => $this->plainA, 'park_id' => $this->parkA, 'kingdom_id' => $this->kA, 'event_id' => 0, 'event_calendardetail_id' => 0]);
        $p = ['name' => 'attendance.scope', 'occurrence' => 'body.occurrence_id', 'event' => 'body.event_id', 'park' => 'body.park_id', 'kingdom' => 'body.kingdom_id'];
        $this->assertSame(200, $this->http($p, $this->offParkA, body: ['park_id' => $this->parkA]));
        $this->assertSame(403, $this->http($p, $this->offParkA, body: ['park_id' => $this->parkB]));
        $this->assertSame(403, $this->http($p, $this->offA, body: ['park_id' => $this->parkB]));
        $this->assertSame(200, $this->http($p, $this->offA, body: ['kingdom_id' => $this->kA]));
        $this->assertSame(403, $this->http($p, $this->offA, body: ['kingdom_id' => $this->kB]));
        $this->assertSame(200, $this->http($p, $this->offA, body: ['event_id' => $e]));
        $this->assertSame(403, $this->http($p, $this->offB, body: ['event_id' => $e]));
        $this->assertSame(200, $this->http($p, $this->offA, body: ['occurrence_id' => $o]));
        $this->assertSame(403, $this->http($p, $this->offB, body: ['occurrence_id' => $o]));
        $this->assertSame(404, $this->http($p, $this->offA, body: ['occurrence_id' => 2147000000]));
        $this->assertSame(404, $this->http($p, $this->offA, body: []));
        $rowPolicy = ['name' => 'attendance.scope', 'attendance' => 'path.attendance_id'];
        $this->assertSame(200, $this->http($rowPolicy, $this->offParkA, ['attendance_id' => $row]));
        $this->assertSame(403, $this->http($rowPolicy, $this->offB, ['attendance_id' => $row]));
        $this->assertSame(404, $this->http($rowPolicy, $this->offA, ['attendance_id' => 2147000000]));
    }

    public function testCalendarItemManage(): void
    {
        $parkItem = $this->fx->insert('calendar_item', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'is_officer_only' => 0, 'is_locals_only' => 0]);
        $kingdomItem = $this->fx->insert('calendar_item', ['kingdom_id' => $this->kA, 'park_id' => 0, 'is_officer_only' => 0, 'is_locals_only' => 0]);
        $p = ['name' => 'calendar_item.manage', 'item' => 'path.item_id'];
        $this->assertSame(403, $this->http($p, $this->offParkA, ['item_id' => $parkItem]), 'an edit grant is not create');
        $this->grant($this->plainA, ['park_id' => $this->parkA], 'create');
        $this->assertSame(200, $this->http($p, $this->plainA, ['item_id' => $parkItem]));
        $this->assertSame(403, $this->http($p, $this->plainA, ['item_id' => $kingdomItem]));
        $this->assertSame(200, $this->http($p, $this->offA, ['item_id' => $parkItem]));
        $this->assertSame(200, $this->http($p, $this->offA, ['item_id' => $kingdomItem]));
        $this->assertSame(403, $this->http($p, $this->offB, ['item_id' => $parkItem]), 'cross-tenant');
        $this->assertSame(404, $this->http($p, $this->offA, ['item_id' => 2147000000]));
        $create = ['name' => 'calendar_item.manage', 'kingdom' => 'body.kingdom_id', 'park' => 'body.park_id'];
        $this->assertSame(200, $this->http($create, $this->offA, body: ['kingdom_id' => $this->kA]));
        $this->assertSame(403, $this->http($create, $this->offA, body: ['kingdom_id' => $this->kB]));
        $this->assertSame(404, $this->http($create, $this->offA, body: []));
    }

    public function testLinkToken(): void
    {
        $p = ['name' => 'link_token', 'token' => 'path.token'];
        $this->assertSame(200, $this->http($p, 0, ['token' => 'abc_DEF-123']));
        $this->assertSame(404, $this->http($p, 0, ['token' => 'bad token!']));
        $this->assertSame(404, $this->http($p, 0, []));
    }

    public function testAdmin(): void
    {
        $this->assertSame(200, $this->http(['name' => 'admin'], $this->admin));
        $this->assertSame(403, $this->http(['name' => 'admin'], $this->offA), 'a kingdom officer is not an ORK admin');
        $this->assertSame(401, $this->http(['name' => 'admin'], 0));
    }

    // ---- policies that call a domain check (F-18.2) ---------------------------------------

    public function testUnitOfficer(): void
    {
        $u = $this->fx->insert('unit', ['type' => 'Company', 'name' => 'PT roster unit']);
        $this->fx->insert('unit_mundane', ['unit_id' => $u, 'mundane_id' => $this->plainA, 'active' => 'Active']);
        $p = ['name' => 'unit.officer', 'id' => 'path.unit_id'];
        $a = ['unit_id' => $u];
        $this->assertSame(200, $this->http($p, $this->offA, $a));
        $this->assertSame(200, $this->http($p, $this->offParkA, $a));
        $this->assertSame(200, $this->http($p, $this->admin, $a));
        $this->assertSame(403, $this->http($p, $this->offB, $a), 'officer of the other kingdom');
        $this->assertSame(403, $this->http($p, $this->plainB, $a));
        $this->assertSame(404, $this->http($p, $this->offA, ['unit_id' => 2147000000]));
        $this->assertSame(401, $this->http($p, 0, $a));
    }

    public function testEventCap(): void
    {
        $e = $this->fx->insert('event', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'unit_id' => 0, 'mundane_id' => $this->offA, 'name' => 'PT event', 'status' => 'published']);
        $o = $this->fx->insert('event_calendardetail', ['event_id' => $e]);
        $other = $this->fx->insert('event', ['kingdom_id' => $this->kB, 'park_id' => $this->parkB, 'unit_id' => 0, 'mundane_id' => $this->offB, 'name' => 'PT event B', 'status' => 'published']);
        $cap = fn (string $c) => ['name' => 'event.cap', 'event' => 'path.event_id', 'occurrence' => 'path.occurrence_id', 'cap' => $c];
        $a = ['event_id' => $e, 'occurrence_id' => $o];
        foreach (['manage', 'attendance', 'create', 'edit'] as $c) {
            $this->assertSame(200, $this->http($cap($c), $this->offA, $a), $c);
            $this->assertSame(403, $this->http($cap($c), $this->offB, $a), "$c cross-tenant");
        }
        $this->assertSame(403, $this->http($cap('schedule'), $this->plainB, $a));
        // Staff with only can_attendance.
        $staff = $this->plainA;
        $this->fx->insert('event_staff', ['event_calendardetail_id' => $o, 'mundane_id' => $staff, 'can_attendance' => 1, 'can_manage' => 0, 'can_schedule' => 0, 'can_feast' => 0]);
        $this->assertSame(200, $this->http($cap('attendance'), $staff, $a));
        $this->assertSame(403, $this->http($cap('manage'), $staff, $a));
        // An occurrence of another event under this event's path is 404; an unknown event is 404.
        $this->assertSame(404, $this->http($cap('manage'), $this->offA, ['event_id' => $other, 'occurrence_id' => $o]));
        $this->assertSame(404, $this->http($cap('manage'), $this->offA, ['event_id' => 2147000000, 'occurrence_id' => 0]));
        // Occurrence only: the event is the occurrence's own.
        $byOcc = ['name' => 'event.cap', 'occurrence' => 'path.occurrence_id', 'cap' => 'manage'];
        $this->assertSame(200, $this->http($byOcc, $this->offA, ['occurrence_id' => $o]));
        $this->assertSame(403, $this->http($byOcc, $this->offB, ['occurrence_id' => $o]));
    }

    /**
     * R-05 fix round 1 (I3): a refused caller of an occurrence of a DRAFT event that they may not see gets 404, the same
     * answer as an unknown id or an occurrence under the wrong event, so event.cap routes do not reveal drafts. A caller
     * who may see the draft (creator, event officer, any staff flag) still gets 403 for a capability they lack.
     */
    public function testEventCapAnswersAHiddenDraftLikeAMissingRow(): void
    {
        $d = $this->fx->insert('event', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'unit_id' => 0, 'mundane_id' => $this->plainA, 'name' => 'PT draft', 'status' => 'draft']);
        $o = $this->fx->insert('event_calendardetail', ['event_id' => $d]);
        $this->fx->insert('event_staff', ['event_calendardetail_id' => $o, 'mundane_id' => $this->plainB, 'can_attendance' => 0, 'can_manage' => 0, 'can_schedule' => 1, 'can_feast' => 0]);
        $cap = fn (string $c) => ['name' => 'event.cap', 'event' => 'path.event_id', 'occurrence' => 'path.occurrence_id', 'cap' => $c];
        $a = ['event_id' => $d, 'occurrence_id' => $o];
        $this->assertSame(404, $this->http($cap('manage'), $this->offB, $a), 'cross-tenant officer, hidden draft');
        $this->assertSame(404, $this->http($cap('feast'), $this->offB, $a));
        $this->assertSame(404, $this->http(['name' => 'event.cap', 'occurrence' => 'path.occurrence_id', 'cap' => 'manage'], $this->offB, ['occurrence_id' => $o]));
        $this->assertSame(404, $this->http($cap('manage'), $this->offB, ['event_id' => 2147000000, 'occurrence_id' => $o]), 'wrong parent');
        // The schedule-only staff member may see the draft: a capability they lack stays 403.
        $this->assertSame(403, $this->http($cap('manage'), $this->plainB, $a));
        $this->assertSame(200, $this->http($cap('schedule'), $this->plainB, $a));
        $this->assertSame(200, $this->http($cap('manage'), $this->offA, $a), 'kingdom officer');
        // An `any` of two refusing leaves is 404 as well.
        $any = ['any' => [$cap('manage'), $cap('attendance')]];
        $this->assertSame(404, $this->http($any, $this->offB, $a));
        // A published event keeps the plain 403.
        $p = $this->fx->insert('event', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'unit_id' => 0, 'mundane_id' => $this->plainA, 'name' => 'PT pub', 'status' => 'published']);
        $po = $this->fx->insert('event_calendardetail', ['event_id' => $p]);
        $this->assertSame(403, $this->http($cap('manage'), $this->offB, ['event_id' => $p, 'occurrence_id' => $po]));
    }

    public function testAttendanceScopeAllowsAttendanceStaff(): void
    {
        $e = $this->fx->insert('event', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'unit_id' => 0, 'mundane_id' => $this->offA, 'name' => 'PT event', 'status' => 'published']);
        $o = $this->fx->insert('event_calendardetail', ['event_id' => $e]);
        $this->fx->insert('event_staff', ['event_calendardetail_id' => $o, 'mundane_id' => $this->plainA, 'can_attendance' => 1, 'can_manage' => 0, 'can_schedule' => 0, 'can_feast' => 0]);
        $p = ['name' => 'attendance.scope', 'occurrence' => 'body.occurrence_id'];
        $this->assertSame(200, $this->http($p, $this->plainA, body: ['occurrence_id' => $o]));
        $this->assertSame(403, $this->http($p, $this->plainB, body: ['occurrence_id' => $o]));
        $row = $this->fx->insert('attendance', ['mundane_id' => $this->plainB, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => $e, 'event_calendardetail_id' => $o]);
        $this->assertSame(200, $this->http(['name' => 'attendance.scope', 'attendance' => 'path.attendance_id'], $this->plainA, ['attendance_id' => $row]));
    }

    public function testCourtManageAndScope(): void
    {
        $court = $this->fx->insert('court', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'status' => 'draft']);
        $other = $this->fx->insert('court', ['kingdom_id' => $this->kB, 'park_id' => 0, 'status' => 'draft']);
        $line = $this->fx->insert('court_award', ['court_id' => $court]);
        $manage = ['name' => 'court.manage', 'court' => 'path.court_id'];
        $this->assertSame(200, $this->http($manage, $this->offA, ['court_id' => $court]));
        $this->assertSame(200, $this->http($manage, $this->offParkA, ['court_id' => $court]));
        $this->assertSame(403, $this->http($manage, $this->offB, ['court_id' => $court]), 'cross-tenant');
        $this->assertSame(403, $this->http($manage, $this->offA, ['court_id' => $other]), 'cross-tenant, other direction');
        $this->assertSame(404, $this->http($manage, $this->offA, ['court_id' => 2147000000]));
        // A line resolved to its court through a fact reference.
        $viaLine = ['name' => 'court.manage', 'court' => ['fact' => 'court_line', 'id' => 'path.line_id', 'field' => 'court_id', 'parent' => 'path.court_id']];
        $this->assertSame(200, $this->http($viaLine, $this->offA, ['court_id' => $court, 'line_id' => $line]));
        $this->assertSame(403, $this->http($viaLine, $this->offA, ['court_id' => $other, 'line_id' => $line]), 'refused on the parent court before the line is read');
        $this->assertSame(404, $this->http($viaLine, $this->offB, ['court_id' => $other, 'line_id' => $line]), 'line under another court');
        $scope = ['name' => 'court.scope', 'kingdom' => 'path.kingdom_id', 'park' => 'query.park_id'];
        $this->assertSame(200, $this->http($scope, $this->offA, ['kingdom_id' => $this->kA]));
        $this->assertSame(200, $this->http($scope, $this->offParkA, ['kingdom_id' => $this->kA], query: ['park_id' => $this->parkA]));
        $this->assertSame(403, $this->http($scope, $this->offParkA, ['kingdom_id' => $this->kA]), 'a park officer is not the kingdom');
        $this->assertSame(403, $this->http($scope, $this->offB, ['kingdom_id' => $this->kA]));
        $this->assertSame(404, $this->http($scope, $this->offA, ['kingdom_id' => $this->kA], query: ['park_id' => $this->parkB]), 'park of another kingdom');
        $this->assertSame(404, $this->http($scope, $this->offA, ['kingdom_id' => 2147000000]));
    }

    public function testCalendarItemView(): void
    {
        $public = $this->fx->insert('calendar_item', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'is_officer_only' => 0, 'is_locals_only' => 0]);
        $officers = $this->fx->insert('calendar_item', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'is_officer_only' => 1, 'is_locals_only' => 0]);
        $locals = $this->fx->insert('calendar_item', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'is_officer_only' => 0, 'is_locals_only' => 1]);
        $this->fx->insert('officer', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'mundane_id' => $this->plainA, 'role' => 'Monarch']);
        $p = ['name' => 'calendar_item.view', 'item' => 'path.item_id'];
        $this->assertSame(200, $this->http($p, 0, ['item_id' => $public], key: false));
        $this->assertSame(404, $this->http($p, 0, ['item_id' => $officers]));
        $this->assertSame(404, $this->http($p, 0, ['item_id' => $locals]));
        $this->assertSame(200, $this->http($p, $this->plainA, ['item_id' => $officers]));
        $this->assertSame(404, $this->http($p, $this->plainB, ['item_id' => $officers]), 'cross-tenant: hidden, not forbidden');
        $this->assertSame(404, $this->http($p, $this->plainB, ['item_id' => $locals]));
        $this->assertSame(200, $this->http($p, $this->plainB, ['item_id' => $public]));
        $this->assertSame(404, $this->http($p, $this->offA, ['item_id' => 2147000000]));
    }

    public function testSurveyPolicies(): void
    {
        $survey = fn (string $type, int $id) => $this->fx->insert('survey', [
            'scope_type' => $type, 'scope_id' => $id, 'title' => 'PT survey', 'slug' => 'pt' . bin2hex(random_bytes(6)),
            'created_by' => $this->offA, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $sA = $survey('kingdom', $this->kA);
        $sB = $survey('kingdom', $this->kB);
        $manage = ['name' => 'survey.manage', 'survey' => 'path.survey_id'];
        $this->assertSame(200, $this->http($manage, $this->offA, ['survey_id' => $sA]));
        $this->assertSame(200, $this->http($manage, $this->admin, ['survey_id' => $sA]));
        $this->assertSame(403, $this->http($manage, $this->offA, ['survey_id' => $sB]), 'cross-tenant');
        $this->assertSame(403, $this->http($manage, $this->plainA, ['survey_id' => $sA]));
        $this->assertSame(404, $this->http($manage, $this->offA, ['survey_id' => 2147000000]));
        $results = ['name' => 'survey.results', 'survey' => 'path.survey_id'];
        $this->assertSame(200, $this->http($results, $this->offA, ['survey_id' => $sA]));
        $this->assertSame(403, $this->http($results, $this->offA, ['survey_id' => $sB]));
        $this->assertSame(403, $this->http($results, $this->plainA, ['survey_id' => $sA]));
        $this->assertSame(404, $this->http($results, $this->offA, ['survey_id' => 2147000000]));
        $create = ['name' => 'survey.create', 'scope_type' => 'body.scope_type', 'scope_id' => 'body.scope_id'];
        $this->assertSame(200, $this->http($create, $this->offA, body: ['scope_type' => 'kingdom', 'scope_id' => $this->kA]));
        $this->assertSame(403, $this->http($create, $this->offParkA, body: ['scope_type' => 'park', 'scope_id' => $this->parkA]), 'an edit grant is not create');
        $this->grant($this->plainA, ['park_id' => $this->parkA], 'create');
        $this->assertSame(200, $this->http($create, $this->plainA, body: ['scope_type' => 'park', 'scope_id' => $this->parkA]));
        $this->assertSame(403, $this->http($create, $this->plainA, body: ['scope_type' => 'park', 'scope_id' => $this->parkB]));
        $this->assertSame(403, $this->http($create, $this->offA, body: ['scope_type' => 'kingdom', 'scope_id' => $this->kB]));
        $this->assertSame(403, $this->http($create, $this->offA, body: ['scope_type' => 'ork', 'scope_id' => 0]));
        $this->assertSame(200, $this->http($create, $this->admin, body: ['scope_type' => 'ork', 'scope_id' => 0]));
        $this->assertSame(404, $this->http($create, $this->offA, body: ['scope_type' => 'kingdom', 'scope_id' => 2147000000]));
        $this->assertSame(404, $this->http($create, $this->offA, body: ['scope_type' => 'bogus', 'scope_id' => 1]));
    }

    public function testQualtestPolicies(): void
    {
        $attempt = $this->fx->insert('qual_attempt', ['player_id' => $this->plainA, 'kingdom_id' => $this->kA, 'test_type' => 'reeve']);
        $manage = ['name' => 'qualtest.manage', 'kingdom' => 'path.kingdom_id'];
        $this->assertSame(200, $this->http($manage, $this->offA, ['kingdom_id' => $this->kA]));
        $this->assertSame(403, $this->http($manage, $this->offB, ['kingdom_id' => $this->kA]), 'cross-tenant');
        $this->assertSame(403, $this->http($manage, $this->plainA, ['kingdom_id' => $this->kA]));
        $this->assertSame(404, $this->http($manage, $this->offA, ['kingdom_id' => 2147000000]));
        $viaAttempt = ['name' => 'qualtest.manage', 'kingdom' => ['fact' => 'qual_attempt', 'id' => 'path.attempt_id', 'field' => 'kingdom_id', 'parent' => 'path.kingdom_id']];
        $this->assertSame(200, $this->http($viaAttempt, $this->offA, ['kingdom_id' => $this->kA, 'attempt_id' => $attempt]));
        $this->assertSame(404, $this->http($viaAttempt, $this->offB, ['kingdom_id' => $this->kB, 'attempt_id' => $attempt]));
        $own = ['name' => 'qualtest.attempt', 'attempt' => 'path.attempt_id'];
        $this->assertSame(200, $this->http($own, $this->plainA, ['attempt_id' => $attempt]), 'owner');
        $this->assertSame(200, $this->http($own, $this->offA, ['attempt_id' => $attempt]), 'manager of the attempt kingdom');
        $this->assertSame(403, $this->http($own, $this->offB, ['attempt_id' => $attempt]), 'cross-tenant');
        $this->assertSame(403, $this->http($own, $this->plainB, ['attempt_id' => $attempt]));
        $this->assertSame(404, $this->http($own, $this->offA, ['attempt_id' => 2147000000]));
    }

    // ---- fact references ------------------------------------------------------------------

    public function testFactReferenceParentMismatchIs404(): void
    {
        $note = $this->fx->insert('mundane_note', ['mundane_id' => $this->plainA, 'note' => 'n']);
        $policy = ['name' => 'self_or_officer', 'player' => ['fact' => 'note', 'id' => 'path.note_id', 'field' => 'player_id', 'parent' => 'path.player_id']];
        $this->assertSame(200, $this->http($policy, $this->offA, ['player_id' => $this->plainA, 'note_id' => $note]));
        // The officer of B is refused on the parent (403) before the note is read; a path parent that is not the
        // note's player is 404 for a caller the parent allows.
        $this->assertSame(403, $this->http($policy, $this->offB, ['player_id' => $this->plainA, 'note_id' => $note]));
        $this->assertSame(404, $this->http($policy, $this->offB, ['player_id' => $this->plainB, 'note_id' => $note]));
        $this->assertSame(404, $this->http($policy, $this->admin, ['player_id' => $this->plainB, 'note_id' => $note]));
        $this->assertSame(404, $this->http($policy, $this->offA, ['player_id' => $this->plainA, 'note_id' => 2147000000]));
    }

    /**
     * G-05 (a): when no leaf of the tree could allow without an actor, a caller without one (or with a restricted or
     * vanished account) is answered before any fact is resolved, so a matching and a non-matching (player, note) pair,
     * and a missing note, all give the same status.
     */
    public function testActorlessCallerIsAnsweredBeforeAnyFactIsResolved(): void
    {
        $note = $this->fx->insert('mundane_note', ['mundane_id' => $this->plainA, 'note' => 'n']);
        $fact = ['fact' => 'note', 'id' => 'path.note_id', 'field' => 'player_id', 'parent' => 'path.player_id'];
        $trees = [
            'player.officer' => ['name' => 'player.officer', 'player' => $fact, 'role' => 'edit'],
            'self_or_officer' => ['name' => 'self_or_officer', 'player' => $fact],
            'any of actor policies' => ['any' => [['name' => 'self', 'player' => $fact], ['name' => 'admin']]],
            'all of actor policies' => ['all' => [['name' => 'authenticated'], ['name' => 'self_or_officer', 'player' => $fact]]],
        ];
        $pairs = [
            'matching' => ['player_id' => $this->plainA, 'note_id' => $note],
            'non-matching' => ['player_id' => $this->plainB, 'note_id' => $note],
            'missing note' => ['player_id' => $this->plainA, 'note_id' => 2147000000],
        ];
        $box = $this->fx->player(['penalty_box' => 1]);
        $callers = [
            'no actor' => [0, 401, 'actor_required'],
            'restricted actor' => [$box, 403, 'account_restricted'],
            'vanished account' => [2147000001, 401, 'actor_required'],
        ];
        foreach ($trees as $label => $tree) {
            foreach ($callers as $who => [$actor, $status, $code]) {
                foreach ($pairs as $pair => $params) {
                    $this->assertSame($status, $this->http($tree, $actor, $params), "$label, $who, $pair");
                    $this->assertSame($code, $this->code($tree, $actor, $params), "$label, $who, $pair");
                }
            }
        }
        // No fact is even looked up for an actorless caller: a facts source that throws on any row lookup is never reached.
        PolicySupport::useFacts(new class () {
            public function __call(string $m, array $a): never
            {
                throw new LogicException("fact $m looked up");
            }
        });
        try {
            foreach ($trees as $label => $tree) {
                foreach ($pairs as $params) {
                    $this->assertSame(401, $this->http($tree, 0, $params), $label);
                }
            }
        } finally {
            PolicySupport::useFacts(null);
        }
    }

    /**
     * G-05 fix round 1 (I-1, M-2): a fact reference with a `parent` is authorised against the parent value, and the
     * child row is read only once the tree would allow. A refused caller gets the parent leaf's own status (403 for a
     * signed-in non-officer) whatever the child is, and never causes a child lookup (no timing channel).
     */
    public function testParentBoundFactIsAuthorisedOnTheParentAndNeverReadForARefusedCaller(): void
    {
        $note = $this->fx->insert('mundane_note', ['mundane_id' => $this->plainA, 'note' => 'n']);
        $fact = ['fact' => 'note', 'id' => 'path.note_id', 'field' => 'player_id', 'parent' => 'path.player_id'];
        $officer = ['name' => 'player.officer', 'player' => $fact, 'role' => 'edit'];
        $pairs = [
            'matching' => ['player_id' => $this->plainA, 'note_id' => $note],
            'non-matching' => ['player_id' => $this->plainA, 'note_id' => $this->fx->insert('mundane_note', ['mundane_id' => $this->plainB, 'note' => 'b'])],
            'missing note' => ['player_id' => $this->plainA, 'note_id' => 2147000000],
        ];
        $spy = new class () {
            public array $calls = [];
            private \ApiFacts $real;

            public function __construct()
            {
                $this->real = new \ApiFacts();
            }

            public function __call(string $m, array $a): mixed
            {
                $this->calls[] = $m;
                return $this->real->$m(...$a);
            }
        };
        try {
            // the note's own player, a plain player of another kingdom and an officer of another kingdom
            foreach ([$this->plainA, $this->plainB, $this->offB] as $actor) {
                foreach ($pairs as $label => $params) {
                    $spy->calls = [];
                    PolicySupport::useFacts($spy);
                    $this->assertSame('forbidden', $this->code($officer, $actor, $params), "actor $actor, $label");
                    $this->assertNotContains('note_scope', $spy->calls, "actor $actor, $label: the child row is never read");
                }
            }
            // The home officer is allowed on the parent, so the child is then read and verified.
            $spy->calls = [];
            PolicySupport::useFacts($spy);
            $this->assertSame(200, $this->http($officer, $this->offParkA, $pairs['matching']));
            $this->assertSame(1, count(array_keys($spy->calls, 'note_scope', true)));
            PolicySupport::useFacts($spy);
            $this->assertSame(404, $this->http($officer, $this->offParkA, $pairs['non-matching']));
            PolicySupport::useFacts($spy);
            $this->assertSame(404, $this->http($officer, $this->offParkA, $pairs['missing note']));
        } finally {
            PolicySupport::useFacts(null);
        }
    }

    /**
     * Rule (b), kept for facts WITHOUT a parent: the subject comes from the row itself, so a refusal answers 404, the
     * same as a missing row.
     */
    public function testParentlessFactSubjectRefusesWith404(): void
    {
        $court = $this->fx->insert('court', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'status' => 'draft']);
        $line = $this->fx->insert('court_award', ['court_id' => $court]);
        $viaLine = ['name' => 'court.manage', 'court' => ['fact' => 'court_line', 'id' => 'path.line_id', 'field' => 'court_id']];
        $this->assertSame(404, $this->http($viaLine, $this->offB, ['line_id' => $line]));
        $this->assertSame(404, $this->http($viaLine, $this->offB, ['line_id' => 2147000000]));
        $this->assertSame(200, $this->http($viaLine, $this->offA, ['line_id' => $line]));
        $row = $this->fx->insert('attendance', ['mundane_id' => $this->plainA, 'park_id' => $this->parkA, 'kingdom_id' => $this->kA]);
        $own = ['name' => 'self', 'player' => ['fact' => 'attendance', 'id' => 'path.attendance_id', 'field' => 'player_id']];
        $this->assertSame(404, $this->http($own, $this->plainB, ['attendance_id' => $row]));
        // A plain path reference keeps 403: the caller named the subject itself.
        $this->assertSame(403, $this->http(['name' => 'player.officer', 'player' => 'path.player_id'], $this->offB, ['player_id' => $this->plainA]));
        // The 404 is still counted as a denial of an authenticated actor.
        $this->denials = [];
        $this->http($viaLine, $this->offB, ['line_id' => $line]);
        $this->assertSame([['not_found', $this->offB]], $this->denials);
    }

    /**
     * M-3: once a parentless fact has been read, a final denial is 404, so a sibling path leaf's 403 cannot reveal
     * that the row exists (a missing row is 404 from the lookup itself).
     */
    public function testDenialAfterAParentlessFactIsReadIs404EvenFromAPathLeaf(): void
    {
        $court = $this->fx->insert('court', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'status' => 'draft']);
        $line = $this->fx->insert('court_award', ['court_id' => $court]);
        $tree = ['all' => [
            ['name' => 'kingdom', 'id' => 'path.kingdom_id', 'role' => 'edit'],
            ['name' => 'court.manage', 'court' => ['fact' => 'court_line', 'id' => 'path.line_id', 'field' => 'court_id']],
        ]];
        $this->assertSame(404, $this->http($tree, $this->offB, ['kingdom_id' => $this->kA, 'line_id' => $line]), 'row exists');
        $this->assertSame(404, $this->http($tree, $this->offB, ['kingdom_id' => $this->kA, 'line_id' => 2147000000]), 'row missing');
        $this->assertSame(200, $this->http($tree, $this->offA, ['kingdom_id' => $this->kA, 'line_id' => $line]));
        // Without any fact the path leaf keeps its 403.
        $this->assertSame(403, $this->http($tree['all'][0], $this->offB, ['kingdom_id' => $this->kA]));
    }

    public function testMismatchedChildIsNotMaskedByAnAnyBranch(): void
    {
        $note = $this->fx->insert('mundane_note', ['mundane_id' => $this->plainA, 'note' => 'n']);
        $policy = ['any' => [
            ['name' => 'admin'],
            ['name' => 'self_or_officer', 'player' => ['fact' => 'note', 'id' => 'path.note_id', 'field' => 'player_id', 'parent' => 'path.player_id']],
        ]];
        $this->assertSame(404, $this->http($policy, $this->admin, ['player_id' => $this->plainB, 'note_id' => $note]));
        $this->assertSame(200, $this->http($policy, $this->admin, ['player_id' => $this->plainA, 'note_id' => $note]));
    }

    public function testFactWithoutParentReturnsFieldAndOwnRowRule(): void
    {
        $row = $this->fx->insert('attendance', ['mundane_id' => $this->plainA, 'park_id' => $this->parkA, 'kingdom_id' => $this->kA]);
        $policy = ['name' => 'self', 'player' => ['fact' => 'attendance', 'id' => 'path.attendance_id', 'field' => 'player_id']];
        $this->assertSame(200, $this->http($policy, $this->plainA, ['attendance_id' => $row]));
        $this->assertSame(404, $this->http($policy, $this->plainB, ['attendance_id' => $row]), 'someone else\'s row is 404');
        $this->assertSame(404, $this->http($policy, $this->plainB, ['attendance_id' => 2147000000]));
        // An unauthenticated caller gets 401, not a 404 that would reveal whether the row exists.
        $this->assertSame(401, $this->http($policy, 0, ['attendance_id' => 2147000000]));
    }

    public function testTypedParentNeverMatchesASameNumberedEntity(): void
    {
        // A park and a kingdom that share a numeric id; the grant belongs to the park.
        $parkId = $this->fx->insert('kingdom', ['name' => 'PTcollide', 'abbreviation' => 'PC', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $exists = $this->fx->insert('park', ['park_id' => $parkId, 'kingdom_id' => $this->kB, 'name' => 'PT collide', 'abbreviation' => 'PC', 'active' => 'Active']);
        $this->assertSame($parkId, $exists, 'a park with the same numeric id as the kingdom');
        $grant = $this->grant($this->plainB, ['park_id' => $parkId], 'edit');
        $under = fn (string $parent, string $field) => ['name' => 'park', 'role' => 'edit', 'id' => ['fact' => 'grant', 'id' => 'path.grant_id', 'field' => $field, 'parent' => "path.$parent"]];
        $ids = ['grant_id' => $grant, 'park_id' => $parkId, 'kingdom_id' => $parkId];
        $this->assertSame(200, $this->http($under('park_id', 'park_id'), $this->offB, $ids));
        $this->assertSame(404, $this->http($under('kingdom_id', 'kingdom_id'), $this->offB, $ids), 'park 7 grant under /kingdoms/7');
    }

    public function testParentFactsOfSkippedLeavesAreStillVerified(): void
    {
        $note = $this->fx->insert('mundane_note', ['mundane_id' => $this->plainA, 'note' => 'n']);
        $fact = ['fact' => 'note', 'id' => 'path.note_id', 'field' => 'player_id', 'parent' => 'path.player_id'];
        $policy = ['any' => [['name' => 'key'], ['name' => 'self_or_officer', 'player' => $fact]]];
        // Key only, no actor: the officer leaf is skipped, yet a mismatched child is still 404.
        $this->assertSame(404, $this->http($policy, 0, ['player_id' => $this->plainB, 'note_id' => $note]));
        $this->assertSame(200, $this->http($policy, 0, ['player_id' => $this->plainA, 'note_id' => $note]));
        $public = ['any' => [['name' => 'public'], ['name' => 'self', 'player' => $fact]]];
        $this->assertSame(404, $this->http($public, 0, ['player_id' => $this->plainB, 'note_id' => $note], key: false));
        // A restricted actor's leaf is skipped too.
        $box = $this->fx->player(['penalty_box' => 1]);
        $this->assertSame(404, $this->http($policy, $box, ['player_id' => $this->plainB, 'note_id' => $note]));
        $this->assertSame(404, $this->http($policy, 0, ['player_id' => $this->plainA, 'note_id' => 2147000000]));
    }

    public function testRequestDerivedEnumValuesDenyInsteadOfThrowing(): void
    {
        $org = ['name' => 'org', 'type' => 'body.type', 'id' => 'body.id', 'role' => 'edit'];
        $this->assertSame(403, $this->http($org, $this->offA, body: ['type' => 'personal', 'id' => 1]));
        $this->assertSame(403, $this->http($org, $this->offA, body: []));
        $this->assertSame(200, $this->http($org, $this->offA, body: ['type' => 'kingdom', 'id' => $this->kA]));
        // Inside `any` the bad value does not stop a later sibling.
        $any = ['any' => [$org, ['name' => 'self', 'player' => 'path.player_id']]];
        $this->assertSame(200, $this->http($any, $this->plainA, ['player_id' => $this->plainA], body: ['type' => 'personal', 'id' => 1]));
        $this->assertSame(403, $this->http(['name' => 'park', 'id' => $this->parkA, 'role' => 'query.role'], $this->offA, query: ['role' => 'root']));
        $this->assertSame(200, $this->http(['name' => 'park', 'id' => $this->parkA, 'role' => 'query.role'], $this->offA, query: ['role' => 'edit']));
        $this->assertSame(403, $this->http(['name' => 'player.officer', 'player' => $this->plainA, 'role' => 'query.role'], $this->offA, query: ['role' => 'root']));
        $cap = ['name' => 'event.cap', 'event' => 1, 'cap' => 'query.cap'];
        $this->assertSame(403, $this->http($cap, $this->offA, query: ['cap' => 'everything']));
    }

    public function testRouteConfigurationErrorsThrowInTestAndDenyInProduction(): void
    {
        $bad = [
            'unknown argument (a misspelt player)' => ['name' => 'key', 'player_id' => 'path.player_id'],
            'missing required argument' => ['name' => 'self'],
            'literal outside an enum' => ['name' => 'park', 'id' => $this->parkA, 'role' => 'root'],
            'fact reference used as a parent' => ['name' => 'self', 'player' => ['fact' => 'note', 'id' => 'path.player_id', 'field' => 'player_id', 'parent' => ['fact' => 'note', 'id' => 'path.player_id', 'field' => 'player_id']]],
            'unknown name in a leaf of any' => ['any' => [['name' => 'public', 'x' => 1]]],
        ];
        foreach ($bad as $label => $policy) {
            try {
                $this->http($policy, $this->offA, ['player_id' => $this->plainA]);
                $this->fail("$label should throw in TEST");
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
        putenv('ENVIRONMENT=PROD');
        try {
            foreach ($bad as $label => $policy) {
                $this->assertSame(403, $this->http($policy, $this->offA, ['player_id' => $this->plainA]), $label);
            }
        } finally {
            putenv('ENVIRONMENT=TEST');
        }
    }

    public function testEveryPolicyDeclaresArgs(): void
    {
        $registry = new PolicyRegistry();
        foreach (PolicyRegistry::NAMES as $name) {
            $class = $registry->get($name)::class;
            $this->assertTrue(defined($class . '::ARGS'), $name);
            $this->assertArrayHasKey('required', $class::ARGS);
            $this->assertArrayHasKey('optional', $class::ARGS);
        }
    }

    public function testAnyReportsNotFoundBeforeDenyAndAccountGoneIs401(): void
    {
        $any = ['any' => [['name' => 'admin'], ['name' => 'kingdom', 'id' => 2147000000, 'role' => 'edit']]];
        $this->assertSame(404, $this->http($any, $this->offA));
        $gone = $this->fx->player();
        $this->fx->updatePlayer($gone, ['penalty_box' => 0]);
        $this->assertSame(401, $this->http(['name' => 'authenticated'], 2147000001));
    }

    // ---- combinators and denial accounting ------------------------------------------------

    public function testAllAndAny(): void
    {
        $self = ['name' => 'self', 'player' => 'path.player_id'];
        $any = ['any' => [$self, ['name' => 'admin']]];
        $this->assertSame(200, $this->http($any, $this->plainA, ['player_id' => $this->plainA]));
        $this->assertSame(200, $this->http($any, $this->admin, ['player_id' => $this->plainA]));
        $this->assertSame(403, $this->http($any, $this->offA, ['player_id' => $this->plainA]));
        $this->assertSame(401, $this->http($any, 0, ['player_id' => $this->plainA]));
        $all = ['all' => [['name' => 'admin'], ['name' => 'kingdom', 'id' => $this->kB, 'role' => 'edit']]];
        $this->assertSame(200, $this->http($all, $this->admin));
        $this->assertSame(403, $this->http($all, $this->offB), 'admin leg refuses');
        $this->assertSame(403, $this->http(['all' => [['name' => 'authenticated'], ['name' => 'admin']]], $this->plainA));
    }

    public function testMalformedCombinatorThrowsRatherThanAllowing(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->http(['any' => []], $this->admin);
    }

    public function testDenialsOfAuthenticatedActorsAreCounted(): void
    {
        $this->http(['name' => 'admin'], 0);
        $this->assertSame([], $this->denials, 'no actor, nothing to count');
        $this->http(['name' => 'admin'], $this->plainA);
        $this->http(['name' => 'kingdom', 'id' => 2147000000, 'role' => 'edit'], $this->plainA);
        $this->http(['name' => 'admin'], $this->admin);
        $this->assertSame([['deny', $this->plainA], ['not_found', $this->plainA]], $this->denials);
    }

    public function testResolvedReferencesReadParamsQueryAndBody(): void
    {
        $p = ['name' => 'kingdom', 'id' => 'query.kingdom_id', 'role' => 'edit'];
        $this->assertSame(200, $this->http($p, $this->offA, query: ['kingdom_id' => $this->kA]));
        $this->assertSame(403, $this->http($p, $this->offA, query: ['kingdom_id' => $this->kB]));
        $p = ['name' => 'kingdom', 'id' => 'body.target.kingdom_id', 'role' => 'edit'];
        $this->assertSame(200, $this->http($p, $this->offA, body: ['target' => ['kingdom_id' => $this->kA]]));
    }

    public function testDenialAuditRowNeverCarriesACapabilityTokenFromThePath(): void
    {
        $token = 'Tok' . bin2hex(random_bytes(10));
        $r = new \Ork\Api\Kernel\Request('GET', "/v2/attendance-links/by-token/$token", [], [], '', [], '127.0.0.1', 'rid');
        $r->params = ['link_token' => $token];
        $r->route = ['id' => 'getAttendanceLinkByToken'];
        $row = PolicyEngine::denialAuditRow(\Ork\Api\Policy\Decision::deny('forbidden'), new \Ork\Api\Auth\Principal(null, 0, 'none', null, []), $r);
        $this->assertStringNotContainsString($token, json_encode($row));
        $this->assertSame('GET /v2/attendance-links/by-token/{link_token}', $row['target']);
    }
}
