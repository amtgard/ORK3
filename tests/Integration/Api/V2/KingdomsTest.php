<?php

declare(strict_types=1);

/**
 * R-02: the Kingdoms read routes through the real kernel and the compiled routes (run `php tools/api-spec/build.php`
 * first). Fixtures: a kingdom with a principality, an active and a retired park and a configuration that mixes
 * public and officer-only settings; a second kingdom with nothing in it; officers over each; a stranger and an admin.
 */
final class KingdomsTest extends ApiTestCase
{
    private const PUBLIC_KEY = ['key_type' => 'publishable', 'scopes' => ['players:read']];
    private const ORG_KEY = ['key_type' => 'secret', 'scopes' => ['org:write']];

    private ApiFactsFixture $fx;
    private string $tag;
    private int $kingdom;
    private int $principality;
    private int $emptyKingdom;
    private int $retiredKingdom;
    private int $park;
    private int $retiredPark;
    private int $officer;     // edit authority over $kingdom
    private int $farOfficer;  // edit authority over another kingdom
    private int $stranger;
    private int $admin;
    private int $monarch;
    private int $minister;
    /** @var array<string,int> kingdomaward ids by role: ladder, knight, custom, plain */
    private array $award = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->tag = 'KT' . bin2hex(random_bytes(3));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "{$this->tag} Realm", 'abbreviation' => 'KT', 'parent_kingdom_id' => 0, 'active' => 'Active', 'description' => 'A test realm.', 'url' => 'https://example.org/kt']);
        $this->principality = $this->fx->insert('kingdom', ['name' => "{$this->tag} Principality", 'abbreviation' => 'KP', 'parent_kingdom_id' => $this->kingdom, 'active' => 'Active']);
        $this->emptyKingdom = $this->fx->insert('kingdom', ['name' => "{$this->tag} Empty", 'abbreviation' => 'KE', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->retiredKingdom = $this->fx->insert('kingdom', ['name' => "{$this->tag} Retired", 'abbreviation' => 'KR', 'parent_kingdom_id' => 0, 'active' => 'Retired']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "{$this->tag} Park", 'abbreviation' => 'KTP', 'active' => 'Active']);
        $this->retiredPark = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "{$this->tag} Old Park", 'abbreviation' => 'KTO', 'active' => 'Retired']);

        $config = fn (string $key, mixed $value, string $type = 'fixed') => $this->fx->insert('configuration', [
            'type' => 'Kingdom', 'id' => $this->kingdom, 'key' => $key, 'value' => json_encode($value), 'var_type' => $type, 'user_setting' => 1, 'allowed_values' => 'null',
        ]);
        $config('AveragePeriod', ['Type' => 'week', 'Period' => 8]);
        $config('DuesPeriod', ['Type' => 'month', 'Period' => 3]);
        $config('AtlasColor', 'FE7569', 'color');
        $config('CountOnlineAttendance', '0');
        $config('QualTestReeveEnabled', '1');
        $config('DuesAmount', 77.77, 'number');            // officer only
        $config('KingdomDuesTake', 13.13, 'number');       // officer only
        $config('AttendanceWeeklyMinimum', 4242, 'number'); // officer only

        $plain = ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => ''];
        $this->stranger = $this->fx->player(['kingdom_id' => 0, 'park_id' => 0] + $plain);
        $this->officer = $this->fx->player(['kingdom_id' => $this->kingdom, 'park_id' => $this->park] + $plain);
        $this->farOfficer = $this->fx->player(['kingdom_id' => $this->emptyKingdom, 'park_id' => 0] + $plain);
        $this->admin = $this->fx->player(['kingdom_id' => $this->emptyKingdom, 'park_id' => 0] + $plain);
        $grant = fn (int $p, array $scope, string $role) => $this->fx->insert('authorization', $scope + ['mundane_id' => $p, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
        $grant($this->officer, ['kingdom_id' => $this->kingdom], 'edit');
        $grant($this->farOfficer, ['kingdom_id' => $this->emptyKingdom], 'edit');
        $grant($this->admin, [], 'admin');

        // park titles (one per class so the order is visible), officers and an award catalogue
        $this->fx->insert('parktitle', ['kingdom_id' => $this->kingdom, 'title' => 'Shire', 'class' => 10, 'minimumattendance' => 5, 'minimumcutoff' => 1, 'period' => 'month', 'period_length' => 6]);
        $this->fx->insert('parktitle', ['kingdom_id' => $this->kingdom, 'title' => 'Barony', 'class' => 20, 'minimumattendance' => 12, 'minimumcutoff' => 2, 'period' => 'week', 'period_length' => 26]);
        $this->monarch = $this->fx->player(['persona' => "{$this->tag} Monarch", 'given_name' => 'Rowena', 'surname' => 'Rch', 'email' => 'monarch@example.org', 'username' => "{$this->tag}-monarch-login", 'kingdom_id' => $this->kingdom, 'park_id' => $this->park] + $plain);
        $this->minister = $this->fx->player(['persona' => "{$this->tag} Minister", 'given_name' => 'Minnie', 'surname' => 'Ster', 'restricted' => 1, 'kingdom_id' => $this->kingdom, 'park_id' => $this->park] + $plain);
        $this->fx->insert('officer', ['kingdom_id' => $this->kingdom, 'park_id' => 0, 'mundane_id' => $this->minister, 'role' => 'Prime Minister', 'authorization_id' => 0]);
        $this->fx->insert('officer', ['kingdom_id' => $this->kingdom, 'park_id' => 0, 'mundane_id' => $this->monarch, 'role' => 'Monarch', 'authorization_id' => 0]);
        $awardId = fn (string $name) => (int) $this->pdo->query('SELECT award_id FROM ' . DB_PREFIX . "award WHERE name = '$name' LIMIT 1")->fetchColumn();
        $ka = fn (string $name, int $award, array $v = []) => $this->fx->insert('kingdomaward', $v + ['kingdom_id' => $this->kingdom, 'award_id' => $award, 'name' => "{$this->tag} $name", 'reign_limit' => 0, 'month_limit' => 0, 'is_title' => 0, 'title_class' => 0]);
        $this->award = [
            'ladder' => $ka('Order of the Test', $awardId('Order of the Rose'), ['reign_limit' => 3, 'month_limit' => 1]),
            'knight' => $ka('Knight of Tests', $awardId('Knight of the Flame'), ['is_title' => 1, 'title_class' => 20]),
            'custom' => $ka('Custom Thing', $awardId('Custom Award')),
        ];
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    private function get(string $path, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', $path, $opts);
    }

    private function ok(string $path, string $schema, array $opts = []): array
    {
        $r = $this->get($path, $opts);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, $schema);
        return $this->json($r);
    }

    // ---- boundary --------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $this->assertBoundary('listKingdoms', []);
        $this->assertBoundary('getKingdom', ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listKingdomConfiguration', ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listKingdomPrincipalities', ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listKingdomParks', ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listKingdomParkTitles', ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listKingdomOfficers', ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listKingdomAwards', ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listKingdomAwardOptions', ['kingdom_id' => $this->kingdom]);
    }

    // ---- GET /kingdoms ---------------------------------------------------------------------------------------

    public function testListFiltersByTextAndActiveState(): void
    {
        $body = $this->ok('/v2/kingdoms', 'KingdomSummary', ['query' => ['q' => $this->tag]]);
        $byId = array_column($body['data'], null, 'kingdom_id');
        $this->assertSame([$this->emptyKingdom, $this->principality, $this->kingdom], array_keys($byId), 'active only, ordered by name');
        $this->assertSame($this->kingdom, $byId[$this->principality]['parent_kingdom_id']);
        $this->assertNull($byId[$this->kingdom]['parent_kingdom_id']);
        $this->assertTrue($byId[$this->kingdom]['active']);

        $retired = $this->ok('/v2/kingdoms', 'KingdomSummary', ['query' => ['q' => $this->tag, 'active' => 'false']]);
        $this->assertSame([$this->retiredKingdom], array_column($retired['data'], 'kingdom_id'));
        $this->assertFalse($retired['data'][0]['active']);

        // the abbreviation matches too; the match ignores case
        $abbr = $this->ok('/v2/kingdoms', 'KingdomSummary', ['query' => ['q' => 'kp']]);
        $this->assertContains($this->principality, array_column($abbr['data'], 'kingdom_id'));
    }

    public function testListTreatsLikeWildcardsAsText(): void
    {
        $body = $this->ok('/v2/kingdoms', 'KingdomSummary', ['query' => ['q' => '%%']]);
        $this->assertSame([], $body['data']);
        $body = $this->ok('/v2/kingdoms', 'KingdomSummary', ['query' => ['q' => "{$this->tag}' OR 1=1 -- "]]);
        $this->assertSame([], $body['data']);
    }

    public function testListRejectsBadParameters(): void
    {
        $r = $this->get('/v2/kingdoms', ['query' => ['q' => 'x']]);
        $this->assertSame(422, $r->status);
        $this->assertContains('query.q', array_column($this->json($r)['errors'] ?? [], 'field'));
        $r = $this->get('/v2/kingdoms', ['query' => ['active' => 'maybe']]);
        $this->assertSame(422, $r->status);
        $this->assertSame(200, $this->get('/v2/kingdoms', ['query' => ['zz_unknown' => '1']])->status);
    }

    public function testListIsPubliclyCachedAndRevalidates(): void
    {
        $r = $this->get('/v2/kingdoms', ['query' => ['q' => $this->tag]]);
        $this->assertSame('public, max-age=300', $this->header($r, 'Cache-Control'));
        $etag = $this->header($r, 'ETag');
        $this->assertNotSame('', $etag);
        $this->assertSame(304, $this->get('/v2/kingdoms', ['query' => ['q' => $this->tag], 'headers' => ['If-None-Match' => $etag]])->status);
        $keyed = $this->get('/v2/kingdoms', ['key' => self::PUBLIC_KEY, 'query' => ['q' => $this->tag]]);
        $this->assertSame(200, $keyed->status);
    }

    // ---- GET /kingdoms/{kingdom_id} --------------------------------------------------------------------------

    public function testGetKingdomShowsOnlyTheAllowListedConfiguration(): void
    {
        $r = $this->get("/v2/kingdoms/{$this->kingdom}");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Kingdom');
        $d = $this->json($r)['data'];
        $this->assertSame("{$this->tag} Realm", $d['name']);
        $this->assertFalse($d['is_principality']);
        $this->assertSame('A test realm.', $d['description']);
        $this->assertSame('https://example.org/kt', $d['url']);
        $this->assertNull($d['heraldry_url']);
        $this->assertSame([
            'average_period_type' => 'week', 'average_period_length' => 8,
            'dues_period_type' => 'month', 'dues_period_length' => 3,
            'atlas_color' => 'FE7569',
            'count_online_attendance' => false, 'award_recs_public' => true,
            'qual_test_reeve_enabled' => true, 'qual_test_corpora_enabled' => false,
        ], $d['configuration']);
        // leak canary: the officer-only settings never appear, under any name
        foreach (['77.77', '13.13', '4242', 'DuesAmount', 'dues_amount', 'KingdomDuesTake', 'AttendanceWeeklyMinimum'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $r->body);
        }
        $this->assertSame('public, max-age=300', $this->header($r, 'Cache-Control'));
    }

    public function testAnOfficerSeesTheSamePublicKingdom(): void
    {
        $anon = $this->json($this->get("/v2/kingdoms/{$this->kingdom}"))['data'];
        $officer = $this->json($this->get("/v2/kingdoms/{$this->kingdom}", ['key' => self::PUBLIC_KEY, 'actor' => $this->officer]))['data'];
        $this->assertSame($anon, $officer);
    }

    public function testAKingdomWithoutSettingsGetsTheDefaults(): void
    {
        $d = $this->ok("/v2/kingdoms/{$this->emptyKingdom}", 'Kingdom')['data'];
        $this->assertSame([
            'average_period_type' => null, 'average_period_length' => null,
            'dues_period_type' => null, 'dues_period_length' => null,
            'atlas_color' => null,
            'count_online_attendance' => true, 'award_recs_public' => true,
            'qual_test_reeve_enabled' => false, 'qual_test_corpora_enabled' => false,
        ], $d['configuration']);
    }

    public function testAPrincipalityPointsAtItsParent(): void
    {
        $d = $this->ok("/v2/kingdoms/{$this->principality}", 'Kingdom')['data'];
        $this->assertTrue($d['is_principality']);
        $this->assertSame($this->kingdom, $d['parent_kingdom_id']);
        $retired = $this->ok("/v2/kingdoms/{$this->retiredKingdom}", 'Kingdom')['data'];
        $this->assertFalse($retired['active']);
    }

    public function testUnknownAndOutOfRangeKingdomIdsAre404(): void
    {
        foreach (['/v2/kingdoms/2147000000', '/v2/kingdoms/0', '/v2/kingdoms/4294967296'] as $path) {
            $this->assertProblem($this->get($path), 404, 'not_found');
        }
    }

    // ---- GET /kingdoms/{kingdom_id}/configuration ------------------------------------------------------------

    public function testOfficersSeeTheFullConfiguration(): void
    {
        foreach ([$this->officer, $this->admin] as $actor) {
            $r = $this->get("/v2/kingdoms/{$this->kingdom}/configuration", ['key' => self::ORG_KEY, 'actor' => $actor]);
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertMatchesSchema($r, 'KingdomConfiguration');
            $rows = array_column($this->json($r)['data'], null, 'key');
            $this->assertSame(['AtlasColor', 'AttendanceWeeklyMinimum', 'AveragePeriod', 'CountOnlineAttendance', 'DuesAmount', 'DuesPeriod', 'KingdomDuesTake', 'QualTestReeveEnabled'], array_keys($rows));
            $this->assertSame('77.77', $rows['DuesAmount']['value']);
            $this->assertSame('number', $rows['DuesAmount']['value_type']);
            $this->assertSame('{"Type":"week","Period":8}', $rows['AveragePeriod']['value']);
            $this->assertTrue($rows['AveragePeriod']['user_setting']);
            $this->assertStringContainsString('no-store', $this->header($r, 'Cache-Control'));
        }
    }

    public function testConfigurationRefusesEveryoneWithoutAuthorityOverTheKingdom(): void
    {
        foreach ([$this->stranger, $this->farOfficer] as $actor) {
            $this->assertProblem($this->get("/v2/kingdoms/{$this->kingdom}/configuration", ['key' => self::ORG_KEY, 'actor' => $actor]), 403, 'forbidden');
        }
        $r = $this->get('/v2/kingdoms/2147000000/configuration', ['key' => self::ORG_KEY, 'actor' => $this->officer]);
        $this->assertContains($r->status, [403, 404], (string) $r->body);
    }

    // ---- GET /kingdoms/{kingdom_id}/principalities -----------------------------------------------------------

    public function testPrincipalities(): void
    {
        $d = $this->ok("/v2/kingdoms/{$this->kingdom}/principalities", 'KingdomSummary')['data'];
        $this->assertCount(1, $d);
        $this->assertSame($this->principality, $d[0]['kingdom_id']);
        $this->assertSame('KP', $d[0]['abbreviation']);
        $this->assertSame($this->kingdom, $d[0]['parent_kingdom_id']);
        $this->assertSame([], $this->ok("/v2/kingdoms/{$this->emptyKingdom}/principalities", 'KingdomSummary')['data']);
        $this->assertProblem($this->get('/v2/kingdoms/2147000000/principalities'), 404, 'not_found');
    }

    // ---- GET /kingdoms/{kingdom_id}/parks --------------------------------------------------------------------

    public function testParksListActiveOnesAndRetiredOnRequest(): void
    {
        $d = $this->ok("/v2/kingdoms/{$this->kingdom}/parks", 'ParkSummary')['data'];
        $this->assertSame([$this->park], array_column($d, 'park_id'));
        $this->assertSame($this->kingdom, $d[0]['kingdom_id']);
        $this->assertSame("{$this->tag} Realm", $d[0]['kingdom_name']);
        $this->assertTrue($d[0]['active']);

        $all = $this->ok("/v2/kingdoms/{$this->kingdom}/parks", 'ParkSummary', ['query' => ['include_inactive' => 'true']])['data'];
        $byId = array_column($all, null, 'park_id');
        $this->assertEqualsCanonicalizing([$this->park, $this->retiredPark], array_keys($byId));
        $this->assertFalse($byId[$this->retiredPark]['active']);
    }

    public function testAKingdomWithoutParksListsNothing(): void
    {
        // Kingdom::GetParks answers status 4 for no rows (P2-32): an empty list after the kingdom is confirmed to exist.
        $r = $this->get("/v2/kingdoms/{$this->emptyKingdom}/parks");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([], $this->json($r)['data']);
        $this->assertSame(0, $this->json($r)['meta']['count']);
        $this->assertProblem($this->get('/v2/kingdoms/2147000000/parks'), 404, 'not_found');
    }

    public function testReadsLeaveTheConfigurationUntouched(): void
    {
        $count = fn () => (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "configuration WHERE type = 'Kingdom' AND id = {$this->kingdom}")->fetchColumn();
        $before = $count();
        $this->get("/v2/kingdoms/{$this->kingdom}");
        $this->get("/v2/kingdoms/{$this->kingdom}/parks");
        $this->assertSame($before, $count());
    }

    // ---- GET /kingdoms/{kingdom_id}/park-titles --------------------------------------------------------------

    public function testParkTitlesListHighestClassFirst(): void
    {
        $d = $this->ok("/v2/kingdoms/{$this->kingdom}/park-titles", 'KingdomParkTitle')['data'];
        $this->assertSame(['Barony', 'Shire'], array_column($d, 'title'));
        $this->assertSame(['class' => 20, 'minimum_attendance' => 12, 'minimum_cutoff' => 2, 'period' => 'week', 'period_length' => 26], array_diff_key($d[0], ['park_title_id' => 1, 'title' => 1]));
        $this->assertSame([], $this->ok("/v2/kingdoms/{$this->emptyKingdom}/park-titles", 'KingdomParkTitle')['data']);
        $this->assertProblem($this->get('/v2/kingdoms/2147000000/park-titles'), 404, 'not_found');
    }

    // ---- GET /kingdoms/{kingdom_id}/officers -----------------------------------------------------------------

    public function testOfficersShowPersonasToEveryoneAndNamesToOfficersOnly(): void
    {
        $r = $this->get("/v2/kingdoms/{$this->kingdom}/officers");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Officer');
        $d = $this->json($r)['data'];
        $this->assertSame(['monarch', 'prime_minister'], array_column($d, 'role'), 'in office order');
        $this->assertSame([$this->monarch, $this->minister], array_column($d, 'player_id'));
        $this->assertSame("{$this->tag} Monarch", $d[0]['persona']);
        $this->assertSame(['role', 'player_id', 'persona'], array_keys($d[0]));
        // leak canary: no real name, email or username in an anonymous answer, nested or not
        foreach (['Rowena', 'Rch', 'Minnie', 'Ster', 'monarch@example.org', 'monarch-login', 'email', 'username'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $r->body);
        }
        $this->assertStringContainsString('no-store', $this->header($r, 'Cache-Control'));
    }

    public function testStrangersAndOtherKingdomOfficersSeeNoNames(): void
    {
        foreach ([$this->stranger, $this->farOfficer, $this->monarch] as $actor) {
            $d = $this->json($this->get("/v2/kingdoms/{$this->kingdom}/officers", ['key' => self::PUBLIC_KEY, 'actor' => $actor]))['data'];
            $this->assertSame(['role', 'player_id', 'persona'], array_keys($d[0]), "actor $actor");
        }
    }

    public function testKingdomOfficersAndAdminsSeeTheRealNames(): void
    {
        foreach ([$this->officer, $this->admin] as $actor) {
            $r = $this->get("/v2/kingdoms/{$this->kingdom}/officers", ['key' => self::PUBLIC_KEY, 'actor' => $actor]);
            $this->assertMatchesSchema($r, 'Officer');
            $d = $this->json($r)['data'];
            $this->assertSame(['role', 'player_id', 'persona', 'given_name', 'surname'], array_keys($d[0]), "actor $actor");
            $this->assertSame(['Rowena', 'Rch'], [$d[0]['given_name'], $d[0]['surname']]);
            // a restricted player's names follow the same officer rule
            $this->assertSame(['Minnie', 'Ster'], [$d[1]['given_name'], $d[1]['surname']]);
            $this->assertStringNotContainsString('monarch@example.org', (string) $r->body);
            $this->assertStringNotContainsString('monarch-login', (string) $r->body);
        }
    }

    public function testAKingdomWithoutOfficersListsNothing(): void
    {
        $r = $this->get("/v2/kingdoms/{$this->emptyKingdom}/officers");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([], $this->json($r)['data']);
        $this->assertProblem($this->get('/v2/kingdoms/2147000000/officers'), 404, 'not_found');
    }

    // ---- GET /kingdoms/{kingdom_id}/awards -------------------------------------------------------------------

    public function testAwardCatalogue(): void
    {
        $r = $this->get("/v2/kingdoms/{$this->kingdom}/awards");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'KingdomAward');
        $byId = array_column($this->json($r)['data'], null, 'kingdom_award_id');
        $this->assertCount(3, $byId);
        $this->assertSame([$this->award['custom'], $this->award['knight'], $this->award['ladder']], array_keys($byId), 'plain awards, then titles, then ladders');
        $ladder = $byId[$this->award['ladder']];
        $this->assertSame(["{$this->tag} Order of the Test", 'Order of the Rose', 3, 1, true, false], [$ladder['name'], $ladder['award_name'], $ladder['reign_limit'], $ladder['month_limit'], $ladder['is_ladder'], $ladder['is_title']]);
        $knight = $byId[$this->award['knight']];
        $this->assertSame([true, 20, 'Knight', false], [$knight['is_title'], $knight['title_class'], $knight['peerage'], $knight['is_ladder']]);
        $this->assertNull($byId[$this->award['custom']]['peerage']);
        $this->assertNull($byId[$this->award['custom']]['officer_role']);
        $this->assertSame('public, max-age=300', $this->header($r, 'Cache-Control'));
    }

    public function testAwardFiltersDoNotOverwriteEachOther(): void
    {
        $ids = fn (array $q) => array_column($this->ok("/v2/kingdoms/{$this->kingdom}/awards", 'KingdomAward', ['query' => $q])['data'], 'kingdom_award_id');
        $this->assertSame([$this->award['ladder']], $ids(['is_ladder' => 'true']));
        $this->assertEqualsCanonicalizing([$this->award['knight'], $this->award['custom']], $ids(['is_ladder' => 'false']));
        $this->assertSame([$this->award['knight']], $ids(['is_title' => 'true']));
        $this->assertSame([], $ids(['is_ladder' => 'true', 'is_title' => 'true']));
        $this->assertSame([$this->award['custom']], $ids(['is_ladder' => 'false', 'is_title' => 'false']));
        $r = $this->get("/v2/kingdoms/{$this->kingdom}/awards", ['query' => ['is_ladder' => 'yes']]);
        $this->assertSame(422, $r->status);
        $this->assertContains('query.is_ladder', array_column($this->json($r)['errors'] ?? [], 'field'));
    }

    public function testAwardCatalogueOfAnotherKingdomIsNotMixedIn(): void
    {
        $this->assertSame([], $this->ok("/v2/kingdoms/{$this->emptyKingdom}/awards", 'KingdomAward')['data']);
        $this->assertProblem($this->get('/v2/kingdoms/2147000000/awards'), 404, 'not_found');
    }

    // ---- GET /kingdoms/{kingdom_id}/award-options ------------------------------------------------------------

    public function testAwardOptionsAreGroupedLikeThePickers(): void
    {
        $r = $this->get("/v2/kingdoms/{$this->kingdom}/award-options");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'KingdomAwardOptionGroup');
        $groups = array_column($this->json($r)['data'], null, 'label');
        $this->assertSame(['Ladder Awards', 'Knighthoods', 'Custom'], array_keys($groups));
        $this->assertSame([$this->award['ladder']], array_column($groups['Ladder Awards']['items'], 'kingdom_award_id'));
        $this->assertTrue($groups['Ladder Awards']['items'][0]['is_ladder']);
        $this->assertSame([$this->award['knight']], array_column($groups['Knighthoods']['items'], 'kingdom_award_id'));
        $this->assertTrue($groups['Custom']['standalone']);
        $this->assertFalse($groups['Knighthoods']['standalone']);
        $this->assertSame('public, max-age=300', $this->header($r, 'Cache-Control'));
        $this->assertStringNotContainsString('<option', (string) $r->body);
    }

    public function testAKingdomWithoutAwardsHasNoOptionGroups(): void
    {
        $r = $this->get("/v2/kingdoms/{$this->emptyKingdom}/award-options");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([], $this->json($r)['data']);
        $this->assertProblem($this->get('/v2/kingdoms/2147000000/award-options'), 404, 'not_found');
    }

    public function testCatalogueReadsWriteNothing(): void
    {
        $count = fn () => (int) $this->pdo->query('SELECT (SELECT COUNT(*) FROM ' . DB_PREFIX . "kingdomaward WHERE kingdom_id = {$this->kingdom}) + (SELECT COUNT(*) FROM " . DB_PREFIX . "officer WHERE kingdom_id = {$this->kingdom}) + (SELECT COUNT(*) FROM " . DB_PREFIX . "parktitle WHERE kingdom_id = {$this->kingdom})")->fetchColumn();
        $before = $count();
        foreach (['park-titles', 'officers', 'awards', 'award-options'] as $leaf) {
            $this->get("/v2/kingdoms/{$this->kingdom}/$leaf");
        }
        $this->assertSame($before, $count());
    }
}
