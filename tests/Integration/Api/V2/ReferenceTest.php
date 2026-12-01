<?php

declare(strict_types=1);

/** R-01: the public, cached reference-data routes through the real kernel (run `php tools/api-spec/build.php` first). */
final class ReferenceTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['players:read']];

    /** Every scope-public route: it answers 200 with and without a key, is cacheable, and 304s on If-None-Match. */
    private function assertPublicCacheable(string $path, string $schema, int $maxAge, array $query = []): array
    {
        $r = $this->call('GET', $path, ['query' => $query]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame('public, max-age=' . $maxAge, $this->header($r, 'Cache-Control'));
        $this->assertMatchesSchema($r, $schema);
        $etag = $this->header($r, 'ETag');
        $this->assertNotSame('', $etag);
        $this->assertSame(304, $this->call('GET', $path, ['query' => $query, 'headers' => ['If-None-Match' => $etag]])->status);
        $keyed = $this->call('GET', $path, ['query' => $query, 'key' => self::KEY]);
        $this->assertSame(200, $keyed->status);
        $this->assertSame($this->json($r)['data'], $this->json($keyed)['data'], 'a key changes nothing on a reference route');
        $body = $this->json($r);
        $this->assertSame(count($body['data']), $body['meta']['count'] ?? null);
        return $body['data'];
    }

    public function testAttendanceClasses(): void
    {
        $this->assertBoundary('listAttendanceClasses', []);
        $active = $this->assertPublicCacheable('/v2/reference/attendance-classes', 'AttendanceClass', 3600);
        $this->assertNotEmpty($active);
        foreach ($active as $row) {
            $this->assertTrue($row['active'], 'retired classes are left out by default');
        }
        $this->assertContains('Archer', array_column($active, 'name'));
        $all = $this->json($this->call('GET', '/v2/reference/attendance-classes', ['query' => ['include_inactive' => 'true']]))['data'];
        $this->assertGreaterThanOrEqual(count($active), count($all));
        $this->assertSame(422, $this->call('GET', '/v2/reference/attendance-classes', ['query' => ['include_inactive' => 'maybe']])->status);
    }

    public function testClassLevels(): void
    {
        $this->assertBoundary('listClassLevels', []);
        $rows = $this->assertPublicCacheable('/v2/reference/class-levels', 'ClassLevel', 86400);
        $this->assertSame([[1, 0], [2, 5], [3, 12], [4, 21], [5, 34], [6, 53]], array_map(static fn ($r) => [$r['level'], $r['credits_required']], $rows));
        // The thresholds are the ones the domain's own calculator applies.
        foreach ($rows as $r) {
            $this->assertSame($r['level'], \ClassLevel::computeClassLevel((float) $r['credits_required'])['Level']);
        }
    }

    public function testPronouns(): void
    {
        $this->assertBoundary('listPronouns', []);
        $rows = $this->assertPublicCacheable('/v2/reference/pronouns', 'Pronoun', 86400);
        $this->assertNotEmpty($rows);
        $ids = array_column($rows, 'pronoun_id');
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($sorted, $ids, 'id order');
        $this->assertCount(count($rows), array_unique($ids));
    }

    public function testPrideFlags(): void
    {
        $this->assertBoundary('listPrideFlags', []);
        $rows = $this->assertPublicCacheable('/v2/reference/pride-flags', 'PrideFlag', 86400);
        $source = require dirname(__DIR__, 4) . '/system/lib/ork3/pride_gradients.php';
        $this->assertSame(array_keys($source), array_column($rows, 'key'), 'display order of the source file');
        foreach ($rows as $r) {
            $this->assertNotEmpty($r['colors']);
            foreach ($r['colors'] as $c) {
                $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', $c);
            }
        }
    }

    public function testScheduleCategories(): void
    {
        $this->assertBoundary('listScheduleCategories', []);
        $rows = $this->assertPublicCacheable('/v2/reference/schedule-categories', 'ScheduleCategory', 86400);
        $this->assertSame(array_keys(\EventPlanning::ScheduleCategories()), array_column($rows, 'name'));
        $feast = $rows[array_search('Feast and Food', array_column($rows, 'name'), true)];
        $this->assertSame('feast', $feast['tag']);
        $this->assertContains('food', $feast['aliases']);
    }
}
