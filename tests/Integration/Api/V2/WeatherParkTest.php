<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../Support/WeatherReadFixture.php';

/**
 * In-memory stand-in for the Memcached client behind Ghettocache: remembers what is stored and every key asked
 * for, so a test can pin the archive cache key and pre-load an archive answer without any network.
 */
final class ArchiveTestMemcache
{
    /** @var array<string,mixed> */
    public array $store = [];
    /** @var list<string> */
    public array $gets = [];

    public function addServer($host, $port): bool
    {
        return true;
    }

    public function get(string $key): mixed
    {
        $this->gets[] = $key;
        return array_key_exists($key, $this->store) ? $this->store[$key] : false;
    }

    public function set(string $key, mixed $value, int $expiration = 0): bool
    {
        $this->store[$key] = $value;
        return true;
    }

    public function delete(string $key): bool
    {
        unset($this->store[$key]);
        return true;
    }
}

/**
 * R-07.2: park weather (cached reader) and the two archive routes (peek first, caps, no upstream calls). No test
 * reaches an upstream weather service: the archive cache is an in-memory stub, and the one test that lets
 * Weather::archive_for_coords run sets its 429 cooldown first, which returns before any socket is opened.
 */
final class WeatherParkTest extends ApiTestCase
{
    private const ARCH_KEY = ['key_type' => 'secret', 'scopes' => ['attendance:read']];
    private const OLD = '2020-01-02';

    private ApiFactsFixture $fx;
    private WeatherReadFixture $wx;
    private ArchiveTestMemcache $mc;
    private mixed $realMemcache;
    private int $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->wx = new WeatherReadFixture($this->pdo, $this->fx);
        $this->wx->seed();
        $this->actor = $this->wx->creator;
        $this->mc = new ArchiveTestMemcache();
        $this->realMemcache = Ork3::$Lib->ghettocache->memcache;
        Ork3::$Lib->ghettocache->memcache = $this->mc;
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

    // ---- park weather -----------------------------------------------------------------

    public function testBoundaryOfEveryRoute(): void
    {
        $this->assertBoundary('getParkWeather', ['park_id' => $this->wx->park]);
        // The two archive routes have a required query (`date`), and the kernel validates the query before it runs the
        // policy, so assertBoundary's no-actor case would see 422: their boundary cases are written out below.
    }

    public function testArchiveBoundaryCases(): void
    {
        $q = ['lat' => 1, 'lng' => 1, 'date' => self::OLD];
        foreach ([['/v2/weather/archive', $q], ['/v2/parks/' . $this->wx->park . '/weather/archive', ['date' => self::OLD]]] as [$path, $query]) {
            $this->assertProblem($this->call('GET', $path, ['query' => $query]), 401, 'key_required');
            $this->assertProblem($this->call('GET', $path, ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']], 'actor' => $this->actor, 'query' => $query]), 403, 'insufficient_scope');
            $this->assertProblem($this->call('GET', $path, ['key' => self::ARCH_KEY, 'query' => $query]), 401, 'actor_required');
            $this->assertProblem($this->call('GET', $path, ['key' => self::ARCH_KEY, 'actor' => $this->actor, 'query' => $query + ['key' => 'ork_sk_in_the_url']]), 400, 'credentials_in_query');
        }
    }

    public function testParkWeatherServesTheCachedForecastAndBadges(): void
    {
        $r = $this->call('GET', '/v2/parks/' . $this->wx->park . '/weather', ['query' => ['date' => $this->wx->date]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'WeatherPark');
        $d = $this->json($r)['data'];
        $this->assertSame($this->wx->park, $d['park_id']);
        $this->assertSame($this->wx->date, $d['forecast']['date']);
        $this->assertEquals(105.0, $d['forecast']['app_hi_f']);
        $this->assertContains('Extreme heat', array_column($d['badges'], 'label'));
        $this->assertStringContainsString('max-age=300', $this->header($r, 'Cache-Control'));

        $today = $this->call('GET', '/v2/parks/' . $this->wx->park . '/weather');
        $this->assertSame(date('Y-m-d'), $this->json($today)['data']['date']);
        $this->assertNotNull($this->json($today)['data']['forecast']);
    }

    public function testParkWeatherIsNullNotAnErrorWhenTheCacheHasNothing(): void
    {
        // a park with no row, and a day outside the cached week
        foreach ([[$this->wx->quietPark, $this->wx->date], [$this->wx->park, date('Y-m-d', strtotime('+40 days'))]] as [$park, $date]) {
            $r = $this->call('GET', "/v2/parks/$park/weather", ['query' => ['date' => $date]]);
            $this->assertSame(200, $r->status, (string) $r->body);
            $d = $this->json($r)['data'];
            $this->assertNull($d['forecast']);
            $this->assertSame([], $d['badges']);
        }
    }

    public function testParkWeatherUnknownParkAndBadDate(): void
    {
        $this->assertProblem($this->call('GET', '/v2/parks/2147000000/weather'), 404, 'not_found');
        $this->assertProblem($this->call('GET', '/v2/parks/0/weather'), 404, 'not_found');
        $bad = $this->call('GET', '/v2/parks/' . $this->wx->park . '/weather', ['query' => ['date' => '5 Dec']]);
        $this->assertProblem($bad, 422, 'validation_failed');
        $this->assertContains('query.date', array_column($this->json($bad)['errors'] ?? [], 'field'));
    }

    public function testParkWeatherNeverRefreshesAStaleRow(): void
    {
        // Weather::for_park would call the weather service (and upsert) for a stale row of an active park.
        $stale = date('Y-m-d H:i:s', time() - 3 * 3600);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'park_weather SET fetched_at = ? WHERE park_id = ?')->execute([$stale, $this->wx->park]);
        $this->fx->insert('attendance', ['park_id' => $this->wx->park, 'date' => date('Y-m-d'), 'mundane_id' => $this->actor, 'kingdom_id' => $this->wx->kingdom]);
        $before = $this->wx->weatherRow($this->wx->park);

        $r = $this->call('GET', '/v2/parks/' . $this->wx->park . '/weather', ['query' => ['date' => $this->wx->date]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertNotNull($this->json($r)['data']['forecast'], 'an old row of an active park is still served');
        $this->assertSame($before, $this->wx->weatherRow($this->wx->park), 'and never rewritten');
    }

    public function testParkWeatherTreatsAStaleRowOfADormantParkAsNone(): void
    {
        $stale = date('Y-m-d H:i:s', time() - 3 * 3600);
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'park_weather SET fetched_at = ? WHERE park_id = ?')->execute([$stale, $this->wx->park]);
        $r = $this->call('GET', '/v2/parks/' . $this->wx->park . '/weather', ['query' => ['date' => $this->wx->date]]);
        $this->assertSame(200, $r->status);
        $this->assertNull($this->json($r)['data']['forecast']);
    }

    // ---- archive cache key -------------------------------------------------------------

    public function testArchivePeekBuildsTheSameKeyAsWeatherAndHitsWhatWeatherCached(): void
    {
        // Let Weather run with its 429 cooldown set: it asks the cache for the key, then returns before any request.
        $gc = Ork3::$Lib->ghettocache;
        $this->mc->store[$gc->prefix . '.Weather.cooldown_429.global'] = time();
        $weather = new Weather();
        $this->assertNull($weather->archive_for_coords(44.97, -93.26, self::OLD));
        $weatherKey = $this->mc->gets[0];
        $this->assertStringContainsString('Weather.archive_for_coords.44.9700.-93.2600.' . self::OLD, $weatherKey);

        $this->mc->gets = [];
        $data = new ApiDataWeather();
        $this->assertNull($data->archive_cached(44.97, -93.26, self::OLD), 'a miss is null');
        $this->assertSame([$weatherKey], $this->mc->gets, 'the peek asks for exactly the key Weather used');

        // What Weather cached under that key is what the peek returns, and Weather itself then answers from cache.
        $answer = ['date' => self::OLD, 'code' => 61, 'hi_f' => 54.3, 'lo_f' => 38.1, 'app_hi_f' => 51.0, 'app_lo_f' => 33.6, 'precip_inches' => 0.21, 'gusts_max' => 24.7];
        $this->mc->store[$weatherKey] = $answer;
        $this->assertSame($answer, $data->archive_cached(44.97, -93.26, self::OLD));
        $this->assertSame($answer, $weather->archive_for_coords(44.97, -93.26, self::OLD));
    }

    // ---- coordinate archive ------------------------------------------------------------

    private function cacheArchive(float $lat, float $lng, string $date, ?array $value): void
    {
        $gc = Ork3::$Lib->ghettocache;
        $key = $gc->key([number_format($lat, 4, '.', ''), number_format($lng, 4, '.', ''), $date]);
        $this->mc->store[$gc->prefix . '.Weather.archive_for_coords.' . $key] = $value;
    }

    private function answer(string $date = self::OLD): array
    {
        return ['date' => $date, 'code' => 61, 'hi_f' => 54.3, 'lo_f' => 38.1, 'app_hi_f' => 51.0, 'app_lo_f' => 33.6, 'precip_inches' => 0.21, 'gusts_max' => 24.7];
    }

    private function archiveCall(array $query, ?int $actor = null): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', '/v2/weather/archive', ['key' => self::ARCH_KEY, 'actor' => $actor ?? $this->actor, 'query' => $query]);
    }

    private function counter(string $bucket, string $id): int
    {
        return (int) ($this->store->get('rl:' . $bucket . ':' . $id . ':d' . gmdate('Ymd')) ?? 0);
    }

    public function testCacheHitIsFreeAndRoundsCoordinatesToTwoDecimals(): void
    {
        $this->cacheArchive(44.97, -93.26, self::OLD, $this->answer());
        foreach ([['44.97', '-93.26'], ['44.974', '-93.256'], ['44.9651', '-93.2649']] as [$lat, $lng]) {
            $r = $this->archiveCall(['lat' => $lat, 'lng' => $lng, 'date' => self::OLD]);
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertMatchesSchema($r, 'WeatherArchive');
            $d = $this->json($r)['data'];
            $this->assertSame(self::OLD, $d['date']);
            $this->assertEquals(44.97, $d['lat']);
            $this->assertEquals(-93.26, $d['lng']);
            $this->assertSame(61, $d['code']);
            $this->assertEquals(0.21, $d['precip_inches']);
        }
        $this->assertSame(0, $this->counter('weather_archive', (string) $this->actor), 'a hit is not charged to the caller');
        $this->assertSame(0, $this->counter('upstream', 'weather_archive'), 'nor to the site');
    }

    public function testCacheHitStillAnswersWhenBothAllowancesAreSpent(): void
    {
        $this->cacheArchive(44.97, -93.26, self::OLD, $this->answer());
        $this->store->set('rl:weather_archive:' . $this->actor . ':d' . gmdate('Ymd'), 999, 3600);
        $this->store->set('rl:upstream:weather_archive:d' . gmdate('Ymd'), 999999, 3600);
        $this->assertSame(200, $this->archiveCall(['lat' => 44.97, 'lng' => -93.26, 'date' => self::OLD])->status);
    }

    public function testCachedEmptyAnswerIs404AndFree(): void
    {
        $this->cacheArchive(10.0, 20.0, self::OLD, null);
        $r = $this->archiveCall(['lat' => 10, 'lng' => 20, 'date' => self::OLD]);
        $this->assertProblem($r, 404, 'not_found');
        $this->assertSame(0, $this->counter('weather_archive', (string) $this->actor));
    }

    public function testMissChargesBothAllowancesThenAnUnreachableServiceIs503(): void
    {
        // The 429 cooldown makes Weather return before it opens a socket: this is the miss path with no network.
        $gc = Ork3::$Lib->ghettocache;
        $this->mc->store[$gc->prefix . '.Weather.cooldown_429.global'] = time();
        $r = $this->archiveCall(['lat' => 12.34, 'lng' => 56.78, 'date' => self::OLD]);
        $this->assertProblem($r, 503, 'unavailable');
        $this->assertSame('60', $this->header($r, 'Retry-After'));
        $this->assertSame(1, $this->counter('weather_archive', (string) $this->actor));
        $this->assertSame(1, $this->counter('upstream', 'weather_archive'));
    }

    public function testPerActorAllowanceSpentIs429OnAMissOnly(): void
    {
        $this->store->set('rl:weather_archive:' . $this->actor . ':d' . gmdate('Ymd'), \Ork\Api\RateLimit\Limits::WEATHER_ARCHIVE_PER_ACTOR_DAY, 3600);
        $r = $this->archiveCall(['lat' => 12.34, 'lng' => 56.78, 'date' => self::OLD]);
        $this->assertProblem($r, 429, 'rate_limited');
        $this->assertNotSame('', $this->header($r, 'Retry-After'));
        $this->assertSame(0, $this->counter('upstream', 'weather_archive'), 'a refused caller spends nothing of the site allowance');
    }

    public function testSiteAllowanceSpentIs503(): void
    {
        $this->store->set('rl:upstream:weather_archive:d' . gmdate('Ymd'), \Ork\Api\RateLimit\Limits::upstreamDailyCap('weather_archive'), 3600);
        $r = $this->archiveCall(['lat' => 12.34, 'lng' => 56.78, 'date' => self::OLD]);
        $this->assertProblem($r, 503, 'unavailable');
        $this->assertNotSame('', $this->header($r, 'Retry-After'));
    }

    public function testArchiveValidation(): void
    {
        $bad = [
            ['lat' => 91, 'lng' => 0, 'date' => self::OLD, 'query.lat'],
            ['lat' => 0, 'lng' => -181, 'date' => self::OLD, 'query.lng'],
            ['lat' => 'north', 'lng' => 0, 'date' => self::OLD, 'query.lat'],
            ['lat' => 0, 'lng' => 0, 'date' => 'last week', 'query.date'],
            ['lat' => 0, 'lng' => 0, 'date' => date('Y-m-d'), 'query.date'],
            ['lat' => 0, 'lng' => 0, 'date' => date('Y-m-d', time() - 5 * 86400), 'query.date'],
            ['lat' => 0, 'lng' => 0, 'date' => '1939-12-31', 'query.date'],
        ];
        foreach ($bad as $case) {
            $field = array_pop($case);
            $r = $this->archiveCall($case);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains($field, array_column($this->json($r)['errors'] ?? [], 'field'), json_encode($case));
        }
        $this->assertProblem($this->archiveCall(['lat' => 1, 'lng' => 1]), 422, 'validation_failed');
        $this->assertSame(0, $this->counter('weather_archive', (string) $this->actor), 'a rejected request charges nothing');
        // the newest allowed day is six days back
        $this->cacheArchive(1.0, 1.0, date('Y-m-d', time() - 6 * 86400), $this->answer(date('Y-m-d', time() - 6 * 86400)));
        $this->assertSame(200, $this->archiveCall(['lat' => 1, 'lng' => 1, 'date' => date('Y-m-d', time() - 6 * 86400)])->status);
    }

    // ---- park archive ------------------------------------------------------------------

    public function testParkArchiveSharesTheCoordinateEntry(): void
    {
        $this->cacheArchive(44.97, -93.26, self::OLD, $this->answer());
        $r = $this->call('GET', '/v2/parks/' . $this->wx->park . '/weather/archive', ['key' => self::ARCH_KEY, 'actor' => $this->actor, 'query' => ['date' => self::OLD]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'WeatherArchive');
        $this->assertEquals(44.97, $this->json($r)['data']['lat']);
        $this->assertSame(0, $this->counter('weather_archive', (string) $this->actor));
    }

    public function testParkArchiveUnknownParkNoCoordinatesAndDates(): void
    {
        $q = ['date' => self::OLD];
        $o = ['key' => self::ARCH_KEY, 'actor' => $this->actor];
        $this->assertProblem($this->call('GET', '/v2/parks/2147000000/weather/archive', $o + ['query' => $q]), 404, 'not_found');
        $bare = $this->fx->insert('park', ['kingdom_id' => $this->wx->kingdom, 'name' => 'WXbare' . $this->wx->tag, 'abbreviation' => 'WB', 'active' => 'Active']);
        $r = $this->call('GET', "/v2/parks/$bare/weather/archive", $o + ['query' => $q]);
        $this->assertProblem($r, 404, 'not_found');
        $this->assertSame(0, $this->counter('weather_archive', (string) $this->actor), 'no coordinates: nothing is charged');
        $r = $this->call('GET', '/v2/parks/' . $this->wx->park . '/weather/archive', $o + ['query' => ['date' => date('Y-m-d')]]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertProblem($this->call('GET', '/v2/parks/' . $this->wx->park . '/weather/archive', $o), 422, 'validation_failed');
    }

    public function testArchiveRoutesNeedASignedInCaller(): void
    {
        $r = $this->call('GET', '/v2/weather/archive', ['key' => self::ARCH_KEY, 'query' => ['lat' => 1, 'lng' => 1, 'date' => self::OLD]]);
        $this->assertProblem($r, 401, 'actor_required');
        $r = $this->call('GET', '/v2/weather/archive', ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']], 'actor' => $this->actor, 'query' => ['lat' => 1, 'lng' => 1, 'date' => self::OLD]]);
        $this->assertProblem($r, 403, 'insufficient_scope');
    }
}
