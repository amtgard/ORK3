<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/W23WriteFixture.php';
require_once dirname(__DIR__, 3) . '/Support/WeatherReadFixture.php'; // ArchiveTestMemcache, the in-memory Ghettocache client

/**
 * W-23.1: GET /v2/geocode. No test calls Google: Ghettocache talks to an in-memory client, and the upstream is the
 * injected callable (ApiDataGeocode::use_upstream), which counts its calls. Run `php tools/api-spec/build.php` first.
 */
final class GeocodeTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['account']];

    private W23WriteFixture $w;
    private ArchiveTestMemcache $mc;
    private mixed $realMemcache;
    /** @var list<string> addresses the fake upstream was asked */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new W23WriteFixture($this->pdo);
        $this->mc = new ArchiveTestMemcache();
        $this->realMemcache = Ork3::$Lib->ghettocache->memcache;
        Ork3::$Lib->ghettocache->memcache = $this->mc;
        $this->asked = [];
    }

    protected function tearDown(): void
    {
        ApiDataGeocode::use_upstream(null);
        if (isset($this->realMemcache)) {
            Ork3::$Lib->ghettocache->memcache = $this->realMemcache;
        }
        if (isset($this->w)) {
            $this->w->cleanup();
        }
        unset($this->w, $this->mc);
        parent::tearDown();
    }

    /** A fake upstream answering what Common::Geocode answers for one Google status. */
    private function upstream(string $status = 'OK', mixed $whole = null): void
    {
        ApiDataGeocode::use_upstream(function (string $address) use ($status, $whole) {
            $this->asked[] = $address;
            if ($whole !== null) {
                return $whole;
            }
            $results = $status === 'OK' ? [[
                'formatted_address' => '1 Test Way, Testville, TS 00001, USA',
                'geometry' => ['location' => ['lat' => 40.5, 'lng' => -75.25], 'location_type' => 'ROOFTOP'],
            ]] : [];
            return [
                'Address' => $status === 'OK' ? '1 Test Way, Testville, TS 00001, USA' : null,
                'Geocode' => json_encode(['status' => $status, 'results' => $results, 'api_key_echo' => 'SHOULD-NOT-LEAK']),
                'Location' => json_encode($results[0]['geometry'] ?? null),
                'City' => 'Testville',
                'Province' => 'Test State',
                'PostalCode' => '00001',
            ];
        });
    }

    private function geocode(string $address, ?int $actor = null): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', '/v2/geocode', ['key' => self::KEY, 'actor' => $actor ?? $this->w->stranger, 'query' => ['address' => $address]]);
    }

    private function counter(string $bucket, string $id): int
    {
        return (int) ($this->store->get('rl:' . $bucket . ':' . $id . ':d' . gmdate('Ymd')) ?? 0);
    }

    public function testBoundary(): void
    {
        $this->upstream();
        $this->assertBoundary('getGeocode', [], null, ['address' => '1 Test Way']);
        $this->assertSame([], $this->asked, 'no boundary case reaches the upstream');
    }

    public function testAMissAsksTheUpstreamOnceAndPublishesOnlyThePlace(): void
    {
        $this->upstream();
        $r = $this->geocode('  1 Test Way,   Testville ');
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'GeocodePlace');
        $d = $this->json($r)['data'];
        $this->assertSame(['address', 'latitude', 'longitude', 'location_type', 'city', 'province', 'postal_code'], array_keys($d));
        $this->assertSame(40.5, (float) $d['latitude']);
        $this->assertSame(-75.25, (float) $d['longitude']);
        $this->assertSame('rooftop', $d['location_type']);
        $this->assertSame('Testville', $d['city']);
        $this->assertStringNotContainsString('SHOULD-NOT-LEAK', (string) $r->body, 'the raw upstream answer is never published');
        $this->assertSame(['1 Test Way,   Testville'], $this->asked, 'the trimmed address, and nothing else, reaches the upstream');
        $this->assertSame(1, $this->counter('geocode', (string) $this->w->stranger));
        $this->assertSame(1, $this->counter('upstream', 'geocode'));
        $this->assertStringContainsString('no-store', $this->header($r, 'Cache-Control'));
    }

    public function testAHitSharesOneEntryAcrossCaseAndSpacingAndIsChargedToTheCallerOnly(): void
    {
        $this->upstream();
        $this->assertSame(200, $this->geocode('1 Test Way, Testville')->status);
        $r = $this->geocode("1 TEST  way,   TESTVILLE ", $this->w->creator);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(40.5, (float) $this->json($r)['data']['latitude']);
        $this->assertCount(1, $this->asked, 'the second spelling is served from the cache');
        $this->assertSame(1, $this->counter('upstream', 'geocode'), 'a hit spends nothing of the site allowance');
        $this->assertSame(1, $this->counter('geocode', (string) $this->w->creator), 'a hit is still charged to the caller');
        foreach (array_keys($this->mc->store) as $k) {
            $this->assertStringNotContainsStringIgnoringCase('testville', $k, 'no address text is a memcached key');
        }
    }

    public function testNoPlaceIs404AndCachedSoARepeatCostsTheSiteNothing(): void
    {
        $this->upstream('ZERO_RESULTS');
        $this->assertProblem($this->geocode('Nowhere at all 123'), 404, 'not_found');
        $this->assertProblem($this->geocode('nowhere AT all 123'), 404, 'not_found');
        $this->assertCount(1, $this->asked);
        $this->assertSame(1, $this->counter('upstream', 'geocode'));
    }

    public function testAnUpstreamFailureIs503AndNotCached(): void
    {
        foreach (['OVER_QUERY_LIMIT', 'REQUEST_DENIED'] as $status) {
            $this->upstream($status);
            $r = $this->geocode('Failing Street ' . $status);
            $this->assertProblem($r, 503, 'unavailable');
            $this->assertNotSame('', $this->header($r, 'Retry-After'));
        }
        // Common::Geocode's own answers for an HTTP failure and for its per-address quota.
        foreach ([false, ['You have exceeded your rate limit']] as $i => $whole) {
            $this->upstream('OK', $whole);
            $this->assertProblem($this->geocode('Failing Street raw ' . $i), 503, 'unavailable');
        }
        $this->assertSame([], $this->mc->store, 'a failure is never cached');
        $this->upstream();
        $this->assertSame(200, $this->geocode('Failing Street OVER_QUERY_LIMIT')->status, 'a retry after a failure asks again');
    }

    public function testThePerPlayerAllowanceIsChargedFirstAndProtectsTheUpstream(): void
    {
        $this->upstream();
        $actor = (string) $this->w->stranger;
        $this->store->set('rl:geocode:' . $actor . ':d' . gmdate('Ymd'), \Ork\Api\RateLimit\Limits::GEOCODE_PER_ACTOR_DAY, 3600);
        $r = $this->geocode('1 Test Way');
        $this->assertProblem($r, 429, 'rate_limited');
        $this->assertNotSame('', $this->header($r, 'Retry-After'));
        $this->assertSame([], $this->asked);
        $this->assertSame(0, $this->counter('upstream', 'geocode'), 'a refused caller spends nothing of the site allowance');
        // Another player is unaffected.
        $this->assertSame(200, $this->geocode('1 Test Way', $this->w->creator)->status);
    }

    public function testTheSiteAllowanceStopsUncachedLookupsOnly(): void
    {
        $this->upstream();
        $this->assertSame(200, $this->geocode('1 Test Way')->status);
        $this->store->set('rl:upstream:geocode:d' . gmdate('Ymd'), \Ork\Api\RateLimit\Limits::upstreamDailyCap('geocode'), 3600);
        $this->assertProblem($this->geocode('2 Other Road'), 503, 'unavailable');
        $this->assertSame(200, $this->geocode('1 test way')->status, 'a cached address still answers');
        $this->assertCount(1, $this->asked);
    }

    public function testWithoutAnUpstreamOrAMapsKeyNothingIsCalledOrCharged(): void
    {
        ApiDataGeocode::use_upstream(null);
        $this->assertSame('', (string) GOOGLE_MAPS_ACCESS_API_KEY, 'the test configuration has no Maps key');
        $this->assertProblem($this->geocode('1 Test Way'), 503, 'unavailable');
        $this->assertSame(0, $this->counter('upstream', 'geocode'));
        // CL-P3D (W-23 review minor 2): nor the caller's own daily allowance, so turning the key on later finds it untouched.
        $this->assertSame(0, $this->counter('geocode', (string) $this->w->stranger));
    }

    public function testInvalidAddressesAreRefusedAndCostNothing(): void
    {
        $this->upstream();
        foreach (["Line one\nline two", "Tab\x01char", '     ', 'ab'] as $bad) {
            $this->assertProblem($this->geocode($bad), 422, 'validation_failed');
        }
        $this->assertProblem($this->geocode(str_repeat('a', 201)), 422, 'validation_failed');
        $this->assertProblem($this->call('GET', '/v2/geocode', ['key' => self::KEY, 'actor' => $this->w->stranger]), 422, 'validation_failed');
        $this->assertSame(0, $this->counter('geocode', (string) $this->w->stranger));
        $this->assertSame([], $this->asked);
    }

    public function testActingKeyIsChargedToItsOwner(): void
    {
        $this->upstream();
        $key = ['key_type' => 'secret', 'scopes' => ['account'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->w->creator];
        $r = $this->call('GET', '/v2/geocode', ['key' => $key, 'query' => ['address' => '1 Test Way']]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(1, $this->counter('geocode', (string) $this->w->creator));
    }
}
