<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/EventsReadFixture.php';

/**
 * The Events write routes through the real kernel and the compiled routes (run
 * `php tools/api-spec/build.php` first). POST /events, PATCH and DELETE /events/{event_id}, PUT .../status.
 * Occurrences (POST, PATCH, DELETE, PUT .../current).
 *
 * The world is EventsReadFixture (kingdom, park, a far kingdom, a draft event with its creator and event officer) plus a
 * unit, and one player per authority level. Events and occurrences the API creates are removed with their rows.
 * The geocoder is never relied on: every fixture here is address-free, and the occurrence tests assert only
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

    // ---- POST /events -----------------------------------------------------------------------------------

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

    /** User decision 2026-12-02: events are for officers, so a unit event is 422 even for a unit officer, and nothing is written. */
    public function testAUnitEventIs422(): void
    {
        $r = $this->send('POST', '/v2/events', $this->unitCreator, ['name' => $this->nm('Unit'), 'unit_id' => $this->unit], null, $this->idem());
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(0, $this->eventsNamed($this->nm('Unit')));
        $r = $this->send('POST', '/v2/events', $this->parkCreator, ['name' => $this->nm('Unit'), 'park_id' => $this->w->park, 'unit_id' => $this->unit], null, $this->idem());
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(0, $this->eventsNamed($this->nm('Unit')));
    }

    /** A personal event (no owner scope) is 422, whoever asks; an owner field does not exist either. */
    public function testAPersonalEventIs422(): void
    {
        foreach ([$this->w->stranger, $this->kingdomCreator] as $who) {
            $r = $this->send('POST', '/v2/events', $who, ['name' => $this->nm('Mine')], null, $this->idem());
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains('body.kingdom_id', array_column($this->json($r)['errors'] ?? [], 'field'));
        }
        $bad = $this->send('POST', '/v2/events', $this->w->stranger, ['name' => $this->nm('Owner'), 'owner_player_id' => $this->w->admin], null, $this->idem());
        $this->assertProblem($bad, 422, 'validation_failed');
        $this->assertSame(0, $this->eventsNamed($this->nm('Mine')) + $this->eventsNamed($this->nm('Owner')));
    }

    public function testExactlyOneOwnerScope(): void
    {
        $r = $this->send('POST', '/v2/events', $this->kingdomCreator, ['name' => $this->nm('Two'), 'kingdom_id' => $this->w->kingdom, 'park_id' => $this->w->park], null, $this->idem());
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.park_id', array_column($this->json($r)['errors'] ?? [], 'field'));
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

    // ---- copy_from --------------------------------------------------------------------------------------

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
        // a legacy personal event cannot be a source: it has no kingdom or park owner
        $legacy = $this->legacyEvent();
        $this->assertProblem($this->send('POST', '/v2/events', $this->kingdomCreator, ['name' => $name, 'kingdom_id' => $this->w->kingdom, 'copy_from' => $this->copyFrom($legacy)], null, $this->idem()), 422, 'validation_failed');
        // the end may not be before the start
        $this->assertProblem($this->send('POST', '/v2/events', $this->kingdomCreator, ['name' => $name, 'kingdom_id' => $this->w->kingdom, 'copy_from' => $this->copyFrom($this->w->kingdomEvent, ['end' => '2027-04-30T10:00:00'])], null, $this->idem()), 422, 'validation_failed');
        $this->assertSame(0, $this->eventsNamed($name));
    }

    // ---- PATCH /events/{event_id} -----------------------------------------------------------------------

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

    // ---- DELETE /events/{event_id} ----------------------------------------------------------------------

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

    // ---- PUT /events/{event_id}/status ------------------------------------------------------------------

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

    // ---- an acting key writes as its owner ----------------------------------------------------------------

    public function testAnActingKeyCreatesAParkEventAsItsOwner(): void
    {
        $acting = ['key_type' => 'secret', 'scopes' => ['events:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->parkCreator];
        $r = $this->send('POST', '/v2/events', null, ['name' => $this->nm('Acting'), 'park_id' => $this->w->park], $acting, $this->idem());
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->track($this->json($r)['data']['event_id']);
        $write = array_values(array_filter($this->auditRows($this->lastRequest->requestId), fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $write);
        $this->assertSame($this->parkCreator, (int) $write[0]['actor_mundane_id'], 'the request.write row names the owner');
        // a key owned by a player with no authority is refused the same write
        $actingNo = ['key_type' => 'secret', 'scopes' => ['events:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->stranger];
        $this->assertProblem($this->send('POST', '/v2/events', null, ['name' => $this->nm('ActingNo'), 'park_id' => $this->w->park], $actingNo, $this->idem()), 403, 'forbidden');
        $this->assertSame(0, $this->eventsNamed($this->nm('ActingNo')));
    }

    // ---- user decision 2026-12-02): legacy player- or unit-owned events and event deletion --------------

    /** A legacy event owned by a player (no kingdom, no park), inserted directly, with one occurrence. */
    private function legacyEvent(int $owner = 0): int
    {
        return $this->track($this->w->event($this->nm('Legacy'), 0, 0, $owner > 0 ? $owner : $this->w->stranger, 'published'));
    }

    public function testAParkOfficerCreatesAParkEventAndGets201(): void
    {
        $r = $this->send('POST', '/v2/events', $this->parkCreator, ['name' => $this->nm('ParkOk'), 'park_id' => $this->w->park], null, $this->idem());
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->track($this->json($r)['data']['event_id']);
    }

    public function testALegacyEventTakesNoOccurrenceOrSignIn(): void
    {
        $owner = $this->w->stranger;
        $personal = $this->legacyEvent($owner);
        $unitOwned = $this->track($this->fx->insert('event', ['kingdom_id' => 0, 'park_id' => 0, 'mundane_id' => $owner, 'unit_id' => $this->unit, 'name' => $this->nm('LegacyUnit')]));
        foreach ([$personal, $unitOwned] as $e) {
            $o = $this->w->occurrence($e, '2027-01-01 10:00:00', '2027-01-01 12:00:00');
            $before = $this->occCount($e);
            $r = $this->send('POST', "/v2/events/$e/occurrences", $owner, $this->occBody());
            $this->assertProblem($r, 409, 'conflict');
            $this->assertStringContainsString('website', (string) $this->json($r)['detail']);
            $this->assertSame($before, $this->occCount($e), 'no occurrence was added');
            $att = ['key_type' => 'secret', 'scopes' => ['attendance:write']];
            $r = $this->send('POST', "/v2/events/$e/occurrences/$o/attendance", $owner, ['player_id' => $this->kingdomCreator, 'class_id' => 1, 'credits' => 1], $att, $this->idem());
            $this->assertProblem($r, 409, 'conflict');
            $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "attendance WHERE event_calendardetail_id = $o")->fetchColumn(), 'no attendance was recorded');
        }
        // rename and delete still work on a legacy event
        $this->assertSame(200, $this->send('PATCH', "/v2/events/$personal", $owner, ['name' => $this->nm('LegacyRenamed')])->status);
    }

    public function testDeleteRemovesTheEventsGrantsAndFreesTheirHolders(): void
    {
        $e = $this->fxEvent('Grants');
        $holder = $this->fx->player(['kingdom_id' => $this->w->farKingdom, 'park_id' => $this->w->farPark]);
        $auth = $this->fx->insert('authorization', ['mundane_id' => $holder, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => $e, 'unit_id' => 0, 'role' => 'edit']);
        $other = $this->fx->insert('authorization', ['mundane_id' => $holder, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => $this->w->published, 'unit_id' => 0, 'role' => 'edit']);
        $moderation = new ApiDataPlayerModeration();
        $count = fn (int $id): int => (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "authorization WHERE authorization_id = $id")->fetchColumn();
        // before: the grant on the event counts against a cover check by an actor who holds no authority over that event
        $this->assertFalse($moderation->authority_covered($this->w->farOfficer, $holder, true));
        $this->assertSame(204, $this->send('DELETE', "/v2/events/$e", $this->kingdomCreator)->status);
        $this->assertSame([], $this->row($e));
        $this->assertSame(0, $count($auth), 'the grant of the deleted event is gone');
        $this->assertSame(1, $count($other), 'a grant on another event stays');
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "authorization WHERE authorization_id = $other");
        $this->assertTrue($moderation->authority_covered($this->w->farOfficer, $holder, true), 'the holder no longer blocks the cover check');
    }

    public function testARefusedDeleteKeepsTheGrants(): void
    {
        $e = $this->fxEvent('GrantsKeep');
        $this->w->occurrence($e, '2027-01-01 10:00:00', '2027-01-01 12:00:00');
        $holder = $this->fx->player(['kingdom_id' => $this->w->farKingdom, 'park_id' => $this->w->farPark]);
        $auth = $this->fx->insert('authorization', ['mundane_id' => $holder, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => $e, 'unit_id' => 0, 'role' => 'edit']);
        $this->assertProblem($this->send('DELETE', "/v2/events/$e", $this->kingdomCreator), 409, 'conflict');
        $this->assertProblem($this->send('DELETE', "/v2/events/$e", $this->w->farOfficer), 403, 'forbidden');
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "authorization WHERE authorization_id = $auth")->fetchColumn());
    }

    // ---- occurrences --------------------------------------------------------------------------------------

    /** A fixture event of the kingdom (creator $kingdomCreator), tracked so API-created occurrences are removed. */
    private function fxEvent(string $suffix = '', string $status = 'published'): int
    {
        return $this->track($this->w->event($this->nm("Occ$suffix"), $this->w->kingdom, 0, $this->kingdomCreator, $status));
    }

    private function occRow(int $occ): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_calendardetail_id = ?');
        $st->execute([$occ]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : [];
    }

    private function occCount(int $event): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'event_calendardetail WHERE event_id = ' . $event)->fetchColumn();
    }

    /** @return list<array{string,float}> */
    private function feesOf(int $occ): array
    {
        $rows = $this->pdo->query('SELECT admission_type, cost FROM ' . DB_PREFIX . "event_fees WHERE event_calendardetail_id = $occ ORDER BY sort_order, event_fees_id")->fetchAll(PDO::FETCH_NUM);
        return array_map(fn (array $r): array => [(string) $r[0], (float) $r[1]], $rows);
    }

    /** @return list<array{string,string,string}> */
    private function linksOf(int $occ): array
    {
        return array_map('array_values', $this->pdo->query('SELECT title, url, icon FROM ' . DB_PREFIX . "event_links WHERE event_calendardetail_id = $occ ORDER BY sort_order, event_links_id")->fetchAll(PDO::FETCH_NUM));
    }

    private function occBody(array $over = []): array
    {
        return $over + ['start' => '2027-06-01T10:00:00', 'end' => '2027-06-01T18:00:00'];
    }

    public function testBoundaryCasesForTheOccurrenceRoutes(): void
    {
        $e = $this->fxEvent('Bnd');
        $o = $this->w->occurrence($e, '2027-01-01 10:00:00', '2027-01-01 12:00:00');
        $this->assertBoundary('createEventOccurrence', ['event_id' => $e], $this->occBody());
        $this->assertBoundary('updateEventOccurrence', ['event_id' => $e, 'occurrence_id' => $o], ['price' => 3]);
        $this->assertBoundary('deleteEventOccurrence', ['event_id' => $e, 'occurrence_id' => $o]);
        $this->assertBoundary('setEventOccurrenceCurrent', ['event_id' => $e, 'occurrence_id' => $o]);
        $this->assertSame(1, $this->occCount($e), 'no boundary case reached the domain');
    }

    public function testCreateAnOccurrenceWithFeesAndLinksReadsBackLikeTheGet(): void
    {
        $e = $this->fxEvent('Create');
        $body = $this->occBody([
            'price' => 12.5, 'description' => 'Bring armor.', 'url' => 'https://example.org/e', 'url_name' => 'Site', 'event_type' => 'day_event',
            'fees' => [['admission_type' => 'Weekend', 'cost' => 25], ['admission_type' => 'Day', 'cost' => 10.5]],
            'links' => [['title' => 'Facebook', 'url' => 'https://example.org/fb', 'icon' => 'fab fa-facebook'], ['title' => 'Mail', 'url' => 'mailto:crown@example.org']],
        ]);
        $r = $this->send('POST', "/v2/events/$e/occurrences", $this->kingdomCreator, $body, null, $this->idem());
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $occ = $d['occurrence']['occurrence_id'];
        $this->assertSame("/api/v2/events/$e/occurrences/$occ", $this->header($r, 'Location'));
        $this->assertSame('2027-06-01T10:00:00', $d['occurrence']['start']);
        $this->assertSame('2027-06-01T18:00:00', $d['occurrence']['end']);
        $this->assertTrue($d['occurrence']['current']);
        $this->assertSame(12.5, (float) $d['occurrence']['price']);
        $this->assertMatchesSchema($r, 'EventOccurrenceDetail');
        $this->assertSame([['Weekend', 25.0], ['Day', 10.5]], $this->feesOf($occ));
        $this->assertSame([['Facebook', 'https://example.org/fb', 'fab fa-facebook'], ['Mail', 'mailto:crown@example.org', 'fas fa-link']], $this->linksOf($occ));
        $this->assertSame('Day Event', $this->occRow($occ)['event_type']);
        $get = $this->call('GET', "/v2/events/$e/occurrences/$occ", ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']], 'actor' => $this->kingdomCreator]);
        $this->assertSame($d, $this->json($get)['data'], 'the create body equals the GET');
    }

    public function testANewOccurrenceIsCurrentByDefaultAndRetiresTheOthers(): void
    {
        $e = $this->fxEvent('Cur');
        $first = $this->w->occurrence($e, '2027-01-01 10:00:00', '2027-01-01 12:00:00');
        $r = $this->send('POST', "/v2/events/$e/occurrences", $this->kingdomCreator, $this->occBody());
        $this->assertSame(201, $r->status, (string) $r->body);
        $second = $this->json($r)['data']['occurrence']['occurrence_id'];
        $this->assertSame([0, 1], [(int) $this->occRow($first)['current'], (int) $this->occRow($second)['current']]);
        $r = $this->send('POST', "/v2/events/$e/occurrences", $this->kingdomCreator, $this->occBody(['current' => false, 'start' => '2027-07-01T10:00:00', 'end' => '2027-07-01T12:00:00']));
        $this->assertSame(201, $r->status, (string) $r->body);
        $third = $this->json($r)['data']['occurrence']['occurrence_id'];
        $this->assertSame([1, 0], [(int) $this->occRow($second)['current'], (int) $this->occRow($third)['current']]);
    }

    public function testCreateAnOccurrenceIsRefusedForOtherTenantsAndHiddenDrafts(): void
    {
        $before = $this->occCount($this->w->farEvent);
        foreach ([$this->kingdomCreator, $this->w->stranger] as $who) {
            $this->assertProblem($this->send('POST', "/v2/events/{$this->w->farEvent}/occurrences", $who, $this->occBody()), 403, 'forbidden');
        }
        // an edit-only officer holds edit, not create
        $this->assertProblem($this->send('POST', "/v2/events/{$this->w->published}/occurrences", $this->w->eventOfficer, $this->occBody()), 403, 'forbidden');
        // a hidden draft is 404 for those who may not see it
        $draftBefore = $this->occCount($this->w->draft);
        foreach ([$this->w->stranger, $this->w->farOfficer] as $who) {
            $this->assertProblem($this->send('POST', "/v2/events/{$this->w->draft}/occurrences", $who, $this->occBody()), 404, 'not_found');
        }
        $this->assertProblem($this->send('POST', '/v2/events/2147000000/occurrences', $this->kingdomCreator, $this->occBody()), 404, 'not_found');
        $this->assertSame($before, $this->occCount($this->w->farEvent));
        $this->assertSame($draftBefore, $this->occCount($this->w->draft));
    }

    public function testCreateAnOccurrenceValidatesTheBody(): void
    {
        $e = $this->fxEvent('Val');
        $fee = ['admission_type' => 'Day', 'cost' => 1];
        $link = ['title' => 'T', 'url' => 'https://example.org/x'];
        $cases = [
            'body.end' => $this->occBody(['end' => '2027-05-31T10:00:00']),
            'body.at_park_id' => $this->occBody(['at_park_id' => 2147000000]),
            'body.url' => $this->occBody(['url' => 'javascript:alert(1)']),
            'body.map_url' => $this->occBody(['map_url' => 'ftp://example.org/x']),
            'body.links[0].url' => $this->occBody(['links' => [['title' => 'T', 'url' => 'javascript:alert(1)']]]),
            'body.fees' => $this->occBody(['fees' => array_fill(0, 21, $fee)]),
            'body.links' => $this->occBody(['links' => array_fill(0, 21, $link)]),
            'body.event_type' => $this->occBody(['event_type' => 'Tournament']),
            'body.price' => $this->occBody(['price' => 10000]),
            'body.start' => $this->occBody(['start' => '2027-06-01']),
        ];
        foreach ($cases as $field => $body) {
            $r = $this->send('POST', "/v2/events/$e/occurrences", $this->kingdomCreator, $body);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains($field, array_column($this->json($r)['errors'] ?? [], 'field'), "$field: " . $r->body);
        }
        // an object where a list belongs is refused too (the keys would reach the domain's SQL)
        $obj = $this->send('POST', "/v2/events/$e/occurrences", $this->kingdomCreator, $this->occBody(['fees' => ['x' => $fee]]));
        $this->assertProblem($obj, 422, 'validation_failed');
        $this->assertSame(0, $this->occCount($e), 'nothing was written');
    }

    public function testCreateAnOccurrenceReplaysOnTheSameIdempotencyKey(): void
    {
        $e = $this->fxEvent('Idem');
        $h = $this->idem();
        $first = $this->send('POST', "/v2/events/$e/occurrences", $this->kingdomCreator, $this->occBody(), null, $h);
        $this->assertSame(201, $first->status, (string) $first->body);
        $replay = $this->send('POST', "/v2/events/$e/occurrences", $this->kingdomCreator, $this->occBody(), null, $h);
        $this->assertSame(201, $replay->status);
        $this->assertSame('true', $this->header($replay, 'Idempotent-Replayed'));
        $this->assertSame((string) $first->body, (string) $replay->body);
        $this->assertSame(1, $this->occCount($e), 'one occurrence, not two');
    }

    // ---- PATCH an occurrence ------------------------------------------------------------------------------

    /** An occurrence with every merge-relevant column set, fees, links and a type, by fixture rows (the geocoder is not involved). */
    private function richOccurrence(string $suffix): array
    {
        $e = $this->fxEvent($suffix);
        $o = $this->w->occurrence($e, '2027-03-01 10:00:00', '2027-03-01 18:00:00', [
            'price' => 7, 'description' => 'Original description.', 'url' => 'https://example.org/orig', 'url_name' => 'Orig',
            'address' => '', 'city' => '', 'province' => '', 'postal_code' => '', 'country' => 'US', 'map_url' => 'https://maps.example.org/o',
            'map_url_name' => 'OM', 'event_type' => 'Meeting',
        ]);
        $this->fx->insert('event_fees', ['event_calendardetail_id' => $o, 'admission_type' => 'Orig fee', 'cost' => 5, 'sort_order' => 0]);
        $this->fx->insert('event_links', ['event_calendardetail_id' => $o, 'title' => 'Orig link', 'url' => 'https://example.org/l', 'icon' => 'fas fa-globe', 'sort_order' => 0]);
        return [$e, $o];
    }

    public function testPatchMergesOnlyTheSentPropertiesAndKeepsFeesLinksAndType(): void
    {
        [$e, $o] = $this->richOccurrence('Merge');
        $r = $this->send('PATCH', "/v2/events/$e/occurrences/$o", $this->kingdomCreator, ['price' => 9.5, 'description' => null]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'EventOccurrenceDetail');
        $row = $this->occRow($o);
        $this->assertSame(9.5, (float) $row['price']);
        $this->assertSame('', (string) $row['description'], 'null clears');
        $this->assertSame('https://example.org/orig', $row['url'], 'an unsent property is kept');
        $this->assertSame('https://maps.example.org/o', $row['map_url']);
        $this->assertSame('2027-03-01 10:00:00', $row['event_start']);
        // the domain keeps a country only beside an address, city, province or postal code: with none, it is blanked
        $this->assertSame('', $row['country']);
        $this->assertSame('Meeting', $row['event_type'], 'the type is kept');
        $this->assertSame(1, (int) $row['current'], 'current is untouched');
        $this->assertSame([['Orig fee', 5.0]], $this->feesOf($o));
        $this->assertSame([['Orig link', 'https://example.org/l', 'fas fa-globe']], $this->linksOf($o));
        $this->assertSame($this->json($r)['data'], $this->json($this->call('GET', "/v2/events/$e/occurrences/$o", ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']], 'actor' => $this->kingdomCreator]))['data']);
    }

    public function testPatchReplacesFeesOrLinksWholesaleAndKeepsTheOtherList(): void
    {
        [$e, $o] = $this->richOccurrence('Lists');
        $r = $this->send('PATCH', "/v2/events/$e/occurrences/$o", $this->kingdomCreator, ['fees' => [['admission_type' => 'A', 'cost' => 1], ['admission_type' => 'B', 'cost' => 2]]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([['A', 1.0], ['B', 2.0]], $this->feesOf($o));
        $this->assertSame([['Orig link', 'https://example.org/l', 'fas fa-globe']], $this->linksOf($o), 'the links were not sent, so they stay');
        $r = $this->send('PATCH', "/v2/events/$e/occurrences/$o", $this->kingdomCreator, ['links' => []]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([], $this->linksOf($o));
        $this->assertSame([['A', 1.0], ['B', 2.0]], $this->feesOf($o));
        // the type changes through its own validated call, and null clears it
        $this->assertSame(200, $this->send('PATCH', "/v2/events/$e/occurrences/$o", $this->kingdomCreator, ['event_type' => 'althing'])->status);
        $this->assertSame('Althing', $this->occRow($o)['event_type']);
        $this->assertSame(200, $this->send('PATCH', "/v2/events/$e/occurrences/$o", $this->kingdomCreator, ['event_type' => null])->status);
        $this->assertNull($this->occRow($o)['event_type']);
    }

    public function testPatchCannotReachCurrentVenueParkOrHeraldry(): void
    {
        [$e, $o] = $this->richOccurrence('Guard');
        $before = $this->occRow($o);
        foreach ([['current' => false], ['at_park_id' => $this->w->park], ['heraldry' => 'x'], ['heraldry_url' => 'http://example.org/x.png'], ['event_id' => $this->w->farEvent]] as $bad) {
            $this->assertProblem($this->send('PATCH', "/v2/events/$e/occurrences/$o", $this->kingdomCreator, $bad), 422, 'validation_failed');
        }
        $this->assertSame($before, $this->occRow($o));
    }

    public function testPatchValidatesAndKeepsTheDatesInOrder(): void
    {
        [$e, $o] = $this->richOccurrence('Dates');
        $before = $this->occRow($o);
        $r = $this->send('PATCH', "/v2/events/$e/occurrences/$o", $this->kingdomCreator, ['end' => '2027-02-28T10:00:00']);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.end', array_column($this->json($r)['errors'] ?? [], 'field'));
        $this->assertProblem($this->send('PATCH', "/v2/events/$e/occurrences/$o", $this->kingdomCreator, ['url' => 'javascript:alert(1)']), 422, 'validation_failed');
        $this->assertProblem($this->send('PATCH', "/v2/events/$e/occurrences/$o", $this->kingdomCreator, ['fees' => array_fill(0, 21, ['admission_type' => 'x', 'cost' => 1])]), 422, 'validation_failed');
        $this->assertSame($before, $this->occRow($o));
        // moving both dates is fine
        $this->assertSame(200, $this->send('PATCH', "/v2/events/$e/occurrences/$o", $this->kingdomCreator, ['start' => '2027-04-01T09:00', 'end' => '2027-04-02T09:00:00'])->status);
        $this->assertSame(['2027-04-01 09:00:00', '2027-04-02 09:00:00'], [$this->occRow($o)['event_start'], $this->occRow($o)['event_end']]);
    }

    public function testPatchAuthorityTenantsPairsAndDrafts(): void
    {
        [$e, $o] = $this->richOccurrence('Auth');
        $before = $this->occRow($o);
        foreach ([$this->w->farOfficer, $this->w->stranger] as $who) {
            $this->assertProblem($this->send('PATCH', "/v2/events/$e/occurrences/$o", $who, ['price' => 99]), 403, 'forbidden');
        }
        $this->assertSame($before, $this->occRow($o), 'no fixture row changed');
        // an occurrence under another event's path is 404 even for a caller who may manage both
        $this->assertProblem($this->send('PATCH', "/v2/events/{$this->w->kingdomEvent}/occurrences/$o", $this->kingdomCreator, ['price' => 99]), 404, 'not_found');
        $this->assertProblem($this->send('PATCH', "/v2/events/$e/occurrences/2147000000", $this->kingdomCreator, ['price' => 99]), 404, 'not_found');
        // a hidden draft is 404
        foreach ([$this->w->stranger, $this->w->farOfficer] as $who) {
            $this->assertProblem($this->send('PATCH', "/v2/events/{$this->w->draft}/occurrences/{$this->w->draftOcc}", $who, ['price' => 99]), 404, 'not_found');
        }
        // staff holding the manage flag on the occurrence may change it, and nobody else on the staff list
        $this->assertSame(200, $this->send('PATCH', "/v2/events/{$this->w->published}/occurrences/{$this->w->publishedOcc}", $this->manager, ['price' => 6])->status);
        $this->assertSame(6.0, (float) $this->occRow($this->w->publishedOcc)['price']);
        $this->assertSame(200, $this->send('PATCH', "/v2/events/{$this->w->published}/occurrences/{$this->w->publishedOcc}", $this->w->eventOfficer, ['price' => 5])->status);
    }

    // ---- DELETE an occurrence and PUT .../current ---------------------------------------------------------

    public function testDeleteAnOccurrence(): void
    {
        $e = $this->fxEvent('Del');
        $o = $this->w->occurrence($e, '2027-01-01 10:00:00', '2027-01-01 12:00:00');
        $keep = $this->w->occurrence($e, '2027-02-01 10:00:00', '2027-02-01 12:00:00');
        $r = $this->send('DELETE', "/v2/events/$e/occurrences/$o", $this->kingdomCreator);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame([], $this->occRow($o));
        $this->assertNotSame([], $this->occRow($keep));
        $this->assertProblem($this->send('DELETE', "/v2/events/$e/occurrences/$o", $this->kingdomCreator), 404, 'not_found');
    }

    public function testDeleteIsRefusedWhileRsvpsOrAttendanceExist(): void
    {
        $e = $this->fxEvent('DelDeps');
        $withRsvp = $this->w->occurrence($e, '2027-01-01 10:00:00', '2027-01-01 12:00:00');
        $withAttendance = $this->w->occurrence($e, '2027-02-01 10:00:00', '2027-02-01 12:00:00');
        $rsvp = $this->fx->insert('event_rsvp', ['event_calendardetail_id' => $withRsvp, 'mundane_id' => $this->w->stranger, 'status' => 'going']);
        $att = $this->fx->insert('attendance', ['mundane_id' => $this->w->stranger, 'event_id' => $e, 'event_calendardetail_id' => $withAttendance, 'date' => '2027-02-01', 'park_id' => 0, 'kingdom_id' => $this->w->kingdom, 'class_id' => 0, 'credits' => 1]);
        $this->assertProblem($this->send('DELETE', "/v2/events/$e/occurrences/$withRsvp", $this->kingdomCreator), 409, 'conflict');
        $this->assertProblem($this->send('DELETE', "/v2/events/$e/occurrences/$withAttendance", $this->kingdomCreator), 409, 'conflict');
        $this->assertNotSame([], $this->occRow($withRsvp));
        $this->assertNotSame([], $this->occRow($withAttendance));
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "event_rsvp WHERE rsvp_id = $rsvp")->fetchColumn(), 'the RSVP was not cascade-deleted');
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "attendance WHERE attendance_id = $att")->fetchColumn());
        // once the RSVP is gone the occurrence can go
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "event_rsvp WHERE rsvp_id = $rsvp");
        $this->assertSame(204, $this->send('DELETE', "/v2/events/$e/occurrences/$withRsvp", $this->kingdomCreator)->status);
    }

    public function testDeleteAndCurrentNeedCreateAuthorityAndTheRightEvent(): void
    {
        $e = $this->fxEvent('DelAuth');
        $o = $this->w->occurrence($e, '2027-01-01 10:00:00', '2027-01-01 12:00:00');
        foreach (['DELETE' => "/v2/events/$e/occurrences/$o", 'PUT' => "/v2/events/$e/occurrences/$o/current"] as $m => $path) {
            foreach ([$this->w->farOfficer, $this->w->stranger] as $who) {
                $this->assertProblem($this->send($m, $path, $who), 403, 'forbidden');
            }
            // manage-flag staff and edit-only officers do not hold create
            $this->assertProblem($this->send($m, str_replace((string) $e, (string) $this->w->published, str_replace((string) $o, (string) $this->w->publishedOcc, $path)), $this->manager), 403, 'forbidden');
            // the occurrence of another event under this event's path is 404
            $this->assertProblem($this->send($m, str_replace((string) $o, (string) $this->w->kingdomOcc, $path), $this->kingdomCreator), 404, 'not_found');
            // a hidden draft is 404
            $draftPath = str_replace((string) $e, (string) $this->w->draft, str_replace((string) $o, (string) $this->w->draftOcc, $path));
            $this->assertProblem($this->send($m, $draftPath, $this->w->stranger), 404, 'not_found');
        }
        $this->assertNotSame([], $this->occRow($o));
        $this->assertNotSame([], $this->occRow($this->w->kingdomOcc));
        $this->assertNotSame([], $this->occRow($this->w->draftOcc));
    }

    public function testAnOccurrenceWhoseFeesCannotBeSavedIsRemovedAgain(): void
    {
        $e = $this->fxEvent('FeeFail');
        $was = $this->w->occurrence($e, '2027-01-01 10:00:00', '2027-01-01 12:00:00', ['current' => 1]);
        $p = DB_PREFIX;
        $this->pdo->exec("CREATE TRIGGER {$p}fee_fail BEFORE INSERT ON {$p}event_fees FOR EACH ROW BEGIN IF NEW.admission_type = 'REFUSED' THEN SIGNAL SQLSTATE '45000'; END IF; END");
        try {
            $r = @$this->send('POST', "/v2/events/$e/occurrences", $this->kingdomCreator, $this->occBody(['fees' => [['admission_type' => 'REFUSED', 'cost' => 1]]]));
        } finally {
            $this->pdo->exec("DROP TRIGGER {$p}fee_fail");
        }
        $this->assertSame(500, $r->status, (string) $r->body);
        $left = $this->pdo->query("SELECT event_calendardetail_id, current FROM {$p}event_calendardetail WHERE event_id = $e")->fetchAll(PDO::FETCH_NUM);
        $this->assertEquals([[$was, 1]], $left);
    }

    public function testSetCurrentMakesTheOccurrenceTheOnlyCurrentOne(): void
    {
        $e = $this->fxEvent('SetCur');
        $a = $this->w->occurrence($e, '2027-01-01 10:00:00', '2027-01-01 12:00:00', ['current' => 1]);
        $b = $this->w->occurrence($e, '2027-02-01 10:00:00', '2027-02-01 12:00:00', ['current' => 0]);
        $c = $this->w->occurrence($e, '2027-03-01 10:00:00', '2027-03-01 12:00:00', ['current' => 0]);
        $r = $this->send('PUT', "/v2/events/$e/occurrences/$b/current", $this->kingdomCreator);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame([0, 1, 0], [(int) $this->occRow($a)['current'], (int) $this->occRow($b)['current'], (int) $this->occRow($c)['current']]);
        // `modified` is in PHP's zone like every other write, and only on the rows that changed
        foreach ([$a, $b] as $changed) {
            $this->assertEqualsWithDelta(time(), strtotime($this->occRow($changed)['modified']), 60);
        }
        $was = $this->occRow($b)['modified'];
        // repeating is harmless
        $this->assertSame(204, $this->send('PUT', "/v2/events/$e/occurrences/$b/current", $this->kingdomCreator)->status);
        $this->assertSame([0, 1, 0], [(int) $this->occRow($a)['current'], (int) $this->occRow($b)['current'], (int) $this->occRow($c)['current']]);
        $this->assertSame($was, $this->occRow($b)['modified']);
        // there is no body
        $withBody = $this->send('PUT', "/v2/events/$e/occurrences/$c/current", $this->kingdomCreator, ['current' => false]);
        $this->assertContains($withBody->status, [400, 415, 422], (string) $withBody->body);
        $this->assertSame(1, (int) $this->occRow($b)['current']);
    }

    public function testAnActingKeyDeletesAnOccurrenceAsItsOwner(): void
    {
        $e = $this->fxEvent('ActDel');
        $o = $this->w->occurrence($e, '2027-01-01 10:00:00', '2027-01-01 12:00:00');
        $acting = ['key_type' => 'secret', 'scopes' => ['events:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->kingdomCreator];
        $r = $this->send('DELETE', "/v2/events/$e/occurrences/$o", null, null, $acting);
        $this->assertSame(204, $r->status, (string) $r->body);
        $st = $this->pdo->prepare('SELECT by_whom_id FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Event::DeleteEventDetail' AND entity_id = ? ORDER BY danger_audit_id DESC LIMIT 1");
        $st->execute([$e]);
        $this->assertSame($this->kingdomCreator, (int) $st->fetchColumn(), 'the domain audit names the owner');
        $write = array_values(array_filter($this->auditRows($this->lastRequest->requestId), fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $write);
        $this->assertSame($this->kingdomCreator, (int) $write[0]['actor_mundane_id'], 'the request.write row names the owner');
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Event::DeleteEventDetail' AND entity_id = $e");
    }

    public function testAnActingKeyCreatesAnOccurrenceAsItsOwner(): void
    {
        $e = $this->fxEvent('ActCreate');
        $acting = ['key_type' => 'secret', 'scopes' => ['events:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->kingdomCreator];
        $r = $this->send('POST', "/v2/events/$e/occurrences", null, $this->occBody(['fees' => [['admission_type' => 'Day', 'cost' => 3]]]), $acting);
        $this->assertSame(201, $r->status, (string) $r->body);
        $write = array_values(array_filter($this->auditRows($this->lastRequest->requestId), fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertSame($this->kingdomCreator, (int) ($write[0]['actor_mundane_id'] ?? 0));
        $this->assertSame(1, $this->occCount($e));
        // a key owned by a stranger is refused the same write
        $actingNo = ['key_type' => 'secret', 'scopes' => ['events:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->stranger];
        $this->assertProblem($this->send('POST', "/v2/events/$e/occurrences", null, $this->occBody(), $actingNo), 403, 'forbidden');
        $this->assertSame(1, $this->occCount($e));
    }

    /** An address reaches the geocoder (an external call the test cannot control); only the success and a clean body are asserted. */
    public function testAnAddressCrossesTheGeocoderAndTheWriteStillSucceeds(): void
    {
        $e = $this->fxEvent('Geo');
        $r = $this->send('POST', "/v2/events/$e/occurrences", $this->kingdomCreator, $this->occBody(['address' => '1 Main St', 'city' => 'Austin', 'province' => 'TX']));
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertIsArray(json_decode((string) $r->body, true), 'no warning text leaked into the body');
        $occ = $this->json($r)['data']['occurrence']['occurrence_id'];
        $p = $this->send('PATCH', "/v2/events/$e/occurrences/$occ", $this->kingdomCreator, ['address' => '2 Elm St', 'city' => 'Austin']);
        $this->assertSame(200, $p->status, (string) $p->body);
        $this->assertIsArray(json_decode((string) $p->body, true));
    }

    /** The lists reach the domain through array_values(), so a key in a list can never be concatenated into its SQL. */
    public function testTheMergeRekeysFeesAndLinksBeforeTheDomain(): void
    {
        [$e, $o] = $this->richOccurrence('Rekey');
        $token = $this->sessions->seedSession($this->kingdomCreator);
        $r = (new ApiDataEvents())->update_occurrence($token, $e, $o, [
            'fees' => ['1; DELETE FROM x' => ['admission_type' => 'Keyed', 'cost' => 2]],
            'links' => ['7 OR 1=1' => ['title' => 'Keyed', 'url' => 'https://example.org/k']],
        ]);
        $this->assertSame(0, $r['Status'], json_encode($r));
        $this->assertSame([['Keyed', 2.0]], $this->feesOf($o));
        $this->assertSame([['Keyed', 'https://example.org/k', 'fas fa-link']], $this->linksOf($o));
        $this->assertSame(-1, (new ApiDataEvents())->update_occurrence($token, $this->w->kingdomEvent, $o, ['price' => 1])['Status'], 'an occurrence of another event is not found');
    }

    /** The type round-trips: written as a snake_case value, read back by every occurrence read, null when cleared (ruling on W-10 concern 2). */
    public function testEventTypeRoundTripsThroughTheReads(): void
    {
        $e = $this->fxEvent('Type');
        $r = $this->send('POST', "/v2/events/$e/occurrences", $this->kingdomCreator, $this->occBody(['event_type' => 'crown_qualifications']));
        $this->assertSame(201, $r->status, (string) $r->body);
        $occ = $this->json($r)['data']['occurrence']['occurrence_id'];
        $this->assertSame('crown_qualifications', $this->json($r)['data']['occurrence']['event_type']);
        $this->assertSame('Crown Qualifications', $this->occRow($occ)['event_type']);
        $read = ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']]];
        $this->assertSame('crown_qualifications', $this->json($this->call('GET', "/v2/occurrences/$occ", $read))['data']['event_type']);
        $this->assertSame('crown_qualifications', $this->json($this->call('GET', "/v2/events/$e/occurrences", $read))['data'][0]['event_type']);
        $p = $this->send('PATCH', "/v2/events/$e/occurrences/$occ", $this->kingdomCreator, ['event_type' => 'day_event']);
        $this->assertSame('day_event', $this->json($p)['data']['occurrence']['event_type']);
        $this->assertSame('day_event', $this->json($this->call('GET', "/v2/events/$e/occurrences/$occ", $read))['data']['occurrence']['event_type']);
        $n = $this->send('PATCH', "/v2/events/$e/occurrences/$occ", $this->kingdomCreator, ['event_type' => null]);
        $this->assertNull($this->json($n)['data']['occurrence']['event_type']);
        $this->assertNull($this->json($this->call('GET', "/v2/occurrences/$occ", $read))['data']['event_type']);
    }

    /** A stored legacy type outside the list reads as `other`, never as none; an empty one is none. */
    public function testALegacyStoredEventTypeReadsAsOther(): void
    {
        $e = $this->fxEvent('LegacyType');
        $r = $this->send('POST', "/v2/events/$e/occurrences", $this->kingdomCreator, $this->occBody(['event_type' => 'day_event']));
        $this->assertSame(201, $r->status, (string) $r->body);
        $occ = $this->json($r)['data']['occurrence']['occurrence_id'];
        $read = ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']]];
        $set = $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'event_calendardetail SET event_type = ? WHERE event_calendardetail_id = ?');
        $set->execute(['Feast Day', $occ]);
        $g = $this->call('GET', "/v2/occurrences/$occ", $read);
        $this->assertSame('other', $this->json($g)['data']['event_type'], (string) $g->body);
        $this->assertMatchesSchema($g, 'EventOccurrence');
        $this->assertSame('other', $this->json($this->call('GET', "/v2/events/$e/occurrences", $read))['data'][0]['event_type']);
        $set->execute(['', $occ]);
        $this->assertNull($this->json($this->call('GET', "/v2/occurrences/$occ", $read))['data']['event_type']);
        $this->assertSame(\Ork\Api\V2\Support\EventMapping::eventType(null), null);
        // the bound IN list: unknown and repeated ids are harmless, and only the asked-for rows come back
        $types = (new ApiDataEvents())->occurrence_types([$occ, $occ, 0, -4, 2147000000]);
        $this->assertSame([$occ => null], $types);
    }

    // ---- a legacy event takes no attendance credit through ANY route -------------------------

    /** @return array{0:int,1:int} a legacy player-owned event and its occurrence yesterday (database clock) */
    private function legacyWithOccurrence(): array
    {
        $e = $this->legacyEvent($this->w->stranger);
        return [$e, $this->w->occurrence($e, $this->dbDate(-1) . ' 10:00:00', $this->dbDate(-1) . ' 14:00:00')];
    }

    private function attendanceRows(int $occ): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "attendance WHERE event_calendardetail_id = $occ")->fetchColumn();
    }

    private function assertLegacyRefusal(\Ork\Api\Kernel\Response $r): void
    {
        $this->assertProblem($r, 409, 'conflict');
        $this->assertStringContainsString('website', (string) $this->json($r)['detail']);
    }

    public function testALegacyEventTakesNoAttendanceThroughPostAttendance(): void
    {
        [$e, $o] = $this->legacyWithOccurrence();
        $att = ['key_type' => 'secret', 'scopes' => ['attendance:write']];
        $r = $this->send('POST', '/v2/attendance', $this->w->stranger, ['occurrence_id' => $o, 'player_id' => $this->kingdomCreator, 'class_id' => 1, 'credits' => 99.99], $att, $this->idem());
        $this->assertLegacyRefusal($r);
        $this->assertSame(0, $this->attendanceRows($o));
    }

    public function testALegacyEventTakesNoAttendanceLink(): void
    {
        [$e, $o] = $this->legacyWithOccurrence();
        $att = ['key_type' => 'secret', 'scopes' => ['attendance:write']];
        $links = fn (): int => (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "attendance_link WHERE event_id = $e")->fetchColumn();
        $r = $this->send('POST', '/v2/attendance-links', $this->w->stranger, ['event_id' => $e, 'occurrence_id' => $o, 'credits' => 10], $att, $this->idem());
        $this->assertLegacyRefusal($r);
        $this->assertSame(0, $links());
    }

    public function testASignInWithAnOldLinkToALegacyEventIsRefused(): void
    {
        [$e, $o] = $this->legacyWithOccurrence();
        // a link made before the lockdown, inserted directly
        $token = bin2hex(random_bytes(24));
        $this->fx->insert('attendance_link', ['token' => $token, 'event_id' => $e, 'event_calendardetail_id' => $o, 'by_whom_id' => $this->w->stranger, 'credits' => 10, 'expires_at' => gmdate('Y-m-d H:i:s', time() + 7200), 'created_at' => gmdate('Y-m-d H:i:s')]);
        $att = ['key_type' => 'secret', 'scopes' => ['attendance:write']];
        $r = $this->send('POST', "/v2/attendance-links/by-token/$token/sign-ins", $this->kingdomCreator, ['class_id' => 1], $att);
        $this->assertLegacyRefusal($r);
        $this->assertSame(0, $this->attendanceRows($o));
    }

    public function testALegacyEventTakesNoReconciliation(): void
    {
        [$e, $o] = $this->legacyWithOccurrence();
        $att = ['key_type' => 'secret', 'scopes' => ['attendance:write']];
        $r = $this->send('POST', "/v2/events/$e/occurrences/$o/attendance/reconciliations", $this->w->stranger, null, $att, $this->idem());
        $this->assertLegacyRefusal($r);
        $this->assertSame(1, $this->occCount($e), 'no occurrence was created');
    }

    /** Wave 3B re-review R-2: an existing sign-in at a legacy event cannot be edited (credits, class or date) through the API. */
    public function testALegacyEventSignInCannotBePatched(): void
    {
        [$e, $o] = $this->legacyWithOccurrence();
        $row = $this->fx->insert('attendance', ['mundane_id' => $this->kingdomCreator, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => $e, 'event_calendardetail_id' => $o, 'class_id' => 1, 'credits' => 1, 'date' => $this->dbDate(-1)]);
        $att = ['key_type' => 'secret', 'scopes' => ['attendance:write']];
        $r = $this->send('PATCH', "/v2/attendance/$row", $this->w->stranger, ['credits' => 99.99], $att);
        $this->assertLegacyRefusal($r);
        $credits = (float) $this->pdo->query('SELECT credits FROM ' . DB_PREFIX . "attendance WHERE attendance_id = $row")->fetchColumn();
        $this->assertEqualsWithDelta(1.0, $credits, 0.001, 'the stored credits are unchanged');
    }

    /** Review nit: deleting an event audits each grant it removes, like RemoveAuthorization. */
    public function testDeleteAuditsEachRemovedGrant(): void
    {
        $e = $this->fxEvent('GrantAudit');
        $holder = $this->fx->player(['kingdom_id' => $this->w->farKingdom, 'park_id' => $this->w->farPark]);
        $auth = $this->fx->insert('authorization', ['mundane_id' => $holder, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => $e, 'unit_id' => 0, 'role' => 'edit']);
        $this->assertSame(204, $this->send('DELETE', "/v2/events/$e", $this->kingdomCreator)->status);
        $st = $this->pdo->prepare('SELECT by_whom_id, entity, entity_id FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Authorization::RemoveAuthorization' AND entity_id = ? ORDER BY danger_audit_id DESC LIMIT 1");
        $st->execute([$holder]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row, 'an audit row names the grantee');
        $this->assertSame([$this->kingdomCreator, 'Player'], [(int) $row['by_whom_id'], $row['entity']]);
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Authorization::RemoveAuthorization' AND entity_id = $holder");
    }
}
