<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/EventsReadFixture.php';

/**
 * Phase 3 W-10: the Events write routes through the real kernel and the compiled routes (run
 * `php tools/api-spec/build.php` first). W-10.1: POST /events, PATCH and DELETE /events/{event_id}, PUT .../status.
 * W-10.2: occurrences (POST, PATCH, DELETE, PUT .../current).
 *
 * The world is EventsReadFixture (kingdom, park, a far kingdom, a draft event with its creator and event officer) plus a
 * unit, and one player per authority level. Events and occurrences the API creates are removed with their rows.
 * The geocoder (P3-19) is never relied on: every fixture here is address-free, and the occurrence tests assert only
 * that the write succeeded.
 */
final class EventsWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['events:write']];

    private ApiFactsFixture $fx;
    private EventsReadFixture $w;
    private string $tag;
    private int $unit;
    private int $kingdomCreator;  // create on $w->kingdom
    private int $parkCreator;     // create on $w->park
    private int $parkEditor;      // edit (not create) on $w->park
    private int $unitCreator;     // create on the unit
    private int $manager;         // staff with can_manage on the published event's occurrence, no grant
    /** @var list<int> events created through the API */
    private array $created = [];
    /** @var list<string> idempotency keys to remove */
    private array $idemKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->w = new EventsReadFixture($this->fx, $this->pdo);
        $this->tag = 'EW' . strtoupper(bin2hex(random_bytes(3)));
        $this->unit = $this->fx->insert('unit', ['type' => 'Company', 'name' => "{$this->tag} unit"]);
        $home = ['kingdom_id' => $this->w->kingdom, 'park_id' => $this->w->park];
        $this->kingdomCreator = $this->fx->player($home);
        $this->parkCreator = $this->fx->player($home);
        $this->parkEditor = $this->fx->player($home);
        $this->unitCreator = $this->fx->player($home);
        $this->manager = $this->fx->player($home);
        $grant = fn (int $p, array $scope, string $role) => $this->fx->insert('authorization', $scope + ['mundane_id' => $p, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
        $grant($this->kingdomCreator, ['kingdom_id' => $this->w->kingdom], 'create');
        $grant($this->parkCreator, ['park_id' => $this->w->park], 'create');
        $grant($this->parkEditor, ['park_id' => $this->w->park], 'edit');
        $grant($this->unitCreator, ['unit_id' => $this->unit], 'create');
        $this->w->staff($this->w->publishedOcc, $this->manager, 'Autocrat', ['can_manage' => 1]);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $p = DB_PREFIX;
            if ($this->created !== []) {
                $in = implode(',', array_map('intval', $this->created));
                $this->pdo->exec("DELETE FROM {$p}event_fees WHERE event_calendardetail_id IN (SELECT event_calendardetail_id FROM {$p}event_calendardetail WHERE event_id IN ($in))");
                $this->pdo->exec("DELETE FROM {$p}event_links WHERE event_calendardetail_id IN (SELECT event_calendardetail_id FROM {$p}event_calendardetail WHERE event_id IN ($in))");
                $this->pdo->exec("DELETE FROM {$p}event_calendardetail WHERE event_id IN ($in)");
                $this->pdo->exec("DELETE FROM {$p}event WHERE event_id IN ($in)");
            }
            $occ = implode(',', array_map('intval', [$this->w->publishedOcc, $this->w->draftOcc, $this->w->kingdomOcc]));
            $this->pdo->exec("DELETE FROM {$p}event_rsvp WHERE event_calendardetail_id IN ($occ)");
            foreach ($this->idemKeys as $k) {
                $this->pdo->prepare("DELETE FROM {$p}api_idempotency WHERE idem_key_hash = ?")->execute([hash('sha256', $k)]);
            }
        }
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx, $this->w);
        }
        parent::tearDown();
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    private function send(string $method, string $path, ?int $actor, ?array $body = null, ?array $key = null, array $headers = []): \Ork\Api\Kernel\Response
    {
        $o = ['key' => $key ?? self::KEY];
        if ($actor !== null) {
            $o['actor'] = $actor;
        }
        if ($body !== null) {
            $o['body'] = $body;
        }
        if ($headers !== []) {
            $o['headers'] = $headers;
        }
        return $this->call($method, $path, $o);
    }

    private function idem(): array
    {
        $k = 'w10-' . bin2hex(random_bytes(8));
        $this->idemKeys[] = $k;
        return ['Idempotency-Key' => $k];
    }

    private function track(int $eventId): int
    {
        $this->created[] = $eventId;
        return $eventId;
    }

    private function row(int $eventId): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'event WHERE event_id = ?');
        $st->execute([$eventId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : [];
    }

    /** Events whose name starts with $like (this test's own names are tagged, so the count is ours alone). */
    private function eventsNamed(string $like): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'event WHERE name LIKE ?');
        $st->execute([$like . '%']);
        return (int) $st->fetchColumn();
    }

    private function nm(string $suffix = ''): string
    {
        return "{$this->tag} Fest$suffix";
    }

    /** Creates a kingdom event as the kingdom creator and returns its id (tracked). */
    private function newEvent(array $over = [], ?int $actor = null): int
    {
        $body = $over + ['name' => $this->nm()];
        if (!isset($body['park_id']) && !isset($body['unit_id'])) {
            $body += ['kingdom_id' => $this->w->kingdom];
        }
        $r = $this->send('POST', '/v2/events', $actor ?? $this->kingdomCreator, $body, null, $this->idem());
        $this->assertSame(201, $r->status, (string) $r->body);
        return $this->track($this->json($r)['data']['event_id']);
    }

    // ---- W-10.1: POST /events -----------------------------------------------------------------------------------

    public function testCreateEventBoundaryCases(): void
    {
        $this->assertBoundary('createEvent', [], ['name' => $this->nm('Boundary'), 'kingdom_id' => $this->w->kingdom], null, $this->idem());
        $this->assertSame(0, $this->eventsNamed($this->nm('Boundary')), 'no boundary case reached the domain');
    }

    public function testAKingdomOfficerCreatesAKingdomEventThatReadsBackLikeTheGet(): void
    {
        $r = $this->send('POST', '/v2/events', $this->kingdomCreator, ['name' => $this->nm(), 'kingdom_id' => $this->w->kingdom], null, $this->idem());
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->track($d['event_id']);
        $this->assertSame("/api/v2/events/{$d['event_id']}", $this->header($r, 'Location'));
        $this->assertSame($this->nm(), $d['name']);
        $this->assertSame($this->w->kingdom, $d['kingdom_id']);
        $this->assertNull($d['park_id']);
        $this->assertNull($d['unit_id']);
        $this->assertMatchesSchema($r, 'Event');
        $get = $this->call('GET', '/v2/events/' . $d['event_id'], ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']], 'actor' => $this->kingdomCreator]);
        $this->assertSame($d, $this->json($get)['data'], 'the create body equals the GET');
        $this->assertSame('published', $this->row($d['event_id'])['status']);
    }

    public function testAParkOfficerCreatesAParkEventAndTheKingdomIsDerivedFromThePark(): void
    {
        $r = $this->send('POST', '/v2/events', $this->parkCreator, ['name' => $this->nm('Park'), 'park_id' => $this->w->park], null, $this->idem());
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->track($d['event_id']);
        $this->assertSame($this->w->park, $d['park_id']);
        $this->assertSame($this->w->kingdom, $d['kingdom_id'], 'the kingdom is the park\'s');
        $row = $this->row($d['event_id']);
        $this->assertSame([$this->w->kingdom, $this->w->park, 0, 0], [(int) $row['kingdom_id'], (int) $row['park_id'], (int) $row['unit_id'], (int) $row['mundane_id']]);
    }

    public function testAUnitOfficerCreatesAUnitEvent(): void
    {
        $r = $this->send('POST', '/v2/events', $this->unitCreator, ['name' => $this->nm('Unit'), 'unit_id' => $this->unit], null, $this->idem());
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->track($d['event_id']);
        $this->assertSame($this->unit, $d['unit_id']);
        $this->assertNull($d['kingdom_id']);
        $this->assertNull($d['park_id']);
        // a player with no authority over the unit is refused and nothing is written
        $this->assertProblem($this->send('POST', '/v2/events', $this->w->stranger, ['name' => $this->nm('UnitNo'), 'unit_id' => $this->unit], null, $this->idem()), 403, 'forbidden');
        $this->assertSame(0, $this->eventsNamed($this->nm('UnitNo')));
    }

    public function testAPersonalEventIsOwnedByTheActor(): void
    {
        $r = $this->send('POST', '/v2/events', $this->w->stranger, ['name' => $this->nm('Mine')], null, $this->idem());
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->track($d['event_id']);
        $this->assertNull($d['kingdom_id']);
        $this->assertNull($d['park_id']);
        $this->assertNull($d['unit_id']);
        $row = $this->row($d['event_id']);
        $this->assertSame($this->w->stranger, (int) $row['mundane_id'], 'the owner is the actor');
        $this->assertSame([0, 0, 0], [(int) $row['kingdom_id'], (int) $row['park_id'], (int) $row['unit_id']]);
        // there is no owner field in the body
        $bad = $this->send('POST', '/v2/events', $this->w->stranger, ['name' => $this->nm('Owner'), 'owner_player_id' => $this->w->admin], null, $this->idem());
        $this->assertProblem($bad, 422, 'validation_failed');
        $this->assertSame(0, $this->eventsNamed($this->nm('Owner')));
    }

    public function testExactlyOneOwnerScope(): void
    {
        $r = $this->send('POST', '/v2/events', $this->kingdomCreator, ['name' => $this->nm('Two'), 'kingdom_id' => $this->w->kingdom, 'park_id' => $this->w->park], null, $this->idem());
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.park_id', array_column($this->json($r)['errors'] ?? [], 'field'));
        $r = $this->send('POST', '/v2/events', $this->kingdomCreator, ['name' => $this->nm('Two'), 'park_id' => $this->w->park, 'unit_id' => $this->unit], null, $this->idem());
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(0, $this->eventsNamed($this->nm('Two')));
    }

    public function testCreatingInAnotherTenantIsRefusedAndWritesNothing(): void
    {
        $name = $this->nm('Far');
        foreach ([['kingdom_id' => $this->w->farKingdom], ['park_id' => $this->w->farPark]] as $scope) {
            $r = $this->send('POST', '/v2/events', $this->kingdomCreator, ['name' => $name] + $scope, null, $this->idem());
            $this->assertProblem($r, 403, 'forbidden');
        }
        // a park editor holds only edit on the park, not create
        $this->assertProblem($this->send('POST', '/v2/events', $this->parkEditor, ['name' => $name, 'park_id' => $this->w->park], null, $this->idem()), 403, 'forbidden');
        // unknown owners are 404
        $this->assertProblem($this->send('POST', '/v2/events', $this->kingdomCreator, ['name' => $name, 'kingdom_id' => 2147000000], null, $this->idem()), 404, 'not_found');
        $this->assertSame(0, $this->eventsNamed($name));
    }

    public function testCreateEventReplaysOnTheSameIdempotencyKey(): void
    {
        $h = $this->idem();
        $body = ['name' => $this->nm('Replay'), 'kingdom_id' => $this->w->kingdom];
        $first = $this->send('POST', '/v2/events', $this->kingdomCreator, $body, null, $h);
        $this->assertSame(201, $first->status, (string) $first->body);
        $id = $this->track($this->json($first)['data']['event_id']);
        $replay = $this->send('POST', '/v2/events', $this->kingdomCreator, $body, null, $h);
        $this->assertSame(201, $replay->status);
        $this->assertSame('true', $this->header($replay, 'Idempotent-Replayed'));
        $this->assertSame((string) $first->body, (string) $replay->body);
        $this->assertSame(1, $this->eventsNamed($this->nm('Replay')), 'one event, not two');
        $this->assertSame($id, $this->json($replay)['data']['event_id']);
        $none = $this->send('POST', '/v2/events', $this->kingdomCreator, ['name' => $this->nm('NoKey')] + $body);
        $this->assertSame(400, $none->status, (string) $none->body);
        $this->assertSame(0, $this->eventsNamed($this->nm('NoKey')));
    }

    public function testCreateEventValidatesTheBody(): void
    {
        foreach ([
            ['name' => '', 'kingdom_id' => $this->w->kingdom],
            ['name' => '   ', 'kingdom_id' => $this->w->kingdom],
            ['name' => str_repeat('x', 101), 'kingdom_id' => $this->w->kingdom],
            ['name' => $this->nm('Status'), 'kingdom_id' => $this->w->kingdom, 'status' => 'archived'],
            ['kingdom_id' => $this->w->kingdom],
        ] as $body) {
            $this->assertProblem($this->send('POST', '/v2/events', $this->kingdomCreator, $body, null, $this->idem()), 422, 'validation_failed');
        }
        $this->assertSame(0, $this->eventsNamed($this->nm('Status')));
    }

    public function testADraftEventIsCreatedHiddenFromStrangers(): void
    {
        $id = $this->newEvent(['name' => $this->nm('Draft'), 'status' => 'draft']);
        $this->assertSame('draft', $this->row($id)['status']);
        $read = fn (?int $actor) => $this->call('GET', "/v2/events/$id", ['key' => self::KEY] + ($actor !== null ? ['actor' => $actor] : []));
        $this->assertProblem($read($this->w->stranger), 404, 'not_found');
        $this->assertSame(200, $read($this->kingdomCreator)->status);
    }

    // ---- W-10.1: copy_from --------------------------------------------------------------------------------------

    private function copyFrom(int $source, array $over = []): array
    {
        return $over + ['event_id' => $source, 'start' => '2027-05-01T10:00:00', 'end' => '2027-05-01T18:00:00', 'modules' => ['details' => true]];
    }

    public function testCopyFromAVisibleSourceCreatesTheEventWithItsOccurrence(): void
    {
        $r = $this->send('POST', '/v2/events', $this->kingdomCreator, ['name' => $this->nm('Copy'), 'kingdom_id' => $this->w->kingdom, 'copy_from' => $this->copyFrom($this->w->kingdomEvent)], null, $this->idem());
        $this->assertSame(201, $r->status, (string) $r->body);
        $id = $this->track($this->json($r)['data']['event_id']);
        $this->assertSame($this->w->kingdom, $this->json($r)['data']['kingdom_id']);
        $occ = $this->call('GET', "/v2/events/$id/occurrences", ['key' => self::KEY, 'actor' => $this->kingdomCreator]);
        $this->assertSame(200, $occ->status, (string) $occ->body);
        $items = $this->json($occ)['data'];
        $this->assertCount(1, $items);
        $this->assertSame('2027-05-01T10:00:00', $items[0]['start']);
    }

    public function testCopyFromAHiddenDraftIs404AndAForeignScopeIs422(): void
    {
        $name = $this->nm('CopyBad');
        // a draft of another kingdom is hidden from the kingdom creator (who does see the kingdom's own drafts): 404, nothing is created
        $farDraft = $this->w->event($this->nm('FarDraft'), $this->w->farKingdom, 0, $this->w->farOfficer, 'draft');
        $this->w->occurrence($farDraft, '2027-02-01 10:00:00', '2027-02-01 12:00:00');
        $r = $this->send('POST', '/v2/events', $this->kingdomCreator, ['name' => $name, 'kingdom_id' => $this->w->kingdom, 'copy_from' => $this->copyFrom($farDraft)], null, $this->idem());
        $this->assertProblem($r, 404, 'not_found');
        $this->assertContains('body.copy_from.event_id', array_column($this->json($r)['errors'] ?? [], 'field'));
        // an unknown source
        $this->assertProblem($this->send('POST', '/v2/events', $this->kingdomCreator, ['name' => $name, 'kingdom_id' => $this->w->kingdom, 'copy_from' => $this->copyFrom(2147000000)], null, $this->idem()), 404, 'not_found');
        // a source of another kingdom is not available in this scope
        $r = $this->send('POST', '/v2/events', $this->kingdomCreator, ['name' => $name, 'kingdom_id' => $this->w->kingdom, 'copy_from' => $this->copyFrom($this->w->farEvent)], null, $this->idem());
        $this->assertProblem($r, 422, 'validation_failed');
        // copies are for kingdom and park events
        $this->assertProblem($this->send('POST', '/v2/events', $this->unitCreator, ['name' => $name, 'unit_id' => $this->unit, 'copy_from' => $this->copyFrom($this->w->kingdomEvent)], null, $this->idem()), 422, 'validation_failed');
        $this->assertProblem($this->send('POST', '/v2/events', $this->w->stranger, ['name' => $name, 'copy_from' => $this->copyFrom($this->w->kingdomEvent)], null, $this->idem()), 422, 'validation_failed');
        // the end may not be before the start
        $this->assertProblem($this->send('POST', '/v2/events', $this->kingdomCreator, ['name' => $name, 'kingdom_id' => $this->w->kingdom, 'copy_from' => $this->copyFrom($this->w->kingdomEvent, ['end' => '2027-04-30T10:00:00'])], null, $this->idem()), 422, 'validation_failed');
        $this->assertSame(0, $this->eventsNamed($name));
    }

    // ---- W-10.1: PATCH /events/{event_id} -----------------------------------------------------------------------

    public function testBoundaryCasesForTheEventRoutes(): void
    {
        $id = $this->newEvent(['name' => $this->nm('Bnd')]);
        $this->assertBoundary('updateEvent', ['event_id' => $id], ['name' => $this->nm('Bnd2')]);
        $this->assertBoundary('deleteEvent', ['event_id' => $id]);
        $this->assertBoundary('setEventStatus', ['event_id' => $id], ['status' => 'draft']);
        $this->assertSame($this->nm('Bnd'), $this->row($id)['name']);
        $this->assertSame('published', $this->row($id)['status']);
    }

    public function testPatchChangesOnlyTheName(): void
    {
        $id = $this->newEvent(['name' => $this->nm('Old')]);
        $before = $this->row($id);
        $r = $this->send('PATCH', "/v2/events/$id", $this->kingdomCreator, ['name' => $this->nm('New')]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame($this->nm('New'), $this->json($r)['data']['name']);
        $this->assertMatchesSchema($r, 'Event');
        $after = $this->row($id);
        $this->assertSame($this->nm('New'), $after['name']);
        foreach (['kingdom_id', 'park_id', 'unit_id', 'mundane_id', 'status', 'has_heraldry'] as $col) {
            $this->assertSame($before[$col], $after[$col], "$col untouched");
        }
        // the owner and the status have no property on this route
        foreach ([['kingdom_id' => $this->w->farKingdom], ['park_id' => $this->w->park], ['unit_id' => $this->unit], ['mundane_id' => 1], ['status' => 'draft']] as $bad) {
            $this->assertProblem($this->send('PATCH', "/v2/events/$id", $this->kingdomCreator, $bad), 422, 'validation_failed');
        }
        $this->assertSame($before['kingdom_id'], $this->row($id)['kingdom_id']);
    }

    public function testPatchNeedsEditAuthorityOnTheEvent(): void
    {
        $name = $this->w->published;
        $before = $this->row($name);
        // an officer of another kingdom, a stranger and an unrelated staffer are refused and nothing changes
        foreach ([$this->w->farOfficer, $this->w->stranger] as $who) {
            $this->assertProblem($this->send('PATCH', "/v2/events/{$this->w->published}", $who, ['name' => $this->nm('Hijack')]), 403, 'forbidden');
        }
        $this->assertSame($before['name'], $this->row($this->w->published)['name']);
        // the event officer (edit grant) may
        $r = $this->send('PATCH', "/v2/events/{$this->w->published}", $this->w->eventOfficer, ['name' => $before['name']]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertProblem($this->send('PATCH', '/v2/events/2147000000', $this->kingdomCreator, ['name' => 'x']), 404, 'not_found');
    }

    public function testEveryWriteOnAHiddenDraftIs404(): void
    {
        $d = $this->w->draft;
        $before = $this->row($d);
        foreach ([
            ['PATCH', "/v2/events/$d", ['name' => $this->nm('Spy')]],
            ['DELETE', "/v2/events/$d", null],
            ['PUT', "/v2/events/$d/status", ['status' => 'published']],
        ] as [$m, $path, $body]) {
            foreach ([$this->w->stranger, $this->w->farOfficer] as $who) {
                $this->assertProblem($this->send($m, $path, $who, $body), 404, 'not_found');
            }
        }
        $this->assertSame($before['name'], $this->row($d)['name']);
        $this->assertSame('draft', $this->row($d)['status']);
        // whoever may see the draft gets a real answer: the event officer may edit it, and is refused (403) the delete, which needs create
        $this->assertProblem($this->send('DELETE', "/v2/events/$d", $this->w->eventOfficer), 403, 'forbidden');
        $this->assertSame(200, $this->send('PATCH', "/v2/events/$d", $this->w->eventOfficer, ['name' => $before['name']])->status);
    }

    // ---- W-10.1: DELETE /events/{event_id} ----------------------------------------------------------------------

    public function testDeleteRemovesAnEventWithoutOccurrences(): void
    {
        $id = $this->newEvent(['name' => $this->nm('Del')]);
        $r = $this->send('DELETE', "/v2/events/$id", $this->kingdomCreator);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame([], $this->row($id));
    }

    public function testDeleteIsRefusedWhileOccurrencesExistAndNeedsCreateAuthority(): void
    {
        // the published event has an occurrence: 409 and the row stays (the kingdom creator holds create over it)
        $this->assertProblem($this->send('DELETE', "/v2/events/{$this->w->published}", $this->kingdomCreator), 409, 'conflict');
        $this->assertNotSame([], $this->row($this->w->published));
        // an edit-only officer is refused (the route is stricter than the domain, website parity)
        $id = $this->newEvent(['name' => $this->nm('DelNo'), 'park_id' => $this->w->park], $this->parkCreator);
        $this->assertProblem($this->send('DELETE', "/v2/events/$id", $this->parkEditor), 403, 'forbidden');
        $this->assertProblem($this->send('DELETE', "/v2/events/$id", $this->w->farOfficer), 403, 'forbidden');
        $this->assertNotSame([], $this->row($id));
        $this->assertSame(204, $this->send('DELETE', "/v2/events/$id", $this->parkCreator)->status);
    }

    // ---- W-10.1: PUT /events/{event_id}/status ------------------------------------------------------------------

    public function testSetStatusPublishesAndUnpublishes(): void
    {
        $id = $this->newEvent(['name' => $this->nm('Stat'), 'status' => 'draft']);
        $r = $this->send('PUT', "/v2/events/$id/status", $this->kingdomCreator, ['status' => 'published']);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame('published', $this->row($id)['status']);
        $this->assertSame(204, $this->send('PUT', "/v2/events/$id/status", $this->kingdomCreator, ['status' => 'draft'])->status);
        $this->assertSame('draft', $this->row($id)['status']);
        foreach ([['status' => 'archived'], ['status' => null], [], ['status' => 'draft', 'x' => 1]] as $bad) {
            $this->assertProblem($this->send('PUT', "/v2/events/$id/status", $this->kingdomCreator, $bad), 422, 'validation_failed');
        }
        $this->assertProblem($this->send('PUT', '/v2/events/2147000000/status', $this->kingdomCreator, ['status' => 'draft']), 404, 'not_found');
    }

    public function testSetStatusIsRefusedAcrossTenantsAndOpenToStaffWhoManage(): void
    {
        $before = $this->row($this->w->published)['status'];
        $this->assertProblem($this->send('PUT', "/v2/events/{$this->w->published}/status", $this->w->farOfficer, ['status' => 'draft']), 403, 'forbidden');
        $this->assertProblem($this->send('PUT', "/v2/events/{$this->w->published}/status", $this->w->stranger, ['status' => 'draft']), 403, 'forbidden');
        $this->assertSame($before, $this->row($this->w->published)['status']);
        // staff with the manage flag on an occurrence may change the status (event.cap manage)
        $this->assertSame(204, $this->send('PUT', "/v2/events/{$this->w->published}/status", $this->manager, ['status' => 'draft'])->status);
        $this->assertSame('draft', $this->row($this->w->published)['status']);
        $this->assertSame(204, $this->send('PUT', "/v2/events/{$this->w->published}/status", $this->manager, ['status' => 'published'])->status);
    }

    // ---- W-10.1: an acting key writes as its owner ----------------------------------------------------------------

    public function testAnActingKeyCreatesAPersonalEventOwnedByItsOwner(): void
    {
        $acting = ['key_type' => 'secret', 'scopes' => ['events:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->stranger];
        $r = $this->send('POST', '/v2/events', null, ['name' => $this->nm('Acting')], $acting, $this->idem());
        $this->assertSame(201, $r->status, (string) $r->body);
        $id = $this->track($this->json($r)['data']['event_id']);
        $this->assertSame($this->w->stranger, (int) $this->row($id)['mundane_id'], 'the domain row names the owner');
        $write = array_values(array_filter($this->auditRows($this->lastRequest->requestId), fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $write);
        $this->assertSame($this->w->stranger, (int) $write[0]['actor_mundane_id'], 'the request.write row names the owner');
        // and a kingdom write through the same kind of key is authorised as the owner
        $actingKo = ['key_type' => 'secret', 'scopes' => ['events:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->kingdomCreator];
        $r = $this->send('PATCH', "/v2/events/$id", null, ['name' => $this->nm('ActingNo')], $actingKo);
        $this->assertProblem($r, 403, 'forbidden'); // a kingdom officer holds nothing over a stranger's personal event
    }
}
