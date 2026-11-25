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
    /** Names whose classes arrive with F-18.2. */
    private const PENDING_F182 = ['unit.officer', 'event.cap', 'court.manage', 'court.scope', 'calendar_item.view', 'survey.manage', 'survey.create', 'survey.results', 'qualtest.manage', 'qualtest.attempt'];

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
        foreach (array_diff(PolicyRegistry::NAMES, self::PENDING_F182) as $name) {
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

    public function testKeyRequiresKeyAndHidesRestrictedPlayers(): void
    {
        $this->assertSame(401, $this->http(['name' => 'key'], 0, key: false));
        $this->assertSame('key_required', $this->code(['name' => 'key'], 0, key: false));
        $this->assertSame(200, $this->http(['name' => 'key'], 0));
        $policy = ['name' => 'key', 'player' => 'path.player_id'];
        $this->assertSame(200, $this->http($policy, 0, ['player_id' => $this->plainA]));
        $this->assertSame(404, $this->http($policy, 0, ['player_id' => 2147000000]));
        $restricted = $this->fx->player(['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'restricted' => 1]);
        $this->assertSame(404, $this->http($policy, 0, ['player_id' => $restricted]));
        $this->assertSame(404, $this->http($policy, $this->plainB, ['player_id' => $restricted]));
        $this->assertSame(404, $this->http($policy, $this->offB, ['player_id' => $restricted]));
        $this->assertSame(200, $this->http($policy, $restricted, ['player_id' => $restricted]));
        $this->assertSame(200, $this->http($policy, $this->offA, ['player_id' => $restricted]));
        // A restricted actor is treated as logged out.
        $box = $this->fx->player(['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'penalty_box' => 1]);
        $this->assertSame(404, $this->http($policy, $box, ['player_id' => $restricted]));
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
        $e = $this->fx->insert('event', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'unit_id' => 0, 'mundane_id' => $owner, 'name' => 'PT event', 'status' => 'live']);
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
        $e = $this->fx->insert('event', ['kingdom_id' => $this->kA, 'park_id' => $this->parkA, 'unit_id' => 0, 'mundane_id' => $this->plainA, 'name' => 'PT event', 'status' => 'live']);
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

    // ---- fact references ------------------------------------------------------------------

    public function testFactReferenceParentMismatchIs404(): void
    {
        $note = $this->fx->insert('mundane_note', ['mundane_id' => $this->plainA, 'note' => 'n']);
        $policy = ['name' => 'self_or_officer', 'player' => ['fact' => 'note', 'id' => 'path.note_id', 'field' => 'player_id', 'parent' => 'path.player_id']];
        $this->assertSame(200, $this->http($policy, $this->offA, ['player_id' => $this->plainA, 'note_id' => $note]));
        // The officer of B is refused on the real parent, and a path parent that is not the note's player is 404 for everyone.
        $this->assertSame(403, $this->http($policy, $this->offB, ['player_id' => $this->plainA, 'note_id' => $note]));
        $this->assertSame(404, $this->http($policy, $this->offB, ['player_id' => $this->plainB, 'note_id' => $note]));
        $this->assertSame(404, $this->http($policy, $this->admin, ['player_id' => $this->plainB, 'note_id' => $note]));
        $this->assertSame(404, $this->http($policy, $this->offA, ['player_id' => $this->plainA, 'note_id' => 2147000000]));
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
        $this->assertSame(403, $this->http($policy, $this->plainB, ['attendance_id' => $row]));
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
        $under = fn (string $parent, string $field) => ['name' => 'authenticated', 'x' => ['fact' => 'grant', 'id' => 'path.grant_id', 'field' => $field, 'parent' => "path.$parent"]];
        $ids = ['grant_id' => $grant, 'park_id' => $parkId, 'kingdom_id' => $parkId];
        $this->assertSame(200, $this->http($under('park_id', 'park_id'), $this->plainA, $ids));
        $this->assertSame(404, $this->http($under('kingdom_id', 'kingdom_id'), $this->plainA, $ids), 'park 7 grant under /kingdoms/7');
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

    public function testMalformedPolicyThrowsLogicRatherThanAllowing(): void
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
}
