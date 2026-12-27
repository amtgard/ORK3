<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/EventsReadFixture.php';

/**
 * GET /v2/heraldry/{owner_type}/{owner_id} for the five types.
 * Run `php tools/api-spec/build.php` first (assertBoundary reads the built spec).
 */
final class MediaReadTest extends ApiTestCase
{
    private const PUBLIC_KEY = ['key_type' => 'publishable', 'scopes' => ['players:read']];
    /** owner type => [heraldry folder constant, digits of the file name] */
    private const TYPES = [
        'player' => ['DIR_PLAYER_HERALDRY', 6],
        'park' => ['DIR_PARK_HERALDRY', 5],
        'kingdom' => ['DIR_KINGDOM_HERALDRY', 4],
        'unit' => ['DIR_UNIT_HERALDRY', 5],
        'event' => ['DIR_EVENT_HERALDRY', 5],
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

    /** @return array<string,int> owner type => a fixture entity id */
    private function ids(): array
    {
        $w = $this->w;
        return ['player' => $w->stranger, 'park' => $w->park, 'kingdom' => $w->kingdom, 'unit' => $this->unit, 'event' => $w->published];
    }

    private function putFile(string $type, int $id, string $ext = 'png'): string
    {
        [$const, $pad] = self::TYPES[$type];
        $dir = constant($const);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $path = $dir . sprintf('%0' . $pad . 'd', $id) . '.' . $ext;
        file_put_contents($path, 'x');
        return $this->files[] = $path;
    }

    private function path(string $type, int $id): string
    {
        return "/v2/heraldry/$type/$id";
    }

    public function testBoundaryCasesForEveryType(): void
    {
        foreach ($this->ids() as $type => $id) {
            $this->assertBoundary('getHeraldry', ['owner_type' => $type, 'owner_id' => $id]);
        }
    }

    public function testHasHeraldryFalseWithoutAFileAndTrueWithOne(): void
    {
        foreach ($this->ids() as $type => $id) {
            $r = $this->call('GET', $this->path($type, $id));
            $this->assertSame(200, $r->status, "$type: " . $r->body);
            $this->assertMatchesSchema($r, 'HeraldryInfo');
            $this->assertSame(['has_heraldry' => false, 'url' => null], $this->json($r)['data'], $type);

            $this->putFile($type, $id);
            $d = $this->json($this->call('GET', $this->path($type, $id)))['data'];
            $this->assertTrue($d['has_heraldry'], $type);
            [, $pad] = self::TYPES[$type];
            $this->assertMatchesRegularExpression('#/' . sprintf('%0' . $pad . 'd', $id) . '\.png\?v=\d+$#', $d['url'], $type);
        }
    }

    public function testUnknownEntityIs404ForEveryType(): void
    {
        foreach (array_keys(self::TYPES) as $type) {
            $this->assertProblem($this->call('GET', $this->path($type, 2147000000)), 404, 'not_found');
        }
        foreach (['survey', 'Player', 'players'] as $type) {
            $this->assertProblem($this->call('GET', $this->path($type, $this->ids()['player'])), 422, 'validation_failed');
        }
    }

    public function testDraftEventHeraldryIs404UnlessTheCallerMaySeeTheDraft(): void
    {
        $w = $this->w;
        $this->putFile('event', $w->draft);
        $path = $this->path('event', $w->draft);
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
        $r = $this->call('GET', $this->path('player', $this->w->stranger));
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertStringNotContainsString('Realsurname', (string) $r->body);
    }

    public function testPublicCachingAndRevalidation(): void
    {
        foreach ($this->ids() as $type => $id) {
            $r = $this->call('GET', $this->path($type, $id));
            $this->assertSame('public, max-age=300', $this->header($r, 'Cache-Control'), $type);
            $etag = $this->header($r, 'ETag');
            $this->assertNotSame('', $etag, $type);
            $this->assertSame(304, $this->call('GET', $this->path($type, $id), ['headers' => ['If-None-Match' => $etag]])->status, $type);
            $this->assertSame(200, $this->call('GET', $this->path($type, $id), ['key' => self::PUBLIC_KEY])->status, $type);
        }
    }

    public function testReadIsPure(): void
    {
        $dir = DIR_PLAYER_HERALDRY;
        $before = is_dir($dir) ? count(scandir($dir)) : 0;
        $this->call('GET', $this->path('player', $this->w->stranger));
        $this->assertSame($before, is_dir($dir) ? count(scandir($dir)) : 0, 'reading creates no file');
    }
}
