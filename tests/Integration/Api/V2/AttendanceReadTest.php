<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/EventsReadFixture.php';

/**
 * R-10 (attendance reads). Run `php tools/api-spec/build.php` first: assertBoundary reads the built spec.
 *
 * World: EventsReadFixture (park $w->park of kingdom $w->kingdom, a published event, a draft event with one occurrence)
 * plus attendance rows seeded here. Dates sit in 2026 and carry the per-run tag in the persona, so rows are only ours.
 */
final class AttendanceReadTest extends ApiTestCase
{
    private const READ_KEY = ['key_type' => 'secret', 'scopes' => ['attendance:read']];
    private const PUBLIC_KEY = ['key_type' => 'secret', 'scopes' => ['players:read']];
    private const D1 = '2026-11-21';
    private const D0 = '2026-11-14';
    private const D2 = '2026-12-05';

    private ApiFactsFixture $fx;
    private EventsReadFixture $w;
    /** attendance ids by label */
    private array $att = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $w = $this->w = new EventsReadFixture($this->fx, $this->pdo);
        // Home parks: creator, eventOfficer and scheduleStaff are at $w->park; the stranger has no home; admin and farOfficer are at the far park.
        $this->att['stranger'] = $this->attend($w->stranger, self::D1, $w->park, $w->kingdom, ['class_id' => 6, 'flavor' => 'Berserker', 'note' => 'late arrival', 'by_whom_id' => $w->eventOfficer]);
        $this->att['creator'] = $this->attend($w->creator, self::D1, $w->park, $w->kingdom, ['class_id' => 2, 'credits' => 2]);
        $this->att['far'] = $this->attend($w->farOfficer, self::D1, $w->farPark, $w->farKingdom, ['class_id' => 3]); // another park: never listed
        $this->att['draft'] = $this->attend($w->eventOfficer, self::D1, $w->park, $w->kingdom, ['class_id' => 4, 'event_id' => $w->draft, 'event_calendardetail_id' => $w->draftOcc]);
        $this->att['prev'] = $this->attend($w->creator, self::D0, $w->park, $w->kingdom, ['class_id' => 2]);
        $this->att['next'] = $this->attend($w->creator, self::D2, $w->park, $w->kingdom, ['class_id' => 2]);
        $this->att['online'] = $this->attend($w->eventOfficer, self::D0, $w->park, $w->kingdom, ['class_id' => 4, 'online' => 1]);
        $this->att['evt'] = $this->attend($w->stranger, '2026-12-12', $w->park, $w->kingdom, ['class_id' => 5, 'event_id' => $w->published, 'event_calendardetail_id' => $w->publishedOcc]);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx, $this->w);
        }
        parent::tearDown();
    }

    private function attend(int $player, string $date, int $park, int $kingdom, array $extra = []): int
    {
        return $this->fx->insert('attendance', $extra + [
            'mundane_id' => $player, 'class_id' => 1, 'date' => $date, 'date_year' => (int) substr($date, 0, 4), 'date_month' => (int) substr($date, 5, 2),
            'date_week3' => 1, 'date_week6' => 1, 'park_id' => $park, 'kingdom_id' => $kingdom, 'event_id' => 0, 'event_calendardetail_id' => 0,
            'credits' => 1, 'persona' => '', 'flavor' => '', 'note' => '', 'by_whom_id' => 0, 'online' => 0, 'entered_at' => '2026-11-21 20:00:00',
        ]);
    }

    private function get(string $path, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', $path, $opts);
    }

    // ---- R-10.1: park attendance ------------------------------------------------------------------------------------

    public function testBoundaryCasesParkRoutes(): void
    {
        $p = ['park_id' => $this->w->park];
        $this->assertBoundary('listParkAttendance', $p, null, ['date' => self::D1]);
        $this->assertBoundary('getParkAttendanceDates', $p);
        $this->assertBoundary('getParkAttendanceAdjacentDates', $p, null, ['date' => self::D1]);
        $this->assertBoundary('listParkRecentAttendees', $p);
        $this->assertBoundary('getParkFieldCount', $p);
    }

    public function testParkAttendanceListsTheDayWithoutOfficerFieldsForAStranger(): void
    {
        $w = $this->w;
        $r = $this->get("/v2/parks/{$w->park}/attendance", ['key' => self::READ_KEY, 'actor' => $w->farOfficer, 'query' => ['date' => self::D1]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AttendanceEntry');
        $b = $this->json($r);
        // The far park's row is not ours; the draft's sign-in is listed (it is park attendance) but its event is not named.
        $this->assertEqualsCanonicalizing([$this->att['stranger'], $this->att['creator'], $this->att['draft']], array_column($b['data'], 'attendance_id'));
        $this->assertSame(3, $b['meta']['count']);
        $by = array_column($b['data'], null, 'attendance_id');
        $s = $by[$this->att['stranger']];
        $this->assertSame($w->stranger, $s['player_id']);
        $this->assertSame(6, $s['class_id']);
        $this->assertSame('Berserker', $s['flavor']);
        $this->assertSame($w->park, $s['park_id']);
        $this->assertSame($w->kingdom, $s['kingdom_id']);
        $this->assertArrayNotHasKey('note', $s);
        $this->assertArrayNotHasKey('entered_by', $s);
        $this->assertSame(2.0, (float) $by[$this->att['creator']]['credits']);
        $d = $by[$this->att['draft']];
        $this->assertNull($d['event_id']);
        $this->assertNull($d['event_name']);
        $this->assertNull($d['occurrence_id']);
        $this->assertStringNotContainsString('Secret Draft', (string) $r->body);
        // Leak canary: personas only.
        foreach ($w->usernames as $u) {
            $this->assertStringNotContainsString($u, (string) $r->body);
        }
        $this->assertStringNotContainsString('Realsurname', (string) $r->body);
        $this->assertStringNotContainsString('evr@example.org', (string) $r->body);
        // No SQL or domain detail anywhere in a success body (AttendanceForDate echoes its SQL in Status.Detail).
        $this->assertDoesNotMatchRegularExpression('/select\s|ork_attendance|from\s+ork_/i', (string) $r->body);
    }

    public function testParkAttendanceOfficerFieldsAndDraftEventForItsCreator(): void
    {
        $w = $this->w;
        $r = $this->get("/v2/parks/{$w->park}/attendance", ['key' => self::READ_KEY, 'actor' => $w->admin, 'query' => ['date' => self::D1]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $by = array_column($this->json($r)['data'], null, 'attendance_id');
        // The admin key lacks admin:read (G-17), so the admin is an officer: sees the note, and the draft.
        $this->assertSame('late arrival', $by[$this->att['stranger']]['note']);
        $this->assertSame($w->eventOfficer, $by[$this->att['stranger']]['entered_by_id']);
        $this->assertSame($w->draft, $by[$this->att['draft']]['event_id']);
        $this->assertSame($w->draftOcc, $by[$this->att['draft']]['occurrence_id']);
        // The draft's creator sees the draft event too, but is no officer over the players: no note.
        $c = $this->get("/v2/parks/{$w->park}/attendance", ['key' => self::READ_KEY, 'actor' => $w->creator, 'query' => ['date' => self::D1]]);
        $cby = array_column($this->json($c)['data'], null, 'attendance_id');
        $this->assertSame($w->draft, $cby[$this->att['draft']]['event_id']);
        $this->assertArrayNotHasKey('note', $cby[$this->att['stranger']]);
    }

    public function testParkAttendanceEmptyDateUnknownParkAndBadDate(): void
    {
        $w = $this->w;
        $e = $this->get("/v2/parks/{$w->park}/attendance", ['key' => self::READ_KEY, 'query' => ['date' => '2026-01-01']]);
        $this->assertSame(200, $e->status, (string) $e->body);
        $this->assertSame([], $this->json($e)['data']);
        $this->assertSame(0, $this->json($e)['meta']['count']);
        $this->assertProblem($this->get('/v2/parks/2147000000/attendance', ['key' => self::READ_KEY, 'query' => ['date' => self::D1]]), 404, 'not_found');
        foreach (['not-a-date', '2026-13-45', ''] as $bad) {
            $r = $this->get("/v2/parks/{$w->park}/attendance", ['key' => self::READ_KEY, 'query' => ['date' => $bad]]);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains('query.date', array_column($this->json($r)['errors'] ?? [], 'field'));
        }
        $this->assertProblem($this->get("/v2/parks/{$w->park}/attendance", ['key' => self::READ_KEY]), 422, 'validation_failed');
    }

    public function testParkAttendanceReadPurity(): void
    {
        $count = fn (): int => (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'attendance WHERE park_id = ' . $this->w->park)->fetchColumn();
        $before = $count();
        $this->get("/v2/parks/{$this->w->park}/attendance", ['key' => self::READ_KEY, 'query' => ['date' => self::D1]]);
        $this->assertSame($before, $count());
    }

    public function testDatesAndAdjacentDates(): void
    {
        $w = $this->w;
        $r = $this->get("/v2/parks/{$w->park}/attendance/dates");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AttendanceDates');
        $this->assertSame(['2026-12-12', self::D2, self::D1, self::D0], $this->json($r)['data']['dates']);
        $this->assertStringContainsString('public', $this->header($r, 'Cache-Control'));
        $this->assertSame(304, $this->get("/v2/parks/{$w->park}/attendance/dates", ['headers' => ['If-None-Match' => $this->header($r, 'ETag')]])->status);

        $a = $this->get("/v2/parks/{$w->park}/attendance/adjacent-dates", ['query' => ['date' => self::D1]]);
        $this->assertSame(200, $a->status, (string) $a->body);
        $this->assertMatchesSchema($a, 'AttendanceAdjacentDates');
        $this->assertSame(['previous' => self::D0, 'next' => self::D2], $this->json($a)['data']);
        $edge = $this->json($this->get("/v2/parks/{$w->park}/attendance/adjacent-dates", ['query' => ['date' => '2026-12-12']]))['data'];
        $this->assertSame(['previous' => self::D2, 'next' => null], $edge);
        $this->assertProblem($this->get("/v2/parks/{$w->park}/attendance/adjacent-dates", ['query' => ['date' => 'nope']]), 422, 'validation_failed');
        $this->assertProblem($this->get('/v2/parks/2147000000/attendance/dates'), 404, 'not_found');
        $this->assertProblem($this->get('/v2/parks/2147000000/attendance/adjacent-dates', ['query' => ['date' => self::D1]]), 404, 'not_found');
        // A park with no attendance: an empty list, not an error.
        $empty = $this->fx->insert('park', ['kingdom_id' => $w->kingdom, 'name' => "{$w->tag}Empty", 'abbreviation' => 'EE', 'active' => 'Active']);
        $this->assertSame([], $this->json($this->get("/v2/parks/$empty/attendance/dates"))['data']['dates']);
    }

    public function testRecentAttendeesAndFieldCount(): void
    {
        $w = $this->w;
        $today = date('Y-m-d');
        $this->attend($w->scheduleStaff, $today, $w->park, $w->kingdom, ['class_id' => 4]);
        $this->attend($w->scheduleStaff, $today, $w->park, $w->kingdom, ['class_id' => 5, 'note' => 'x']); // same player twice: counted once
        $this->attend($w->creator, $today, $w->park, $w->kingdom, ['class_id' => 2, 'online' => 1]); // online: not in the field count
        $this->attend($w->stranger, date('Y-m-d', strtotime('-10 days')), $w->park, $w->kingdom, ['class_id' => 6]);
        $this->attend($w->farOfficer, $today, $w->farPark, $w->farKingdom);

        $f = $this->get("/v2/parks/{$w->park}/attendance/field-count");
        $this->assertSame(200, $f->status, (string) $f->body);
        $this->assertMatchesSchema($f, 'ParkFieldCount');
        $this->assertSame(1, $this->json($f)['data']['count']);
        $this->assertStringContainsString('max-age=60', $this->header($f, 'Cache-Control'));

        $r = $this->get("/v2/parks/{$w->park}/attendance/recent-attendees", ['key' => self::READ_KEY]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'AttendanceRecentAttendee');
        $b = $this->json($r);
        // Only attendance in the last 90 days: the 2026-11/12 rows may be older than that today, so assert on the rows seeded now.
        $by = array_column($b['data'], null, 'player_id');
        $this->assertSame(5, $by[$w->scheduleStaff]['last_class_id']); // the later row of the same day
        $this->assertSame($today, $by[$w->scheduleStaff]['last_sign_in']);
        $this->assertSame(5, $by[$w->stranger]['last_class_id']); // the 2026-12-12 event row is the latest
        $this->assertArrayNotHasKey($w->farOfficer, $by);
        $this->assertSame(count($b['data']), $b['meta']['count']);
        foreach ($w->usernames as $u) {
            $this->assertStringNotContainsString($u, (string) $r->body);
        }
        $this->assertProblem($this->get('/v2/parks/2147000000/attendance/recent-attendees', ['key' => self::READ_KEY]), 404, 'not_found');
        $this->assertProblem($this->get('/v2/parks/2147000000/attendance/field-count'), 404, 'not_found');
    }
}
