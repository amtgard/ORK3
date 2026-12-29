<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../Support/WeatherReadFixture.php';

/**
 * Era Phoenice (pure date arithmetic) and the live attendance feeds. The live feeds build their weather
 * block through Weather::for_parks, which may refresh over the network when a row is old or missing: every live
 * test therefore swaps in an in-memory cache holding the weather service's 429 cooldown, so no socket is opened.
 */
final class EraLiveTest extends ApiTestCase
{
    private ApiFactsFixture $fx;
    private WeatherReadFixture $wx;
    private ArchiveTestMemcache $mc;
    private mixed $realMemcache;
    private int $parkSignin;
    private int $pubSignin;
    private int $draftSignin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->wx = new WeatherReadFixture($this->pdo, $this->fx);
        $this->wx->seed();
        $this->mc = new ArchiveTestMemcache();
        $gc = Ork3::$Lib->ghettocache;
        $this->mc->store[$gc->prefix . '.Weather.cooldown_429.global'] = time();
        $this->realMemcache = $gc->memcache;
        $gc->memcache = $this->mc;
    }

    protected function tearDown(): void
    {
        if (isset($this->realMemcache)) {
            Ork3::$Lib->ghettocache->memcache = $this->realMemcache;
        }
        if (isset($this->wx)) {
            $this->wx->cleanup();
        }
        if (isset($this->fx)) {
            $this->fx->cleanup();
        }
        unset($this->fx, $this->wx, $this->mc);
        parent::tearDown();
    }

    /** Three sign-ins just now: at the fixture park, at the published event and at the draft event. */
    private function seedSignins(): void
    {
        $now = date('Y-m-d H:i:s');
        $base = ['date' => date('Y-m-d'), 'entered_at' => $now, 'mundane_id' => $this->wx->creator, 'kingdom_id' => $this->wx->kingdom, 'class_id' => 1];
        $this->parkSignin = $this->fx->insert('attendance', $base + ['park_id' => $this->wx->park, 'event_id' => 0, 'event_calendardetail_id' => 0]);
        $this->pubSignin = $this->fx->insert('attendance', $base + ['park_id' => 0, 'event_id' => $this->wx->publishedEvent, 'event_calendardetail_id' => $this->wx->publishedOccurrence, 'online' => 1]);
        $this->draftSignin = $this->fx->insert('attendance', $base + ['park_id' => 0, 'event_id' => $this->wx->draftEvent, 'event_calendardetail_id' => $this->wx->draftOccurrence]);
    }

    // ---- Era Phoenice -----------------------------------------------------------------

    public function testEraBoundaryOfEveryRoute(): void
    {
        $this->assertBoundary('getEraPhoeniceDate', []);
        $this->assertBoundary('getEraPhoeniceDate', [], null, ['date' => '2026-12-01']);
        $this->assertBoundary('listEraPhoeniceHolidays', []);
    }

    public function testEraToday(): void
    {
        $r = $this->call('GET', '/v2/era-phoenice');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'EraPhoeniceDate');
        $d = $this->json($r)['data'];
        $this->assertSame(date('Y-m-d'), $d['date']);
        $this->assertSame(EraPhoenice::format(new DateTimeImmutable('today')), $d['ep']['formatted']);
        $this->assertStringContainsString('max-age=300', $this->header($r, 'Cache-Control'));
    }

    public function testEraDateHolidayAndNeighbours(): void
    {
        $r = $this->call('GET', '/v2/era-phoenice', ['query' => ['date' => '2026-12-01']]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'EraPhoeniceDate');
        $d = $this->json($r)['data'];
        $this->assertSame('2026-12-01', $d['date']);
        $this->assertSame(['year' => 44, 'month' => 'Winter', 'day' => 23, 'formatted' => 'E.P. 44, 23rd of Winter'], $d['ep']);
        $this->assertSame(['year' => 11, 'month' => 'Winter', 'day' => 23, 'formatted' => 'Era Imperium 11, 23rd of Winter'], $d['imperium']);
        $this->assertSame('Name Day', $d['holiday']);
        $this->assertSame(['name' => 'The Conniving', 'date' => '2026-11-25', 'civil' => 'November 25th'], $d['last_holiday']);
        $this->assertSame(['name' => 'The Last Dance of the Trents', 'date' => '2026-12-07', 'civil' => 'December 7th'], $d['next_holiday']);
        $this->assertStringContainsString('max-age=300', $this->header($r, 'Cache-Control'));
    }

    public function testEraYearTurnsOnFebruaryTwelfthAndTheYearEndsInFestivus(): void
    {
        $d = $this->json($this->call('GET', '/v2/era-phoenice', ['query' => ['date' => '2026-02-12']]))['data'];
        $this->assertSame(44, $d['ep']['year']);
        $this->assertSame("Attila the Hun's Birthday", $d['holiday']);
        $before = $this->json($this->call('GET', '/v2/era-phoenice', ['query' => ['date' => '2026-02-11']]))['data'];
        $this->assertSame(43, $before['ep']['year']);
        $this->assertNull($before['holiday']);
        $festivus = $this->json($this->call('GET', '/v2/era-phoenice', ['query' => ['date' => '2027-02-08']]))['data'];
        $this->assertSame('Festivus', $festivus['ep']['month']);
        $this->assertSame(2, $festivus['ep']['day']);
    }

    public function testEraRejectsAnythingButACalendarDate(): void
    {
        foreach (['2026-02-30', '2026-13-01', 'today', '2026-1-1', '99999-01-01'] as $bad) {
            $r = $this->call('GET', '/v2/era-phoenice', ['query' => ['date' => $bad]]);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains('query.date', array_column($this->json($r)['errors'] ?? [], 'field'), $bad);
        }
    }

    public function testEraHolidays(): void
    {
        $r = $this->call('GET', '/v2/era-phoenice/holidays');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'EraPhoeniceHoliday');
        $data = $this->json($r)['data'];
        $this->assertCount(count(EraPhoenice::HOLIDAYS), $data);
        $this->assertSame(['month_day' => '01-04', 'name' => 'Garbmas'], $data[0]);
        $this->assertContains('Name Day', array_column($data, 'name'));
        $this->assertStringContainsString('max-age=86400', $this->header($r, 'Cache-Control'));
    }

    // ---- Live -------------------------------------------------------------------------

    public function testLiveBoundaryOfEveryRoute(): void
    {
        $this->assertBoundary('getLiveStats', []);
        $this->assertBoundary('listLiveRecent', []);
    }

    public function testLiveStatsCountsTheFixtureParkAndEventsAndNamesNoOne(): void
    {
        $this->seedSignins();
        $r = $this->call('GET', '/v2/live/stats');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'LiveStats');
        $this->assertStringContainsString('max-age=30', $this->header($r, 'Cache-Control'));
        $d = $this->json($r)['data'];
        $this->assertGreaterThanOrEqual(3, $d['active_3h']);

        $parks = array_column($d['parks'], null, 'park_id');
        $p = $parks[$this->wx->park];
        $this->assertSame('WXpark' . $this->wx->tag, $p['name']);
        $this->assertSame('WXK' . $this->wx->tag, $p['kingdom_name']);
        $this->assertGreaterThanOrEqual(1, $p['day']);
        $this->assertGreaterThanOrEqual(1, $p['m30']);
        $this->assertEquals(44.97, $p['lat']);
        $this->assertIsArray($p['weather'], 'the park has a cached weather row');

        $events = array_column($d['events'], null, 'event_id');
        $this->assertSame('WXpub' . $this->wx->tag, $events[$this->wx->publishedEvent]['name']);
        $this->assertSame($this->wx->publishedOccurrence, $events[$this->wx->publishedEvent]['occurrence_id']);
        $this->assertSame('none', $events[$this->wx->publishedEvent]['coord_source']);
        $this->assertNull($events[$this->wx->publishedEvent]['lat']);
        // The draft event is counted, but its name is not given out.
        $this->assertArrayHasKey($this->wx->draftEvent, $events);
        $this->assertNull($events[$this->wx->draftEvent]['name']);
        $this->assertStringNotContainsString('WXdraft' . $this->wx->tag, (string) $r->body);
        $this->assertStringNotContainsString('mundane_id', (string) $r->body);
        $this->assertStringNotContainsString('player_id', (string) $r->body);
    }

    public function testLiveRecentListsSigninsWithoutNamingPlayersOrDrafts(): void
    {
        $this->seedSignins();
        foreach ([[], ['actor' => $this->wx->creator, 'key' => ['key_type' => 'secret', 'scopes' => ['players:read']]]] as $who) {
            $r = $this->call('GET', '/v2/live/recent', $who);
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertMatchesSchema($r, 'LiveSignin');
            $this->assertStringContainsString($who === [] ? 'max-age=10' : 'no-store', $this->header($r, 'Cache-Control'));
            $rows = $this->json($r)['data'];
            $this->assertLessThanOrEqual(50, count($rows));

            $park = array_values(array_filter($rows, fn ($s) => $s['park_id'] === $this->wx->park))[0];
            $this->assertSame('WXpark' . $this->wx->tag, $park['park_name']);
            $this->assertNull($park['event_id']);
            $this->assertNull($park['event_name']);
            $this->assertFalse($park['online']);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $park['entered_at']);

            $pub = array_values(array_filter($rows, fn ($s) => $s['event_id'] === $this->wx->publishedEvent))[0];
            $this->assertSame('WXpub' . $this->wx->tag, $pub['event_name']);
            $this->assertSame($this->wx->publishedOccurrence, $pub['occurrence_id']);
            $this->assertTrue($pub['online']);
            $this->assertNull($pub['park_id']);

            // A sign-in at a draft event is listed (it happened) but the draft's name is null, even for its creator.
            $draft = array_values(array_filter($rows, fn ($s) => $s['event_id'] === $this->wx->draftEvent))[0];
            $this->assertNull($draft['event_name']);
            $this->assertStringNotContainsString('WXdraft' . $this->wx->tag, (string) $r->body);
            $this->assertStringNotContainsString('mundane_id', (string) $r->body);
        }
    }

    public function testLiveRecentNewestFirst(): void
    {
        $this->seedSignins();
        $rows = $this->json($this->call('GET', '/v2/live/recent'))['data'];
        $times = array_column($rows, 'entered_at');
        $sorted = $times;
        rsort($sorted);
        $this->assertSame($sorted, $times);
    }

    public function testLiveReadsDoNotTouchTheWeatherCache(): void
    {
        $this->seedSignins();
        $before = $this->wx->weatherRow($this->wx->park);
        $this->call('GET', '/v2/live/stats');
        $this->call('GET', '/v2/live/recent');
        $this->assertSame($before, $this->wx->weatherRow($this->wx->park));
    }
}
