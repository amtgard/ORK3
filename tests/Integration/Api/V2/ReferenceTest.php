<?php

declare(strict_types=1);

/** The public, cached reference-data routes through the real kernel (run `php tools/api-spec/build.php` first). */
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

    // ---- R-01.2 ----

    public function testSurveyQuestionTypes(): void
    {
        $this->assertBoundary('listSurveyQuestionTypes', []);
        $rows = $this->assertPublicCacheable('/v2/reference/survey-question-types', 'SurveyQuestionType', 3600);
        $this->assertSame(\SurveyTypes::TYPES, array_column($rows, 'type'));
        $by = array_column($rows, null, 'type');
        $this->assertTrue($by['single']['answerable']);
        $this->assertTrue($by['single']['show_if_source']);
        $this->assertSame(['choice'], $by['single']['option_roles']);
        $this->assertSame(['row', 'column'], $by['matrix']['option_roles']);
        $this->assertFalse($by['section']['answerable']);
        $this->assertSame([], $by['section']['option_roles']);
    }

    public function testVotingRulesList(): void
    {
        $this->assertBoundary('listVotingRules', []);
        $rows = $this->assertPublicCacheable('/v2/reference/voting-rules', 'VotingRuleSet', 3600);
        $ids = array_column($rows, 'kingdom_id');
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($sorted, $ids);
        $this->assertEqualsCanonicalizing(\VotingRules::supportedKingdomIds(), $ids);
        $by = array_column($rows, null, 'kingdom_id');
        $this->assertSame('count', $by[14]['attendance_mode']);
        $this->assertTrue($by[14]['all_kingdoms']);
        $this->assertSame(180, $by[36]['days_window']);
        $this->assertSame('first_attendance', $by[10]['membership_mode']);
        $this->assertFalse($by[31]['province_mode']);
    }

    public function testKingdomVotingRules(): void
    {
        $this->assertBoundary('listVotingRules', [], null, ['kingdom_id' => 14]);
        // Kingdom 14 has a stored rule set. The sandbox may not hold it, so seed it with its own id and remove it after.
        $fx = new ApiFactsFixture($this->pdo);
        $seeded = false;
        try {
            if ((int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = 14')->fetchColumn() === 0) {
                $fx->insert('kingdom', ['kingdom_id' => 14, 'name' => 'R01 rules ' . bin2hex(random_bytes(3)), 'abbreviation' => 'R01', 'parent_kingdom_id' => 0, 'active' => 'Active']);
                $seeded = true;
            }
            $q = ['query' => ['kingdom_id' => 14]];
            $r = $this->call('GET', '/v2/reference/voting-rules', $q);
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertSame('public, max-age=3600', $this->header($r, 'Cache-Control'));
            $this->assertMatchesSchema($r, 'VotingRuleSet');
            $this->assertSame([14], array_column($this->json($r)['data'], 'kingdom_id'));
            $this->assertSame(7, $this->json($r)['data'][0]['attendance_required']);
            $this->assertSame(304, $this->call('GET', '/v2/reference/voting-rules', $q + ['headers' => ['If-None-Match' => $this->header($r, 'ETag')]])->status);
            $this->assertSame(200, $this->call('GET', '/v2/reference/voting-rules', $q + ['key' => self::KEY])->status);
        } finally {
            if ($seeded) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = 14');
            }
        }
        // An existing kingdom with no stored rule set lists nothing; an unknown one is a 404.
        try {
            $bare = $fx->insert('kingdom', ['name' => 'R01 bare ' . bin2hex(random_bytes(3)), 'abbreviation' => 'R01', 'parent_kingdom_id' => 0, 'active' => 'Active']);
            $this->assertNotContains($bare, \VotingRules::supportedKingdomIds());
            $r = $this->call('GET', '/v2/reference/voting-rules', ['query' => ['kingdom_id' => $bare]]);
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertSame([], $this->json($r)['data']);
        } finally {
            $fx->cleanup();
        }
        $this->assertProblem($this->call('GET', '/v2/reference/voting-rules', ['query' => ['kingdom_id' => 2147000000]]), 404, 'not_found');
        $this->assertSame(422, $this->call('GET', '/v2/reference/voting-rules', ['query' => ['kingdom_id' => 0]])->status);
    }

    public function testAwardCatalogue(): void
    {
        $this->assertBoundary('listAwards', []);
        $rows = $this->assertPublicCacheable('/v2/awards', 'Award', 3600);
        $this->assertNotEmpty($rows);
        $total = (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'award')->fetchColumn();
        $this->assertSame($total, count($rows), 'every catalogue row is listed');
        $ladder = $this->json($this->call('GET', '/v2/awards', ['query' => ['is_ladder' => 'true']]))['data'];
        $this->assertNotEmpty($ladder);
        foreach ($ladder as $a) {
            $this->assertTrue($a['is_ladder']);
        }
        $titles = $this->json($this->call('GET', '/v2/awards', ['query' => ['is_title' => 'true', 'is_ladder' => 'false']]))['data'];
        $this->assertNotEmpty($titles);
        foreach ($titles as $a) {
            $this->assertTrue($a['is_title']);
            $this->assertFalse($a['is_ladder']);
        }
        $this->assertSame(
            (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'award WHERE is_ladder = 0 AND is_title = 0')->fetchColumn(),
            count($this->json($this->call('GET', '/v2/awards', ['query' => ['is_ladder' => 'false', 'is_title' => 'false']]))['data'])
        );
        // peerage and officer_role are the enum spellings of the database values
        foreach ($rows as $a) {
            $this->assertMatchesRegularExpression('/^[a-z_]+$/', $a['peerage']);
            $this->assertMatchesRegularExpression('/^[a-z_]+$/', $a['officer_role']);
        }
        $this->assertSame(422, $this->call('GET', '/v2/awards', ['query' => ['is_ladder' => 'maybe']])->status);
    }
}
