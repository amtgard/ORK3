<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/EventsReadFixture.php';

/**
 * R-22.2: the five GET …/heraldry routes (player, park, kingdom, unit, event), one shared handler.
 * Run `php tools/api-spec/build.php` first (assertBoundary reads the built spec).
 */
final class MediaReadTest extends ApiTestCase
{
    private const PUBLIC_KEY = ['key_type' => 'publishable', 'scopes' => ['players:read']];
    private const OPS = [
        'getPlayerHeraldry' => ['player', 'players', 'player_id', 'DIR_PLAYER_HERALDRY', 6],
        'getParkHeraldry' => ['park', 'parks', 'park_id', 'DIR_PARK_HERALDRY', 5],
        'getKingdomHeraldry' => ['kingdom', 'kingdoms', 'kingdom_id', 'DIR_KINGDOM_HERALDRY', 4],
        'getUnitHeraldry' => ['unit', 'units', 'unit_id', 'DIR_UNIT_HERALDRY', 5],
        'getEventHeraldry' => ['event', 'events', 'event_id', 'DIR_EVENT_HERALDRY', 5],
    ];

    private ApiFactsFixture $fx;
    private EventsReadFixture $w;
    private int $unit;
    /** @var list<string> heraldry files the test created */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->w = new EventsReadFixture($this->fx, $this->pdo);
        $this->unit = $this->fx->insert('unit', ['name' => $this->w->tag . ' Company', 'type' => 'Company']);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        if (isset($this->fx)) {
            $this->fx->cleanup();
        }
        parent::tearDown();
    }

    /** @return array<string,int> operation id => a fixture entity id */
    private function ids(): array
    {
        $w = $this->w;
        return ['getPlayerHeraldry' => $w->stranger, 'getParkHeraldry' => $w->park, 'getKingdomHeraldry' => $w->kingdom, 'getUnitHeraldry' => $this->unit, 'getEventHeraldry' => $w->published];
    }

    private function putFile(string $opId, int $id, string $ext = 'png'): string
    {
        [, , , $const, $pad] = self::OPS[$opId];
        $dir = constant($const);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $path = $dir . sprintf('%0' . $pad . 'd', $id) . '.' . $ext;
        file_put_contents($path, 'x');
        return $this->files[] = $path;
    }

    private function path(string $opId, int $id): string
    {
        [, $plural, ] = self::OPS[$opId];
        return "/v2/$plural/$id/heraldry";
    }

    public function testBoundaryCasesForAllFiveRoutes(): void
    {
        foreach (self::OPS as $opId => [, , $param]) {
            $this->assertBoundary($opId, [$param => $this->ids()[$opId]]);
        }
    }

    public function testAllFiveRoutesShareOneHandler(): void
    {
        $handlers = [];
        foreach (array_keys(self::OPS) as $opId) {
            $handlers[] = $this->compiledRoute($opId)['handler'];
        }
        $this->assertCount(1, array_unique(array_map('json_encode', $handlers)), 'one handler method serves every entity');
        $this->assertSame('getHeraldry', $handlers[0][1]);
    }

    public function testHasHeraldryFalseWithoutAFileAndTrueWithOne(): void
    {
        foreach ($this->ids() as $opId => $id) {
            $r = $this->call('GET', $this->path($opId, $id));
            $this->assertSame(200, $r->status, "$opId: " . $r->body);
            $this->assertMatchesSchema($r, 'HeraldryInfo');
            $this->assertSame(['has_heraldry' => false, 'url' => null], $this->json($r)['data'], $opId);

            $this->putFile($opId, $id);
            $d = $this->json($this->call('GET', $this->path($opId, $id)))['data'];
            $this->assertTrue($d['has_heraldry'], $opId);
            [, , , , $pad] = self::OPS[$opId];
            $this->assertMatchesRegularExpression('#/' . sprintf('%0' . $pad . 'd', $id) . '\.png\?v=\d+$#', $d['url'], $opId);
        }
    }

    public function testUnknownEntityIs404ForEveryRoute(): void
    {
        foreach (array_keys(self::OPS) as $opId) {
            $this->assertProblem($this->call('GET', $this->path($opId, 2147000000)), 404, 'not_found');
        }
    }

    public function testDraftEventHeraldryIs404UnlessTheCallerMaySeeTheDraft(): void
    {
        $w = $this->w;
        $this->putFile('getEventHeraldry', $w->draft);
        $path = $this->path('getEventHeraldry', $w->draft);
        $this->assertProblem($this->call('GET', $path), 404, 'not_found');
        $this->assertProblem($this->call('GET', $path, ['key' => self::PUBLIC_KEY]), 404, 'not_found');
        $this->assertProblem($this->call('GET', $path, ['key' => self::PUBLIC_KEY, 'actor' => $w->stranger]), 404, 'not_found');

        $r = $this->call('GET', $path, ['key' => self::PUBLIC_KEY, 'actor' => $w->creator]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertTrue($this->json($r)['data']['has_heraldry']);
        $this->assertSame('private, no-store', $this->header($r, 'Cache-Control'));
        $this->assertSame(200, $this->call('GET', $path, ['key' => self::PUBLIC_KEY, 'actor' => $w->admin])->status);
    }

    public function testRestrictedPlayerIsNotHidden(): void
    {
        $this->fx->updatePlayer($this->w->stranger, ['restricted' => 1]);
        $r = $this->call('GET', $this->path('getPlayerHeraldry', $this->w->stranger));
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertStringNotContainsString('Realsurname', (string) $r->body);
    }

    public function testPublicCachingAndRevalidation(): void
    {
        foreach ($this->ids() as $opId => $id) {
            $r = $this->call('GET', $this->path($opId, $id));
            $this->assertSame('public, max-age=300', $this->header($r, 'Cache-Control'), $opId);
            $etag = $this->header($r, 'ETag');
            $this->assertNotSame('', $etag, $opId);
            $this->assertSame(304, $this->call('GET', $this->path($opId, $id), ['headers' => ['If-None-Match' => $etag]])->status, $opId);
            $this->assertSame(200, $this->call('GET', $this->path($opId, $id), ['key' => self::PUBLIC_KEY])->status, $opId);
        }
    }

    public function testReadIsPure(): void
    {
        $dir = DIR_PLAYER_HERALDRY;
        $before = is_dir($dir) ? count(scandir($dir)) : 0;
        $this->call('GET', $this->path('getPlayerHeraldry', $this->w->stranger));
        $this->assertSame($before, is_dir($dir) ? count(scandir($dir)) : 0, 'reading creates no file');
    }
}
