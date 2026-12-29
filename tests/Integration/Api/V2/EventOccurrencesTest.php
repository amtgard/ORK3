<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/EventsReadFixture.php';

/**
 * Occurrences (GET /events/{event_id}/occurrences, /occurrences/{occurrence_id},
 * /events/{event_id}/occurrences/{occurrence_id}), /occurrences/rsvp-counts and /events/nearby.
 * Run `php tools/api-spec/build.php` first. The draft fixture is EventsReadFixture::$draft.
 */
final class EventOccurrencesTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['players:read']];
    private const ACCOUNT_KEY = ['key_type' => 'secret', 'scopes' => ['account']];

    private ApiFactsFixture $fx;
    private EventsReadFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->w = new EventsReadFixture($this->fx, $this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx, $this->w);
        }
        parent::tearDown();
    }

    private function rsvp(int $occ, int $player, string $status): void
    {
        $this->fx->insert('event_rsvp', ['event_calendardetail_id' => $occ, 'mundane_id' => $player, 'status' => $status]);
    }

    public function testBoundaryCases(): void
    {
        $this->assertBoundary('listEventOccurrences', ['event_id' => $this->w->published]);
        $this->assertBoundary('getOccurrence', ['occurrence_id' => $this->w->publishedOcc]);
        $this->assertBoundary('getEventOccurrence', ['event_id' => $this->w->published, 'occurrence_id' => $this->w->publishedOcc]);
        $this->assertBoundary('listOccurrencesRsvpCounts', []);
        // listEventsNearby: lat and lng are required, and query validation runs before the policy, so the generic
        // cases are written out here with a valid query (assertBoundary sends none).
        $q = ['lat' => 30.27, 'lng' => -97.74];
        $this->assertProblem($this->call('GET', '/v2/events/nearby', ['query' => $q]), 401, 'key_required');
        $this->assertProblem($this->call('GET', '/v2/events/nearby', ['key' => self::KEY, 'query' => $q]), 403, 'insufficient_scope');
        $this->assertProblem($this->call('GET', '/v2/events/nearby', ['key' => self::ACCOUNT_KEY, 'query' => $q]), 401, 'actor_required');
        $this->assertProblem($this->call('GET', '/v2/events/nearby', ['key' => self::ACCOUNT_KEY, 'query' => $q + ['key' => 'ork_sk_in_the_url']]), 400, 'credentials_in_query');
    }

    // ---- GET /events/{event_id}/occurrences ------------------------------------------------------------------------

    public function testListOccurrencesOfAPublishedEvent(): void
    {
        $second = $this->w->occurrence($this->w->published, '2027-03-01 09:00:00', '2027-03-01 17:00:00');
        $r = $this->call('GET', "/v2/events/{$this->w->published}/occurrences");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'EventOccurrence');
        $body = $this->json($r);
        $this->assertSame([$second, $this->w->publishedOcc], array_column($body['data'], 'occurrence_id')); // latest start first
        $this->assertSame(2, $body['meta']['count']);
        $o = $body['data'][1];
        $this->assertSame('2026-12-12T10:00:00', $o['start']); // wall clock, unconverted
        $this->assertSame('2026-12-12T18:00:00', $o['end']);
        $this->assertSame('Austin', $o['city']);
        $this->assertTrue($o['current']);
        $this->assertSame(5.0, (float) $o['price']);
    }

    public function testOccurrenceListCacheHeaders(): void
    {
        $path = "/v2/events/{$this->w->published}/occurrences";
        $anon = $this->call('GET', $path);
        $this->assertSame('public, max-age=60', $this->header($anon, 'Cache-Control'));
        $this->assertSame('public, max-age=60', $this->header($this->call('GET', $path, ['key' => self::KEY]), 'Cache-Control'));
        $this->assertSame('private, no-store', $this->header($this->call('GET', $path, ['key' => self::KEY, 'actor' => $this->w->stranger]), 'Cache-Control'));
        $etag = $this->header($anon, 'ETag');
        $this->assertSame(304, $this->call('GET', $path, ['headers' => ['If-None-Match' => $etag]])->status);
        $this->assertSame(304, $this->call('GET', $path, ['key' => self::KEY, 'actor' => $this->w->stranger, 'headers' => ['If-None-Match' => $etag]])->status);
    }

    public function testDraftOccurrencesAre404ForStrangersAndVisibleToTheCreator(): void
    {
        $path = "/v2/events/{$this->w->draft}/occurrences";
        $this->assertProblem($this->call('GET', $path), 404, 'not_found');
        $this->assertProblem($this->call('GET', $path, ['key' => self::KEY, 'actor' => $this->w->stranger]), 404, 'not_found');
        $r = $this->call('GET', $path, ['key' => self::KEY, 'actor' => $this->w->creator]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([$this->w->draftOcc], array_column($this->json($r)['data'], 'occurrence_id'));
        $this->assertSame('private, no-store', $this->header($r, 'Cache-Control'));
    }

    public function testAnEventWithoutOccurrencesIsAnEmptyListAndUnknownIs404(): void
    {
        $bare = $this->w->event($this->w->tag . ' Bare', $this->w->kingdom, 0, $this->w->creator, 'published');
        $r = $this->call('GET', "/v2/events/$bare/occurrences");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([], $this->json($r)['data']);
        $this->assertSame(0, $this->json($r)['meta']['count']);
        $this->assertProblem($this->call('GET', '/v2/events/2147000000/occurrences'), 404, 'not_found');
    }

    public function testAZeroDateIsNull(): void
    {
        $this->pdo->exec("SET SESSION sql_mode = REPLACE(REPLACE(@@sql_mode, 'NO_ZERO_DATE', ''), 'NO_ZERO_IN_DATE', '')");
        $occ = $this->w->occurrence($this->w->kingdomEvent, '2027-02-01 10:00:00', '0000-00-00 00:00:00');
        $r = $this->call('GET', "/v2/occurrences/$occ");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'EventOccurrence');
        $this->assertNull($this->json($r)['data']['end']);
    }

    // ---- GET /occurrences/{occurrence_id} --------------------------------------------------------------------------

    public function testGetOccurrenceById(): void
    {
        $r = $this->call('GET', "/v2/occurrences/{$this->w->publishedOcc}");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'EventOccurrence');
        $this->assertSame($this->w->published, $this->json($r)['data']['event_id']);
        $this->assertProblem($this->call('GET', '/v2/occurrences/2147000000'), 404, 'not_found');
    }

    public function testDraftOccurrenceByIdFollowsTheRule(): void
    {
        $path = "/v2/occurrences/{$this->w->draftOcc}";
        $this->assertProblem($this->call('GET', $path), 404, 'not_found');
        $this->assertProblem($this->call('GET', $path, ['key' => self::KEY, 'actor' => $this->w->farOfficer]), 404, 'not_found');
        foreach ([$this->w->creator, $this->w->scheduleStaff, $this->w->eventOfficer, $this->w->admin] as $actor) {
            $this->assertSame(200, $this->call('GET', $path, ['key' => self::KEY, 'actor' => $actor])->status, "actor $actor");
        }
    }

    // ---- GET /events/{event_id}/occurrences/{occurrence_id} --------------------------------------------------------

    public function testOccurrenceBundleAnonymously(): void
    {
        $r = $this->call('GET', "/v2/events/{$this->w->published}/occurrences/{$this->w->publishedOcc}");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'EventOccurrenceDetail');
        $d = $this->json($r)['data'];
        $this->assertSame($this->w->published, $d['event']['event_id']);
        $this->assertSame($this->w->publishedOcc, $d['occurrence']['occurrence_id']);
        $this->assertSame(1, $d['occurrence_count']);
        $this->assertSame($this->w->tag . 'Park', $d['venue_name']);
        $this->assertSame(['Opening court'], array_column($d['schedule'], 'title'));
        $this->assertSame('2026-12-12T10:00:00', $d['schedule'][0]['start']);
        $this->assertNotSame('', $d['schedule'][0]['etag']);
        $staff = $d['staff'][0];
        $this->assertSame(['lead_categories', 'persona', 'player_id', 'role', 'staff_id'], self::sortedKeys($staff));
        $this->assertSame('Autocrat', $staff['role']);
        $this->assertSame($this->w->tag . ' Officer', $staff['persona']);
        // Leak canary: a person nested in a non-player item carries persona only.
        foreach ($this->w->usernames as $u) {
            $this->assertStringNotContainsString($u, (string) $r->body);
        }
        $this->assertStringNotContainsString('Realsurname', (string) $r->body);
    }

    public function testStaffFlagsAreForOfficersOfTheEvent(): void
    {
        $path = "/v2/events/{$this->w->published}/occurrences/{$this->w->publishedOcc}";
        $staff = fn (int $actor) => $this->json($this->call('GET', $path, ['key' => self::KEY, 'actor' => $actor]))['data']['staff'][0];
        $this->assertArrayNotHasKey('can_manage', $staff($this->w->stranger));
        $this->assertArrayNotHasKey('can_manage', $staff($this->w->farOfficer));
        $s = $staff($this->w->eventOfficer);
        $this->assertTrue($s['can_manage']);
        $this->assertFalse($s['can_feast']);
    }

    public function testOccurrenceBundleChildIdAndDraft(): void
    {
        // An occurrence that exists but belongs to another event: 404.
        $this->assertProblem($this->call('GET', "/v2/events/{$this->w->kingdomEvent}/occurrences/{$this->w->publishedOcc}"), 404, 'not_found');
        $this->assertProblem($this->call('GET', "/v2/events/{$this->w->published}/occurrences/2147000000"), 404, 'not_found');
        $path = "/v2/events/{$this->w->draft}/occurrences/{$this->w->draftOcc}";
        $this->assertProblem($this->call('GET', $path), 404, 'not_found');
        $this->assertProblem($this->call('GET', $path, ['key' => self::KEY, 'actor' => $this->w->stranger]), 404, 'not_found');
        foreach ([$this->w->creator, $this->w->scheduleStaff] as $actor) {
            $r = $this->call('GET', $path, ['key' => self::KEY, 'actor' => $actor]);
            $this->assertSame(200, $r->status, "actor $actor: " . $r->body);
            $this->assertSame(['Secret feast'], array_column($this->json($r)['data']['schedule'], 'title'));
        }
    }

    // ---- GET /occurrences/rsvp-counts ------------------------------------------------------------------------------

    public function testRsvpCountsOmitHiddenAndUnknownIds(): void
    {
        $this->rsvp($this->w->publishedOcc, $this->w->stranger, 'going');
        $this->rsvp($this->w->publishedOcc, $this->w->creator, 'going');
        $this->rsvp($this->w->publishedOcc, $this->w->farOfficer, 'interested');
        $this->rsvp($this->w->draftOcc, $this->w->creator, 'going');
        $ids = implode(',', [$this->w->draftOcc, $this->w->publishedOcc, 2147000000, $this->w->farOcc]);

        $r = $this->call('GET', '/v2/occurrences/rsvp-counts', ['query' => ['ids' => $ids]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'EventRsvpCounts');
        $this->assertSame('public, max-age=60', $this->header($r, 'Cache-Control'));
        $this->assertSame([
            ['occurrence_id' => $this->w->publishedOcc, 'going' => 2, 'interested' => 1, 'total' => 3],
            ['occurrence_id' => $this->w->farOcc, 'going' => 0, 'interested' => 0, 'total' => 0],
        ], $this->json($r)['data']);

        $mine = $this->json($this->call('GET', '/v2/occurrences/rsvp-counts', ['key' => self::KEY, 'actor' => $this->w->creator, 'query' => ['ids' => $ids]]));
        $this->assertSame([$this->w->draftOcc, $this->w->publishedOcc, $this->w->farOcc], array_column($mine['data'], 'occurrence_id'));
    }

    public function testRsvpCountsValidation(): void
    {
        $this->assertProblem($this->call('GET', '/v2/occurrences/rsvp-counts'), 422, 'validation_failed');
        $this->assertProblem($this->call('GET', '/v2/occurrences/rsvp-counts', ['query' => ['ids' => 'abc']]), 422, 'validation_failed');
        $this->assertProblem($this->call('GET', '/v2/occurrences/rsvp-counts', ['query' => ['ids' => implode(',', range(1, 101))]]), 422, 'validation_failed');
    }

    // ---- GET /events/nearby ----------------------------------------------------------------------------------------

    public function testNearbyListsPublishedOccurrencesOnly(): void
    {
        // Every EventsReadFixture occurrence sits at one shared point, so other tests' rows there could push this
        // test's past the 100-row limit. Move this fixture's four to a point of their own, in the open ocean, and search there.
        $lat = -50 - random_int(0, 99999) / 10000;
        $lng = -140 - random_int(0, 99999) / 10000;
        $ids = [$this->w->publishedOcc, $this->w->kingdomOcc, $this->w->farOcc, $this->w->draftOcc];
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'event_calendardetail SET latitude = ?, longitude = ? WHERE event_calendardetail_id IN (' . implode(',', array_map('intval', $ids)) . ')')
            ->execute([$lat, $lng]);
        $query = ['lat' => $lat, 'lng' => $lng, 'distance_km' => 5, 'from' => '2026-12-01', 'to' => '2027-01-31', 'limit' => 100];
        foreach ([$this->w->stranger, $this->w->creator] as $actor) {
            $r = $this->call('GET', '/v2/events/nearby', ['key' => self::ACCOUNT_KEY, 'actor' => $actor, 'query' => $query]);
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertMatchesSchema($r, 'EventNearbyOccurrence');
            $mine = array_values(array_intersect(array_column($this->json($r)['data'], 'occurrence_id'), [$this->w->publishedOcc, $this->w->kingdomOcc, $this->w->farOcc, $this->w->draftOcc]));
            sort($mine);
            $expect = [$this->w->publishedOcc, $this->w->kingdomOcc, $this->w->farOcc];
            sort($expect);
            $this->assertSame($expect, $mine, "actor $actor"); // never the draft, even for its creator
            $this->assertStringNotContainsString('Secret Draft', (string) $r->body);
        }
        $row = array_values(array_filter($this->json($r)['data'], fn ($x) => $x['occurrence_id'] === $this->w->publishedOcc))[0];
        $this->assertSame('2026-12-12T10:00:00', $row['start']);
        $this->assertLessThan(1.0, $row['distance_km']);
        foreach (['2026-12-12' => true, '2026-12-11' => false] as $day => $listed) {
            $r = $this->call('GET', '/v2/events/nearby', ['key' => self::ACCOUNT_KEY, 'actor' => $this->w->creator, 'query' => ['from' => '2026-12-01', 'to' => $day] + $query]);
            $this->assertSame($listed, in_array($this->w->publishedOcc, array_column($this->json($r)['data'], 'occurrence_id'), true), "to $day is inclusive");
        }
    }

    public function testNearbyValidation(): void
    {
        $opts = ['key' => self::ACCOUNT_KEY, 'actor' => $this->w->stranger];
        $this->assertProblem($this->call('GET', '/v2/events/nearby', $opts + ['query' => ['lng' => 1]]), 422, 'validation_failed');
        $this->assertProblem($this->call('GET', '/v2/events/nearby', $opts + ['query' => ['lat' => 91, 'lng' => 1]]), 422, 'validation_failed');
        $this->assertProblem($this->call('GET', '/v2/events/nearby', $opts + ['query' => ['lat' => 1, 'lng' => 1, 'distance_km' => 501]]), 422, 'validation_failed');
        $this->assertProblem($this->call('GET', '/v2/events/nearby', $opts + ['query' => ['lat' => 1, 'lng' => 1, 'from' => '2026-01-01', 'to' => '2027-06-01']]), 422, 'validation_failed');
        // Far from anything: status 4 from PlayAmtgard is an empty list.
        $r = $this->call('GET', '/v2/events/nearby', $opts + ['query' => ['lat' => -89, 'lng' => 0, 'distance_km' => 1]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([], $this->json($r)['data']);
    }

    /** Minor: occurrence visibility is the event's, so a staff member of one occurrence sees every occurrence of the draft. */
    public function testOccurrenceVisibilityFollowsTheEvent(): void
    {
        $w = $this->w;
        $second = $w->occurrence($w->draft, '2027-02-20 10:00:00', '2027-02-20 16:00:00'); // the scheduler is not staff here
        $list = array_column($this->json($this->call('GET', "/v2/events/{$w->draft}/occurrences", ['key' => self::KEY, 'actor' => $w->scheduleStaff]))['data'], 'occurrence_id');
        $this->assertContains($second, $list);
        $this->assertSame(200, $this->call('GET', "/v2/occurrences/$second", ['key' => self::KEY, 'actor' => $w->scheduleStaff])->status);
        $this->assertProblem($this->call('GET', "/v2/occurrences/$second", ['key' => self::KEY, 'actor' => $w->stranger]), 404, 'not_found');
    }

    private static function sortedKeys(array $a): array
    {
        $k = array_keys($a);
        sort($k);
        return $k;
    }
}
