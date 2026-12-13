<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../Support/WeatherReadFixture.php';

/**
 * R-07.1: the public weather page reads (summary, play, upcoming events, freshness, severities). Run
 * `php tools/api-spec/build.php` first. Every route is cache-only: no test here (or route) reaches an upstream
 * weather service. Rows come from WeatherReadFixture; assertions use the fixture's own ids, never table counts.
 */
final class WeatherTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'publishable', 'scopes' => ['players:read']];

    private ApiFactsFixture $fx;
    private WeatherReadFixture $wx;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->wx = new WeatherReadFixture($this->pdo, $this->fx);
        $this->wx->seed();
    }

    protected function tearDown(): void
    {
        if (isset($this->wx)) {
            $this->wx->cleanup();
        }
        if (isset($this->fx)) {
            $this->fx->cleanup();
        }
        unset($this->fx, $this->wx);
        parent::tearDown();
    }

    public function testBoundaryOfEveryRoute(): void
    {
        $this->assertBoundary('getWeatherSummary', []);
        $this->assertBoundary('listWeatherPlay', []);
        $this->assertBoundary('listWeatherUpcomingEvents', []);
        $this->assertBoundary('getWeatherFreshness', []);
        $this->assertBoundary('listWeatherSeverities', []);
    }

    public function testSummaryCountsTheFixtureParkWarning(): void
    {
        $r = $this->call('GET', '/v2/weather/summary', ['query' => ['date' => $this->wx->date]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'WeatherSummary');
        $d = $this->json($r)['data'];
        $this->assertSame($this->wx->date, $d['date']);
        $this->assertFalse($d['no_play_today']);
        $this->assertGreaterThanOrEqual(1, $d['total_parks'], 'the fixture park with a cached row plays on the date');
        $heat = array_values(array_filter($d['badge_counts'], fn ($b) => $b['label'] === 'Extreme heat'));
        $this->assertNotEmpty($heat, 'the hot fixture park raises an Extreme heat warning');
        $this->assertGreaterThanOrEqual(1, $heat[0]['count']);
        $this->assertContains('WXK' . $this->wx->tag, array_column($heat[0]['kingdoms'], 'kingdom_name'));
    }

    public function testSummaryWithoutDateIsTodayAndInvalidDateIs422(): void
    {
        $r = $this->call('GET', '/v2/weather/summary');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(date('Y-m-d'), $this->json($r)['data']['date']);

        $bad = $this->call('GET', '/v2/weather/summary', ['query' => ['date' => 'tomorrow']]);
        $this->assertProblem($bad, 422, 'validation_failed');
        $this->assertContains('query.date', array_column($this->json($bad)['errors'] ?? [], 'field'));
    }

    public function testCacheHeadersAndConditionalGet(): void
    {
        $r = $this->call('GET', '/v2/weather/freshness');
        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('public', $this->header($r, 'Cache-Control'));
        $this->assertStringContainsString('max-age=300', $this->header($r, 'Cache-Control'));
        $etag = $this->header($r, 'ETag');
        $this->assertNotSame('', $etag);
        $again = $this->call('GET', '/v2/weather/freshness', ['headers' => ['If-None-Match' => $etag]]);
        $this->assertSame(304, $again->status);
    }

    public function testPlayListsFixtureParksWithForecastAndWithoutIt(): void
    {
        $r = $this->call('GET', '/v2/weather/play', ['query' => ['date' => $this->wx->date]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'WeatherPlayPark');
        $byId = [];
        foreach ($this->json($r)['data'] as $p) {
            $byId[$p['park_id']] = $p;
        }
        $hot = $byId[$this->wx->park];
        $this->assertSame('ok', $hot['forecast_status']);
        $this->assertSame($this->wx->date, $hot['forecast']['date']);
        $this->assertEquals(105.0, $hot['forecast']['app_hi_f']);
        $this->assertContains('Extreme heat', array_column($hot['badges'], 'label'));
        $this->assertSame('13:30', $hot['schedules'][0]['time']);
        $this->assertSame('Park Day', $hot['schedules'][0]['purpose']);
        $this->assertSame('WXK' . $this->wx->tag, $hot['kingdom_name']);

        $quiet = $byId[$this->wx->quietPark];
        $this->assertNull($quiet['forecast']);
        $this->assertSame('dormant', $quiet['forecast_status']);
        $this->assertSame([], $quiet['badges']);
    }

    public function testUpcomingEventsListsPublishedAndHidesTheDraft(): void
    {
        foreach ([[], ['actor' => $this->wx->creator]] as $who) {
            $r = $this->call('GET', '/v2/weather/upcoming-events', $who + ['key' => self::KEY]);
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertMatchesSchema($r, 'WeatherUpcomingEvent');
            $body = (string) $r->body;
            $ids = array_column($this->json($r)['data'], 'occurrence_id');
            $this->assertContains($this->wx->publishedOccurrence, $ids);
            // P2-28(b): lists never show a draft, not even to its creator (managers use the single-event routes).
            $this->assertNotContains($this->wx->draftOccurrence, $ids);
            $this->assertStringNotContainsString('WXdraft' . $this->wx->tag, $body);
            $item = array_values(array_filter($this->json($r)['data'], fn ($e) => $e['occurrence_id'] === $this->wx->publishedOccurrence))[0];
            $this->assertSame($this->wx->publishedEvent, $item['event_id']);
            $this->assertSame(date('Y-m-d', time() + 86400) . 'T10:00:00', $item['start']);
            $this->assertSame(date('Y-m-d', time() + 86400), $item['forecast']['date']);
        }
    }

    public function testUpcomingEventsRejectsOutOfRangeDays(): void
    {
        foreach ([0, 15, 'x'] as $days) {
            $r = $this->call('GET', '/v2/weather/upcoming-events', ['query' => ['days' => $days]]);
            $this->assertProblem($r, 422, 'validation_failed');
        }
        $this->assertSame(200, $this->call('GET', '/v2/weather/upcoming-events', ['query' => ['days' => 14]])->status);
    }

    public function testFreshnessAnswersAPhraseOrNull(): void
    {
        $r = $this->call('GET', '/v2/weather/freshness');
        $this->assertSame(200, $r->status);
        $this->assertMatchesSchema($r, 'WeatherFreshness');
        $phrase = $this->json($r)['data']['phrase'];
        $this->assertTrue($phrase === null || is_string($phrase) && $phrase !== '');
    }

    public function testSeveritiesAnswerEachDateOnceInOrder(): void
    {
        $other = date('Y-m-d', strtotime('+400 days'));
        $r = $this->call('GET', '/v2/weather/severities', ['query' => ['dates' => $this->wx->date . ',' . $other . ',' . $this->wx->date]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'WeatherSeverity');
        $data = $this->json($r)['data'];
        $this->assertSame([$this->wx->date, $other], array_column($data, 'date'));
        $this->assertSame('warning', $data[0]['severity']);
        $this->assertContains($data[1]['severity'], ['none', 'ok', 'caution', 'warning']);
    }

    public function testSeveritiesBoundsAndValidation(): void
    {
        $day = fn (int $i) => date('Y-m-d', strtotime("+$i days"));
        $ok = implode(',', array_map($day, range(1, 31)));
        $this->assertSame(200, $this->call('GET', '/v2/weather/severities', ['query' => ['dates' => $ok]])->status);
        $tooMany = implode(',', array_map($day, range(1, 32)));
        $r = $this->call('GET', '/v2/weather/severities', ['query' => ['dates' => $tooMany]]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('query.dates', array_column($this->json($r)['errors'] ?? [], 'field'));
        $this->assertProblem($this->call('GET', '/v2/weather/severities'), 422, 'validation_failed');
        $this->assertProblem($this->call('GET', '/v2/weather/severities', ['query' => ['dates' => '2026-13-45']]), 422, 'validation_failed');
    }

    public function testReadsNeverWriteTheWeatherCache(): void
    {
        $before = $this->wx->weatherRow($this->wx->park);
        $this->assertNotSame('', $before);
        foreach (['summary', 'play', 'upcoming-events', 'freshness'] as $route) {
            $this->call('GET', '/v2/weather/' . $route, ['query' => $route === 'summary' || $route === 'play' ? ['date' => $this->wx->date] : []]);
        }
        $this->call('GET', '/v2/weather/severities', ['query' => ['dates' => $this->wx->date]]);
        $this->assertSame($before, $this->wx->weatherRow($this->wx->park), 'a read never refreshes or rewrites the cached row');
        $this->assertSame('', $this->wx->weatherRow($this->wx->quietPark), 'a park without a row is not given one');
    }
}
