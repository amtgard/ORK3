<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/EventsReadFixture.php';

/**
 * R-05.3: GET …/occurrences/{occurrence_id}/schedule, …/schedule/copy-sources, …/staff, /events/{event_id}/embed and
 * /events/copy-sources. Run `php tools/api-spec/build.php` first. The draft fixture (P2-28d) is EventsReadFixture::$draft.
 */
final class EventScheduleTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['players:read']];
    private const WRITE_KEY = ['key_type' => 'secret', 'scopes' => ['events:write']];

    private ApiFactsFixture $fx;
    private EventsReadFixture $w;
    private int $parkCreator;   // create authority over the park
    private int $oldEvent;      // past published park event with a schedule
    private int $oldOcc;
    private int $oldDraft;      // past draft park event with a schedule
    private int $oldKingdomEvent;
    private int $secondOcc;     // a second occurrence of the published event, with a schedule

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $w = $this->w = new EventsReadFixture($this->fx, $this->pdo);
        $this->parkCreator = $this->fx->player(['persona' => "{$w->tag} ParkCreator", 'kingdom_id' => $w->kingdom, 'park_id' => $w->park]);
        $this->fx->insert('authorization', ['mundane_id' => $this->parkCreator, 'park_id' => $w->park, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'create']);

        $this->oldEvent = $w->event("{$w->tag} Old Melee", $w->kingdom, $w->park, $w->creator, 'published');
        $this->oldOcc = $w->occurrence($this->oldEvent, '2025-06-01 10:00:00', '2025-06-01 18:00:00');
        $w->scheduleItem($this->oldOcc, 'Old court');
        $this->oldDraft = $w->event("{$w->tag} Old Draft", $w->kingdom, $w->park, $w->creator, 'draft');
        $w->scheduleItem($w->occurrence($this->oldDraft, '2025-07-01 10:00:00', '2025-07-01 18:00:00'), 'Old secret');
        $this->oldKingdomEvent = $w->event("{$w->tag} Old Crown", $w->kingdom, 0, $w->creator, 'published');
        $w->occurrence($this->oldKingdomEvent, '2025-05-01 10:00:00', '2025-05-01 18:00:00');
        $this->secondOcc = $w->occurrence($w->published, '2025-12-13 10:00:00', '2025-12-13 18:00:00');
        $w->scheduleItem($this->secondOcc, 'Last year court');
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx, $this->w);
        }
        parent::tearDown();
    }

    /** The fixture's published occurrence has a fixed date; tests about "upcoming" move it ahead of today. */
    private function makePublishedUpcoming(): void
    {
        $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE), DB_USERNAME, DB_PASSWORD, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $day = date('Y-m-d', strtotime('+30 days'));
        $pdo->prepare('UPDATE ' . DB_PREFIX . 'event_calendardetail SET event_start = ?, event_end = ? WHERE event_calendardetail_id = ?')
            ->execute(["$day 10:00:00", "$day 18:00:00", $this->w->publishedOcc]);
    }

    private function path(int $event, int $occ, string $tail): string
    {
        return "/v2/events/$event/occurrences/$occ/$tail";
    }

    public function testBoundaryCases(): void
    {
        $w = $this->w;
        $this->assertBoundary('listEventOccurrenceSchedule', ['event_id' => $w->published, 'occurrence_id' => $w->publishedOcc]);
        $this->assertBoundary('listEventOccurrenceScheduleCopySources', ['event_id' => $w->published, 'occurrence_id' => $w->publishedOcc]);
        $this->assertBoundary('listEventOccurrenceStaff', ['event_id' => $w->published, 'occurrence_id' => $w->publishedOcc]);
        $this->assertBoundary('getEventEmbed', ['event_id' => $w->published]);
        // listEventsCopySources: scope_type and scope_id are required and query validation runs before the policy.
        $q = ['scope_type' => 'park', 'scope_id' => $w->park];
        $this->assertProblem($this->call('GET', '/v2/events/copy-sources', ['query' => $q]), 401, 'key_required');
        $this->assertProblem($this->call('GET', '/v2/events/copy-sources', ['key' => self::KEY, 'query' => $q]), 403, 'insufficient_scope');
        $this->assertProblem($this->call('GET', '/v2/events/copy-sources', ['key' => self::WRITE_KEY, 'query' => $q]), 401, 'actor_required');
        $this->assertProblem($this->call('GET', '/v2/events/copy-sources', ['key' => self::WRITE_KEY, 'query' => $q + ['key' => 'ork_sk_in_the_url']]), 400, 'credentials_in_query');
    }

    // ---- schedule --------------------------------------------------------------------------------------------------

    public function testScheduleOfAPublishedOccurrence(): void
    {
        $r = $this->call('GET', $this->path($this->w->published, $this->w->publishedOcc, 'schedule'));
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'EventScheduleItem');
        $d = $this->json($r);
        $this->assertSame([$this->w->publishedItem], array_column($d['data'], 'schedule_item_id'));
        $this->assertSame(1, $d['meta']['count']);
        $this->assertMatchesRegularExpression('/^"\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}"$/', $d['data'][0]['etag']);
        $this->assertSame('2026-12-12T11:00:00', $d['data'][0]['end']);
    }

    public function testScheduleDraftRuleAndChildId(): void
    {
        $w = $this->w;
        $this->assertProblem($this->call('GET', $this->path($w->kingdomEvent, $w->publishedOcc, 'schedule')), 404, 'not_found');
        $path = $this->path($w->draft, $w->draftOcc, 'schedule');
        $this->assertProblem($this->call('GET', $path), 404, 'not_found');
        $this->assertProblem($this->call('GET', $path, ['key' => self::KEY, 'actor' => $w->stranger]), 404, 'not_found');
        $r = $this->call('GET', $path, ['key' => self::KEY, 'actor' => $w->scheduleStaff]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([$w->draftItem], array_column($this->json($r)['data'], 'schedule_item_id'));
    }

    // ---- schedule copy sources -------------------------------------------------------------------------------------

    public function testScheduleCopySources(): void
    {
        $w = $this->w;
        $path = $this->path($w->published, $w->publishedOcc, 'schedule/copy-sources');
        $r = $this->call('GET', $path, ['key' => self::WRITE_KEY, 'actor' => $w->eventOfficer]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'EventScheduleCopySource');
        $d = $this->json($r)['data'];
        $this->assertSame($this->secondOcc, $d[0]['occurrence_id']);
        $this->assertTrue($d[0]['same_event']);
        $this->assertSame('2025-12-13', $d[0]['start_date']);
        $this->assertContains($this->oldOcc, array_column($d, 'occurrence_id'));
        $this->assertNotContains($this->oldDraft, array_column($d, 'event_id')); // drafts are never offered

        $this->assertProblem($this->call('GET', $path, ['key' => self::WRITE_KEY, 'actor' => $w->stranger]), 403, 'forbidden');
        $this->assertProblem($this->call('GET', $this->path($w->kingdomEvent, $w->publishedOcc, 'schedule/copy-sources'), ['key' => self::WRITE_KEY, 'actor' => $w->eventOfficer]), 404, 'not_found');
        // The schedule-flag staff of the draft's occurrence may.
        $this->assertSame(200, $this->call('GET', $this->path($w->draft, $w->draftOcc, 'schedule/copy-sources'), ['key' => self::WRITE_KEY, 'actor' => $w->scheduleStaff])->status);
    }

    // ---- staff -----------------------------------------------------------------------------------------------------

    public function testStaffTiers(): void
    {
        $w = $this->w;
        $path = $this->path($w->published, $w->publishedOcc, 'staff');
        $anon = $this->call('GET', $path);
        $this->assertSame(200, $anon->status, (string) $anon->body);
        $this->assertMatchesSchema($anon, 'EventStaffMember');
        $s = $this->json($anon)['data'][0];
        $this->assertSame($w->publishedStaff, $s['staff_id']);
        $this->assertArrayNotHasKey('can_manage', $s);
        foreach ($w->usernames as $u) {
            $this->assertStringNotContainsString($u, (string) $anon->body);
        }
        $this->assertStringNotContainsString('Realsurname', (string) $anon->body);

        $this->assertArrayNotHasKey('can_manage', $this->json($this->call('GET', $path, ['key' => self::KEY, 'actor' => $w->farOfficer]))['data'][0]);
        $o = $this->json($this->call('GET', $path, ['key' => self::KEY, 'actor' => $w->eventOfficer]))['data'][0];
        $this->assertTrue($o['can_manage']);
        $this->assertFalse($o['can_schedule']);
    }

    public function testStaffDraftRuleAndChildId(): void
    {
        $w = $this->w;
        $path = $this->path($w->draft, $w->draftOcc, 'staff');
        $this->assertProblem($this->call('GET', $path), 404, 'not_found');
        $this->assertProblem($this->call('GET', $path, ['key' => self::KEY, 'actor' => $w->stranger]), 404, 'not_found');
        $r = $this->call('GET', $path, ['key' => self::KEY, 'actor' => $w->creator]);
        $this->assertSame([$w->draftStaff], array_column($this->json($r)['data'], 'staff_id'));
        $this->assertProblem($this->call('GET', $this->path($w->published, $w->draftOcc, 'staff'), ['key' => self::KEY, 'actor' => $w->creator]), 404, 'not_found');
    }

    // ---- embed -----------------------------------------------------------------------------------------------------

    public function testEmbed(): void
    {
        $w = $this->w;
        $this->makePublishedUpcoming();
        $r = $this->call('GET', "/v2/events/{$w->published}/embed", ['headers' => ['Origin' => 'https://someone-elses-site.example']]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'EventEmbed');
        $d = $this->json($r)['data'];
        $this->assertSame($w->publishedOcc, $d['occurrence_id']);
        $this->assertSame(['Opening court'], array_column($d['schedule'], 'title'));
        $this->assertSame('public, max-age=300', $this->header($r, 'Cache-Control'));
        $this->assertSame('*', $this->header($r, 'Access-Control-Allow-Origin'));

        // A draft is 404 for everyone, its creator included (published schedules only); unknown is 404.
        $this->assertProblem($this->call('GET', "/v2/events/{$w->draft}/embed", ['key' => self::KEY, 'actor' => $w->creator]), 404, 'not_found');
        $this->assertProblem($this->call('GET', "/v2/events/{$this->oldEvent}/embed"), 404, 'not_found'); // no occurrence from 7 days ago on
        $this->assertProblem($this->call('GET', '/v2/events/2147000000/embed'), 404, 'not_found');
    }

    // ---- /events/copy-sources --------------------------------------------------------------------------------------

    public function testEventCopySources(): void
    {
        $w = $this->w;
        $this->makePublishedUpcoming();
        $opts = ['key' => self::WRITE_KEY, 'actor' => $this->parkCreator];
        $r = $this->call('GET', '/v2/events/copy-sources', $opts + ['query' => ['scope_type' => 'park', 'scope_id' => $w->park]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'EventCopySource');
        $ids = array_column($this->json($r)['data'], 'event_id');
        $this->assertSame([$w->published, $this->oldEvent], $ids); // latest past occurrence first; the draft never
        $this->assertSame('2025-12-13T10:00:00', $this->json($r)['data'][0]['last_start']);

        $q = $this->json($this->call('GET', '/v2/events/copy-sources', $opts + ['query' => ['scope_type' => 'park', 'scope_id' => $w->park, 'q' => 'old_%']]));
        $this->assertSame([], $q['data']); // wildcards are literal
        $q = $this->json($this->call('GET', '/v2/events/copy-sources', $opts + ['query' => ['scope_type' => 'park', 'scope_id' => $w->park, 'q' => 'Old Mel']]));
        $this->assertSame([$this->oldEvent], array_column($q['data'], 'event_id'));

        $k = $this->json($this->call('GET', '/v2/events/copy-sources', ['key' => self::WRITE_KEY, 'actor' => $w->admin, 'query' => ['scope_type' => 'kingdom', 'scope_id' => $w->kingdom]]));
        $this->assertSame([$this->oldKingdomEvent], array_column($k['data'], 'event_id'));

        $this->assertProblem($this->call('GET', '/v2/events/copy-sources', ['key' => self::WRITE_KEY, 'actor' => $w->stranger, 'query' => ['scope_type' => 'park', 'scope_id' => $w->park]]), 403, 'forbidden');
        $this->assertProblem($this->call('GET', '/v2/events/copy-sources', $opts + ['query' => ['scope_type' => 'unit', 'scope_id' => 1]]), 422, 'validation_failed');
    }
}
