<?php

declare(strict_types=1);

/**
 * R-15: the Recommendations read routes through the real kernel and the compiled routes (run
 * `php tools/api-spec/build.php` first).
 *
 * Fixtures: a PUBLIC kingdom (no AwardRecsPublic row: the default) and a PRIVATE kingdom (AwardRecsPublic = 0), each
 * with a park and a recipient. In each kingdom: a public recommendation, a kingdom-level Monarchy Only one, an
 * anonymous one and a dismissed one. Viewers: the author, a stranger, an officer with create authority over each
 * kingdom, an officer of a third kingdom, and an admin.
 */
final class RecommendationsTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['recommendations:read']];
    private const ADMIN_KEY = ['key_type' => 'secret', 'scopes' => ['recommendations:read', 'admin:read']];
    private const NO_SCOPE_KEY = ['key_type' => 'secret', 'scopes' => ['players:read']];

    private ApiFactsFixture $fx;
    private string $tag;
    private int $pubKingdom;
    private int $privKingdom;
    private int $farKingdom;
    private int $pubPark;
    private int $privPark;
    private int $pubRecipient;
    private int $privRecipient;
    private int $author;
    private int $secret;      // the anonymous recommender: canary persona, real name and username
    private int $stranger;
    private int $pubOfficer;
    private int $privOfficer;
    private int $farOfficer;
    private int $admin;
    private int $pubAward;
    private int $privAward;
    /** @var array<string,int> */
    private array $rec = [];
    /** @var array<string,int> */
    private array $sec = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->tag = 'RT' . bin2hex(random_bytes(3));
        $k = fn (string $n) => $this->fx->insert('kingdom', ['name' => "{$this->tag} $n", 'abbreviation' => 'RT', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->pubKingdom = $k('Open');
        $this->privKingdom = $k('Closed');
        $this->farKingdom = $k('Far');
        $this->fx->insert('configuration', ['type' => 'Kingdom', 'id' => $this->privKingdom, 'key' => 'AwardRecsPublic', 'value' => json_encode('0'), 'var_type' => 'fixed', 'user_setting' => 1, 'allowed_values' => 'null']);
        $this->pubPark = $this->fx->insert('park', ['kingdom_id' => $this->pubKingdom, 'name' => "{$this->tag} Open Park", 'abbreviation' => 'ROP', 'active' => 'Active']);
        $this->privPark = $this->fx->insert('park', ['kingdom_id' => $this->privKingdom, 'name' => "{$this->tag} Closed Park", 'abbreviation' => 'RCP', 'active' => 'Active']);

        $plain = ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => ''];
        $p = fn (string $n, int $kid, int $pid) => $this->fx->player(['persona' => "{$this->tag} $n", 'kingdom_id' => $kid, 'park_id' => $pid] + $plain);
        $this->pubRecipient = $p('Pub Recipient', $this->pubKingdom, $this->pubPark);
        $this->privRecipient = $p('Priv Recipient', $this->privKingdom, $this->privPark);
        $this->author = $p('Author', $this->pubKingdom, $this->pubPark);
        $this->stranger = $p('Stranger', $this->farKingdom, 0);
        $this->secret = $this->fx->player(['persona' => "{$this->tag} SECRETANON", 'given_name' => 'Zebulon', 'surname' => 'Quillfeather', 'kingdom_id' => $this->pubKingdom, 'park_id' => $this->pubPark] + $plain);
        $this->pubOfficer = $p('Pub Officer', $this->pubKingdom, 0);
        $this->privOfficer = $p('Priv Officer', $this->privKingdom, 0);
        $this->farOfficer = $p('Far Officer', $this->farKingdom, 0);
        $this->admin = $p('Admin', $this->farKingdom, 0);
        $grant = fn (int $pl, array $scope, string $role) => $this->fx->insert('authorization', $scope + ['mundane_id' => $pl, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
        $grant($this->pubOfficer, ['kingdom_id' => $this->pubKingdom], 'create');
        $grant($this->privOfficer, ['kingdom_id' => $this->privKingdom], 'create');
        $grant($this->farOfficer, ['kingdom_id' => $this->farKingdom], 'create');
        $grant($this->admin, [], 'admin');

        $awardId = (int) $this->pdo->query('SELECT award_id FROM ' . DB_PREFIX . "award WHERE name = 'Order of the Rose' LIMIT 1")->fetchColumn();
        $ka = fn (int $kid, string $n) => $this->fx->insert('kingdomaward', ['kingdom_id' => $kid, 'award_id' => $awardId, 'name' => "{$this->tag} $n", 'reign_limit' => 0, 'month_limit' => 0, 'is_title' => 0, 'title_class' => 0]);
        $this->pubAward = $ka($this->pubKingdom, 'Open Rose');
        $this->privAward = $ka($this->privKingdom, 'Closed Rose');

        $r = fn (int $who, int $kaid, int $rank, string $reason, string $date, array $v = []) => $this->fx->insert('recommendations', $v + [
            'mundane_id' => $who, 'kingdomaward_id' => $kaid, 'award_id' => $awardId, 'rank' => $rank, 'recommended_by_id' => $this->author,
            'date_recommended' => $date, 'mask_giver' => 0, 'reason' => $reason, 'monarchy_only' => 0, 'passed_to_local' => 0,
        ]);
        // Public kingdom: dates chosen so the hidden one sorts between the two visible groups (newest first).
        $this->rec['pub'] = $r($this->pubRecipient, $this->pubAward, 3, "{$this->tag} PUBLIC-REASON", '2026-11-01');
        $this->rec['pubHidden'] = $r($this->pubRecipient, $this->pubAward, 5, "{$this->tag} HIDDEN-REASON", '2026-10-15', ['monarchy_only' => 2]);
        $this->rec['pubAnon'] = $r($this->pubRecipient, $this->pubAward, 2, "{$this->tag} ANON-REASON", '2026-10-01', ['mask_giver' => 1, 'recommended_by_id' => $this->secret]);
        $this->rec['pubDismissed'] = $r($this->pubRecipient, $this->pubAward, 7, "{$this->tag} DISMISSED-REASON", '2026-09-01', ['deleted_at' => '2026-11-20 10:00:00', 'deleted_by' => $this->pubOfficer]);
        $this->rec['priv'] = $r($this->privRecipient, $this->privAward, 3, "{$this->tag} PRIVATE-REASON", '2026-11-02');
        $this->rec['privAnon'] = $r($this->privRecipient, $this->privAward, 4, "{$this->tag} PRIVANON-REASON", '2026-11-03', ['mask_giver' => 1, 'recommended_by_id' => $this->secret, 'deleted_at' => '2026-11-21 10:00:00', 'deleted_by' => $this->privOfficer]);
        $sec = fn (int $rec, int $who, string $notes) => $this->fx->insert('recommendation_seconds', ['recommendations_id' => $rec, 'supporter_mundane_id' => $who, 'notes' => $notes, 'created_at' => '2026-11-05 12:00:00']);
        $this->sec['pub'] = $sec($this->rec['pub'], $this->pubOfficer, "{$this->tag} PUB-SECOND");
        $this->sec['pubHidden'] = $sec($this->rec['pubHidden'], $this->pubOfficer, "{$this->tag} HIDDEN-SECOND");
        $this->sec['priv'] = $sec($this->rec['priv'], $this->privOfficer, "{$this->tag} PRIV-SECOND");
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    private function get(string $path, array $query = [], ?int $actor = null, array $key = self::KEY): \Ork\Api\Kernel\Response
    {
        $opts = ['query' => $query, 'key' => $key];
        if ($actor !== null) {
            $opts['actor'] = $actor;
        }
        return $this->call('GET', $path, $opts);
    }

    private function ok(string $path, string $schema, array $query = [], ?int $actor = null, array $key = self::KEY): array
    {
        $r = $this->get($path, $query, $actor, $key);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, $schema);
        return $this->json($r);
    }

    /** @return list<int> member recommendation ids across the page */
    private static function recIds(array $body): array
    {
        $ids = [];
        foreach ($body['data'] as $g) {
            foreach ($g['recommendation_ids'] as $id) {
                $ids[] = $id;
            }
        }
        sort($ids);
        return $ids;
    }

    // ---- boundary --------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $this->assertBoundary('listRecommendations', [], null, ['kingdom_id' => $this->pubKingdom]);
        $this->assertBoundary('getRecommendationsCount', [], null, ['kingdom_id' => $this->pubKingdom]);
        $this->assertBoundary('listRecommendationsDeleted', [], null, ['scope_type' => 'kingdom', 'scope_id' => $this->pubKingdom]);
        $this->assertBoundary('listRecommendationsPeers', [], null, ['player_id' => $this->pubRecipient, 'kingdom_award_id' => $this->pubAward]);
        $this->assertBoundary('getRecommendation', ['recommendation_id' => $this->rec['pub']]);
        $this->assertBoundary('listRecommendationSeconds', ['recommendation_id' => $this->rec['pub']]);
        $this->assertBoundary('getRecommendationsExportCsv', [], null, ['kingdom_id' => $this->pubKingdom]);
    }

    // ---- GET /recommendations: the kingdom gate ---------------------------------------------------------------

    public function testPublicKingdomListsVisibleRecommendationsToAnySignedInPlayer(): void
    {
        // Public means public to signed-in players, as on the website: a key alone is not enough.
        $this->assertProblem($this->get('/v2/recommendations', ['kingdom_id' => $this->pubKingdom]), 401, 'actor_required');
        $body = $this->ok('/v2/recommendations', 'RecommendationGroup', ['kingdom_id' => $this->pubKingdom], $this->stranger);
        $this->assertSame([$this->rec['pub'], $this->rec['pubAnon']], self::recIds($body));
        $raw = json_encode($body);
        $this->assertStringNotContainsString('HIDDEN-REASON', $raw, 'a Monarchy Only reason never leaks to the public');
        $this->assertStringNotContainsString('DISMISSED-REASON', $raw);
        $this->assertStringContainsString('PUBLIC-REASON', $raw);
        // officer-tier fields are absent for a plain player
        $this->assertStringNotContainsString('passed_to_local', $raw);
        $this->assertArrayNotHasKey('is_snoozed', $body['data'][0]);
        $this->assertArrayNotHasKey('is_snoozed', $body['data'][0]['members'][0]);
        $officer = $this->ok('/v2/recommendations', 'RecommendationGroup', ['kingdom_id' => $this->pubKingdom], $this->pubOfficer)['data'][0];
        $this->assertFalse($officer['passed_to_local']);
        $this->assertFalse($officer['members'][0]['passed_to_local']);
    }

    public function testAnonymousRecommenderNeverLeaksBelowTheAdminTier(): void
    {
        $username = (string) $this->pdo->query('SELECT username FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $this->secret)->fetchColumn();
        $canaries = ['SECRETANON', 'Zebulon', 'Quillfeather', $username, '"recommended_by_id":' . $this->secret . ','];
        $routes = [
            'list' => ['/v2/recommendations', ['kingdom_id' => $this->pubKingdom]],
            'player' => ['/v2/recommendations', ['player_id' => $this->pubRecipient]],
            'get' => ['/v2/recommendations/' . $this->rec['pubAnon'], []],
            'peers' => ['/v2/recommendations/peers', ['player_id' => $this->pubRecipient, 'kingdom_award_id' => $this->pubAward, 'rank' => 2]],
            'export' => ['/v2/recommendations/export.csv', ['kingdom_id' => $this->pubKingdom]],
            'deleted' => ['/v2/recommendations/deleted', ['scope_type' => 'kingdom', 'scope_id' => $this->privKingdom]],
        ];
        $tiers = [
            'anonymous key' => [null, self::KEY],
            'stranger' => [$this->stranger, self::KEY],
            'recipient' => [$this->pubRecipient, self::KEY],
            'public kingdom officer' => [$this->pubOfficer, self::KEY],
            'private kingdom officer' => [$this->privOfficer, self::KEY],
            'admin without admin:read' => [$this->admin, self::KEY],
        ];
        $served = [];
        foreach ($tiers as $tier => [$actor, $key]) {
            foreach ($routes as $name => [$path, $q]) {
                $r = $this->get($path, $q, $actor, $key);
                $raw = $r->emit !== null ? $this->streamBody($r) : (string) $r->body;
                foreach ($canaries as $c) {
                    $this->assertStringNotContainsString($c, $raw, "$name leaks the anonymous recommender to $tier");
                }
                if ($r->status === 200) {
                    $served[$name] = true;
                }
            }
        }
        $this->assertSame(array_keys($routes), array_keys(array_intersect_key(array_fill_keys(array_keys($routes), true), $served)), 'every route answered 200 to some tier below admin');

        // the admin tier (admin:read) sees the recommender
        $body = $this->ok('/v2/recommendations', 'RecommendationGroup', ['kingdom_id' => $this->pubKingdom], $this->admin, self::ADMIN_KEY);
        $this->assertSame($this->secret, $this->member($body, $this->rec['pubAnon'])['recommended_by_id']);
        $this->assertSame("{$this->tag} SECRETANON", $this->member($body, $this->rec['pubAnon'])['recommended_by_persona']);
        $this->assertSame($this->author, $this->member($body, $this->rec['pub'])['recommended_by_id']);
        $this->assertStringContainsString('SECRETANON', $this->streamBody($this->get('/v2/recommendations/export.csv', ['kingdom_id' => $this->pubKingdom], $this->admin, self::ADMIN_KEY)));
        $anon = $this->member($this->ok('/v2/recommendations', 'RecommendationGroup', ['kingdom_id' => $this->pubKingdom], $this->stranger), $this->rec['pubAnon']);
        $this->assertTrue($anon['is_anonymous']);
        $this->assertNull($anon['recommended_by_id']);
        $this->assertNull($anon['recommended_by_persona']);
    }

    public function testPrivatePrincipalityInTheParentRollupNeedsAParentOfficer(): void
    {
        $prin = $this->fx->insert('kingdom', ['name' => "{$this->tag} Principality", 'abbreviation' => 'RT', 'parent_kingdom_id' => $this->pubKingdom, 'active' => 'Active']);
        $cfg = fn (int $kid, string $key, string $v) => $this->fx->insert('configuration', ['type' => 'Kingdom', 'id' => $kid, 'key' => $key, 'value' => json_encode($v), 'var_type' => 'fixed', 'user_setting' => 1, 'allowed_values' => 'null']);
        $cfg($this->pubKingdom, 'IncludePrincipalityInStatistics', '1');
        $cfg($prin, 'AwardRecsPublic', '0');
        $prinPark = $this->fx->insert('park', ['kingdom_id' => $prin, 'name' => "{$this->tag} Prin Park", 'abbreviation' => 'RPP', 'active' => 'Active']);
        $who = $this->fx->player(['persona' => "{$this->tag} Prin Recipient", 'kingdom_id' => $prin, 'park_id' => $prinPark, 'has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => '']);
        $awardId = (int) $this->pdo->query('SELECT award_id FROM ' . DB_PREFIX . 'kingdomaward WHERE kingdomaward_id = ' . $this->pubAward)->fetchColumn();
        $prinRec = $this->fx->insert('recommendations', ['mundane_id' => $who, 'kingdomaward_id' => $this->pubAward, 'award_id' => $awardId, 'rank' => 1,
            'recommended_by_id' => $this->author, 'date_recommended' => '2026-11-04', 'mask_giver' => 0, 'reason' => "{$this->tag} PRINC-PRIVATE"]);

        $q = ['kingdom_id' => $this->pubKingdom];
        $r = $this->get('/v2/recommendations', $q);
        $this->assertProblem($r, 401, 'actor_required');
        foreach ([$this->stranger, $this->farOfficer, $this->privOfficer] as $actor) {
            $r = $this->get('/v2/recommendations', $q, $actor);
            $this->assertProblem($r, 403, 'forbidden');
            $this->assertStringNotContainsString('PRINC-PRIVATE', (string) $r->body);
        }
        foreach ([$this->pubOfficer, $this->admin] as $actor) {
            $this->assertContains($prinRec, self::recIds($this->ok('/v2/recommendations', 'RecommendationGroup', $q, $actor)), 'the parent officer sees the rolled-up principality');
        }
        // the count follows the same rule: a stranger falls back to their own recommendations
        $this->assertSame(['kingdom_id' => $this->pubKingdom, 'count' => 0, 'mine_only' => true], $this->ok('/v2/recommendations/count', 'RecommendationCount', $q, $this->stranger)['data']);
        $this->assertFalse($this->ok('/v2/recommendations/count', 'RecommendationCount', $q, $this->pubOfficer)['data']['mine_only']);
        // the principality itself, asked for directly, is gated exactly as before; the parent's own parks stay public
        $this->assertProblem($this->get('/v2/recommendations', ['kingdom_id' => $prin]), 401, 'actor_required');
        $this->assertProblem($this->get('/v2/recommendations', ['kingdom_id' => $prin], $this->stranger), 403, 'forbidden');
        $this->assertSame([$prinRec], self::recIds($this->ok('/v2/recommendations', 'RecommendationGroup', ['kingdom_id' => $prin], $this->pubOfficer)));
        $this->assertSame([$this->rec['pub'], $this->rec['pubAnon']], self::recIds($this->ok('/v2/recommendations', 'RecommendationGroup', ['park_id' => $this->pubPark], $this->stranger)));
    }

    public function testMonarchyOnlyRecommendationIsListedToTheKingdomOfficerOnly(): void
    {
        foreach ([$this->stranger, $this->farOfficer, $this->pubRecipient] as $actor) {
            $body = $this->ok('/v2/recommendations', 'RecommendationGroup', ['kingdom_id' => $this->pubKingdom], $actor);
            $this->assertNotContains($this->rec['pubHidden'], self::recIds($body));
            $this->assertStringNotContainsString('HIDDEN-REASON', json_encode($body));
        }
        $body = $this->ok('/v2/recommendations', 'RecommendationGroup', ['kingdom_id' => $this->pubKingdom], $this->pubOfficer);
        $this->assertContains($this->rec['pubHidden'], self::recIds($body));
        $this->assertSame('kingdom', $this->member($body, $this->rec['pubHidden'])['monarchy_only']);
        $this->assertArrayHasKey('is_snoozed', $body['data'][0], 'officer tier for the recipient\'s kingdom officer');
        // the author always sees their own hidden recommendation
        $this->assertContains($this->rec['pubHidden'], self::recIds($this->ok('/v2/recommendations', 'RecommendationGroup', ['kingdom_id' => $this->pubKingdom], $this->author)));
    }

    public function testPrivateKingdomNeedsAnOfficer(): void
    {
        $q = ['kingdom_id' => $this->privKingdom];
        $this->assertProblem($this->get('/v2/recommendations', $q), 401, 'actor_required');
        $this->assertProblem($this->get('/v2/recommendations', $q, $this->stranger), 403, 'forbidden');
        $this->assertProblem($this->get('/v2/recommendations', $q, $this->farOfficer), 403, 'forbidden');
        $this->assertProblem($this->get('/v2/recommendations', $q, $this->pubOfficer), 403, 'forbidden');
        $this->assertProblem($this->get('/v2/recommendations', $q, $this->privRecipient), 403, 'forbidden');
        foreach ([$this->privOfficer, $this->admin] as $actor) {
            $body = $this->ok('/v2/recommendations', 'RecommendationGroup', $q, $actor);
            $this->assertSame([$this->rec['priv']], self::recIds($body));
        }
    }

    public function testPrivateKingdomGateCoversParkAndPlayerScopes(): void
    {
        foreach ([['park_id' => $this->privPark], ['player_id' => $this->privRecipient]] as $q) {
            $this->assertProblem($this->get('/v2/recommendations', $q), 401, 'actor_required');
            // a fact reference was read: a refused actor gets 404, exactly as for an unknown id
            $this->assertProblem($this->get('/v2/recommendations', $q, $this->stranger), 404, 'not_found');
            $this->assertProblem($this->get('/v2/recommendations', $q, $this->farOfficer), 404, 'not_found');
            $body = $this->ok('/v2/recommendations', 'RecommendationGroup', $q, $this->privOfficer);
            $this->assertSame([$this->rec['priv']], self::recIds($body));
            $this->assertStringNotContainsString('PRIVATE-REASON', (string) $this->get('/v2/recommendations', $q, $this->stranger)->body);
        }
    }

    public function testParkAndPlayerScopesOfAPublicKingdom(): void
    {
        $park = $this->ok('/v2/recommendations', 'RecommendationGroup', ['park_id' => $this->pubPark], $this->stranger);
        $this->assertSame([$this->rec['pub'], $this->rec['pubAnon']], self::recIds($park));
        $player = $this->ok('/v2/recommendations', 'RecommendationGroup', ['player_id' => $this->pubRecipient], $this->stranger);
        $this->assertSame([$this->rec['pub'], $this->rec['pubAnon']], self::recIds($player));
        $this->assertSame([$this->rec['pub']], $player['data'][0]['recommendation_ids'], 'newest group first');
        $officer = $this->ok('/v2/recommendations', 'RecommendationGroup', ['player_id' => $this->pubRecipient], $this->pubOfficer);
        $this->assertContains($this->rec['pubHidden'], self::recIds($officer));
    }

    public function testScopeValidationAndUnknownIds(): void
    {
        foreach ([[], ['kingdom_id' => $this->pubKingdom, 'park_id' => $this->pubPark]] as $q) {
            $r = $this->get('/v2/recommendations', $q, $this->stranger);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertSame('query.kingdom_id', $this->json($r)['errors'][0]['field']);
        }
        $this->assertProblem($this->get('/v2/recommendations', ['kingdom_id' => 2147000000], $this->stranger), 404, 'not_found');
        $this->assertProblem($this->get('/v2/recommendations', ['park_id' => 2147000000], $this->stranger), 404, 'not_found');
        $this->assertProblem($this->get('/v2/recommendations', ['player_id' => 2147000000], $this->stranger), 404, 'not_found');
        $this->assertProblem($this->get('/v2/recommendations', ['kingdom_id' => $this->pubKingdom], $this->stranger, self::NO_SCOPE_KEY), 403, 'insufficient_scope');
        $this->assertProblem($this->get('/v2/recommendations', ['kingdom_id' => $this->pubKingdom, 'limit' => 201], $this->stranger), 422, 'validation_failed');
    }

    public function testDismissedRecommendationsNeedAnOfficer(): void
    {
        $q = ['kingdom_id' => $this->pubKingdom, 'include_dismissed' => 'true'];
        $this->assertProblem($this->get('/v2/recommendations', $q), 401, 'actor_required');
        $this->assertProblem($this->get('/v2/recommendations', $q, $this->stranger), 403, 'forbidden');
        $body = $this->ok('/v2/recommendations', 'RecommendationGroup', $q, $this->pubOfficer);
        $this->assertContains($this->rec['pubDismissed'], self::recIds($body));
        $m = $this->member($body, $this->rec['pubDismissed']);
        $this->assertTrue($m['is_dismissed']);
        $this->assertSame('2026-11-20T', substr((string) $m['dismissed_at'], 0, 11));
    }

    // ---- paging and the cursor --------------------------------------------------------------------------------

    public function testPagesNeverCarryAHiddenRow(): void
    {
        foreach ([['kingdom_id' => $this->pubKingdom], ['player_id' => $this->pubRecipient]] as $scope) {
            $seen = [];
            $cursor = null;
            $pages = 0;
            do {
                $q = $scope + ['limit' => 1] + ($cursor === null ? [] : ['cursor' => $cursor]);
                $body = $this->ok('/v2/recommendations', 'RecommendationGroup', $q, $this->stranger);
                $seen = array_merge($seen, self::recIds($body));
                $cursor = $body['meta']['next_cursor'];
                if ($cursor !== null) {
                    // signed, not encrypted: the payload is readable, and holds only an offset
                    $json = (string) base64_decode(strtr($cursor, '-_', '+/') . str_repeat('=', (4 - strlen($cursor) % 4) % 4));
                    $this->assertStringNotContainsString((string) $this->rec['pubHidden'], $json);
                    $this->assertMatchesRegularExpression('/"p":\{"offset":\d+\}/', $json);
                }
            } while ($cursor !== null && ++$pages < 10);
            sort($seen);
            $this->assertSame([$this->rec['pub'], $this->rec['pubAnon']], $seen, json_encode($scope));
        }
    }

    public function testCursorIsBoundToTheViewerAndTheScope(): void
    {
        $first = $this->ok('/v2/recommendations', 'RecommendationGroup', ['kingdom_id' => $this->pubKingdom, 'limit' => 1], $this->stranger);
        $cursor = $first['meta']['next_cursor'];
        $this->assertIsString($cursor);
        $this->assertProblem($this->get('/v2/recommendations', ['kingdom_id' => $this->pubKingdom, 'limit' => 1, 'cursor' => $cursor], $this->pubOfficer), 400, 'invalid_cursor');
        $this->assertProblem($this->get('/v2/recommendations', ['park_id' => $this->pubPark, 'limit' => 1, 'cursor' => $cursor], $this->stranger), 400, 'invalid_cursor');
        $this->assertProblem($this->get('/v2/recommendations', ['kingdom_id' => $this->pubKingdom, 'limit' => 1, 'cursor' => $cursor . 'x'], $this->stranger), 400, 'invalid_cursor');
    }

    // ---- /recommendations/count -------------------------------------------------------------------------------

    public function testCountFollowsTheKingdomSetting(): void
    {
        $this->assertProblem($this->get('/v2/recommendations/count', ['kingdom_id' => $this->pubKingdom]), 401, 'actor_required');
        $c = $this->ok('/v2/recommendations/count', 'RecommendationCount', ['kingdom_id' => $this->pubKingdom], $this->stranger)['data'];
        $this->assertSame(['kingdom_id' => $this->pubKingdom, 'count' => 2, 'mine_only' => false], $c);
        $this->assertSame(3, $this->ok('/v2/recommendations/count', 'RecommendationCount', ['kingdom_id' => $this->pubKingdom], $this->pubOfficer)['data']['count']);

        $s = $this->ok('/v2/recommendations/count', 'RecommendationCount', ['kingdom_id' => $this->privKingdom], $this->stranger)['data'];
        $this->assertSame(['kingdom_id' => $this->privKingdom, 'count' => 0, 'mine_only' => true], $s);
        $a = $this->ok('/v2/recommendations/count', 'RecommendationCount', ['kingdom_id' => $this->privKingdom], $this->author)['data'];
        $this->assertSame(['kingdom_id' => $this->privKingdom, 'count' => 1, 'mine_only' => true], $a, 'own live recommendations only');
        $o = $this->ok('/v2/recommendations/count', 'RecommendationCount', ['kingdom_id' => $this->privKingdom], $this->privOfficer)['data'];
        $this->assertSame(['kingdom_id' => $this->privKingdom, 'count' => 1, 'mine_only' => false], $o);
        $this->assertProblem($this->get('/v2/recommendations/count', ['kingdom_id' => 2147000000], $this->stranger), 404, 'not_found');
    }

    // ---- /recommendations/deleted -----------------------------------------------------------------------------

    public function testDeletedIsForScopeOfficers(): void
    {
        $q = ['scope_type' => 'kingdom', 'scope_id' => $this->privKingdom];
        $this->assertProblem($this->get('/v2/recommendations/deleted', $q), 401, 'actor_required');
        $this->assertProblem($this->get('/v2/recommendations/deleted', $q, $this->stranger), 403, 'forbidden');
        $this->assertProblem($this->get('/v2/recommendations/deleted', $q, $this->farOfficer), 403, 'forbidden');
        $this->assertProblem($this->get('/v2/recommendations/deleted', $q, $this->pubOfficer), 403, 'forbidden');
        $body = $this->ok('/v2/recommendations/deleted', 'RecommendationDismissal', $q, $this->privOfficer);
        $this->assertSame([$this->rec['privAnon']], array_column($body['data'], 'recommendation_id'));
        $row = $body['data'][0];
        $this->assertTrue($row['is_anonymous']);
        $this->assertNull($row['recommended_by_id'], 'the domain does not mask; the handler does');
        $this->assertNull($row['recommended_by_persona']);
        $this->assertSame($this->privOfficer, $row['dismissed_by_id']);
        $adm = $this->ok('/v2/recommendations/deleted', 'RecommendationDismissal', $q, $this->admin, self::ADMIN_KEY);
        $this->assertSame($this->secret, $adm['data'][0]['recommended_by_id']);

        $park = $this->ok('/v2/recommendations/deleted', 'RecommendationDismissal', ['scope_type' => 'park', 'scope_id' => $this->pubPark], $this->pubOfficer);
        $this->assertSame([$this->rec['pubDismissed']], array_column($park['data'], 'recommendation_id'));
        $this->assertProblem($this->get('/v2/recommendations/deleted', ['scope_type' => 'park', 'scope_id' => 2147000000], $this->pubOfficer), 404, 'not_found');
        $this->assertProblem($this->get('/v2/recommendations/deleted', ['scope_type' => 'unit', 'scope_id' => 1], $this->pubOfficer), 422, 'validation_failed');
    }

    // ---- /recommendations/peers -------------------------------------------------------------------------------

    public function testPeersHideMonarchyOnlyAndAnonymousRecommenders(): void
    {
        $q = fn (int $rank) => ['player_id' => $this->pubRecipient, 'kingdom_award_id' => $this->pubAward, 'rank' => $rank];
        $this->assertProblem($this->get('/v2/recommendations/peers', $q(3)), 401, 'actor_required');
        $one = $this->ok('/v2/recommendations/peers', 'RecommendationPeer', $q(3), $this->stranger);
        $this->assertSame([['date_recommended' => '2026-11-01', 'is_anonymous' => false, 'recommended_by_persona' => "{$this->tag} Author"]], $one['data']);
        $this->assertSame(1, $one['meta']['count']);
        $this->assertSame([], $this->ok('/v2/recommendations/peers', 'RecommendationPeer', $q(3), $this->author)['data'], 'the caller\'s own are left out');
        $anon = $this->ok('/v2/recommendations/peers', 'RecommendationPeer', $q(2), $this->stranger)['data'];
        $this->assertSame([['date_recommended' => '2026-10-01', 'is_anonymous' => true, 'recommended_by_persona' => null]], $anon);
        $this->assertSame([], $this->ok('/v2/recommendations/peers', 'RecommendationPeer', $q(5), $this->stranger)['data'], 'Monarchy Only stays hidden');
        $this->assertCount(1, $this->ok('/v2/recommendations/peers', 'RecommendationPeer', $q(5), $this->pubOfficer)['data']);
    }

    // ---- /recommendations/{recommendation_id} -----------------------------------------------------------------

    public function testGetFollowsMonarchyOnlyAndTheKingdomGate(): void
    {
        $path = fn (string $k) => '/v2/recommendations/' . $this->rec[$k];
        $this->assertProblem($this->get($path('pub')), 401, 'actor_required');
        $d = $this->ok($path('pub'), 'Recommendation', [], $this->stranger)['data'];
        $this->assertSame($this->rec['pub'], $d['recommendation_id']);
        $this->assertSame($this->pubRecipient, $d['player_id']);
        $this->assertSame($this->author, $d['recommended_by_id']);
        $this->assertSame(1, $d['seconds_count']);
        $this->assertSame('2026-11-01', $d['date_recommended']);
        $this->assertArrayNotHasKey('is_snoozed', $d);

        // Monarchy Only: 404 (never 403) for everyone it is not meant for, the recipient included
        foreach ([$this->stranger, $this->farOfficer, $this->privOfficer, $this->pubRecipient] as $actor) {
            $r = $this->get($path('pubHidden'), [], $actor);
            $this->assertProblem($r, 404, 'not_found');
            $this->assertStringNotContainsString('HIDDEN-REASON', (string) $r->body);
        }
        $this->assertSame('kingdom', $this->ok($path('pubHidden'), 'Recommendation', [], $this->pubOfficer)['data']['monarchy_only']);
        $this->ok($path('pubHidden'), 'Recommendation', [], $this->author);

        // private kingdom: officers with create authority, admins and the author only
        foreach ([$this->stranger, $this->farOfficer, $this->pubOfficer, $this->privRecipient] as $actor) {
            $r = $this->get($path('priv'), [], $actor);
            $this->assertProblem($r, 404, 'not_found');
            $this->assertStringNotContainsString('PRIVATE-REASON', (string) $r->body);
        }
        foreach ([$this->privOfficer, $this->admin, $this->author] as $actor) {
            $this->assertSame($this->rec['priv'], $this->ok($path('priv'), 'Recommendation', [], $actor)['data']['recommendation_id']);
        }

        // anonymous recommender masked except for an admin with admin:read
        $this->assertNull($this->ok($path('pubAnon'), 'Recommendation', [], $this->pubOfficer)['data']['recommended_by_id']);
        $this->assertSame($this->secret, $this->ok($path('pubAnon'), 'Recommendation', [], $this->admin, self::ADMIN_KEY)['data']['recommended_by_id']);

        // dismissed and unknown: 404 for an officer too
        $this->assertProblem($this->get($path('pubDismissed'), [], $this->pubOfficer), 404, 'not_found');
        $this->assertProblem($this->get('/v2/recommendations/2147000000', [], $this->admin, self::ADMIN_KEY), 404, 'not_found');
        $this->assertProblem($this->get($path('pub'), [], $this->stranger, self::NO_SCOPE_KEY), 403, 'insufficient_scope');
    }

    // ---- /recommendations/{recommendation_id}/seconds ---------------------------------------------------------

    public function testSecondsOnlyAfterTheParentIsVisible(): void
    {
        $path = fn (string $k) => '/v2/recommendations/' . $this->rec[$k] . '/seconds';
        $this->assertProblem($this->get($path('pub')), 401, 'actor_required');
        $body = $this->ok($path('pub'), 'RecommendationSecond', [], $this->stranger);
        $this->assertSame([$this->sec['pub']], array_column($body['data'], 'second_id'));
        $this->assertSame($this->pubOfficer, $body['data'][0]['supporter_id']);
        $this->assertSame("{$this->tag} PUB-SECOND", $body['data'][0]['notes']);
        $this->assertSame('2026-11-05T12:00:00Z', $body['data'][0]['created_at']); // stored by the database clock, so already UTC
        $this->assertSame(1, $body['meta']['count']);

        foreach ([[$path('pubHidden'), 'HIDDEN-SECOND', [$this->stranger, $this->farOfficer]], [$path('priv'), 'PRIV-SECOND', [$this->stranger, $this->farOfficer, $this->pubOfficer]]] as [$p, $canary, $refused]) {
            foreach ($refused as $actor) {
                $r = $this->get($p, [], $actor);
                $this->assertProblem($r, 404, 'not_found');
                $this->assertStringNotContainsString($canary, (string) $r->body);
            }
        }
        $this->assertSame([$this->sec['pubHidden']], array_column($this->ok($path('pubHidden'), 'RecommendationSecond', [], $this->pubOfficer)['data'], 'second_id'));
        $this->assertSame([$this->sec['priv']], array_column($this->ok($path('priv'), 'RecommendationSecond', [], $this->privOfficer)['data'], 'second_id'));
        $this->assertProblem($this->get($path('pubDismissed'), [], $this->pubOfficer), 404, 'not_found');
        $this->assertProblem($this->get('/v2/recommendations/2147000000/seconds', [], $this->stranger), 404, 'not_found');

        // a suspended recipient's recommendation is not live: 404 on both routes, for an officer too, and no notes leak
        $this->fx->updatePlayer($this->pubRecipient, ['suspended' => 1]);
        foreach ([$this->stranger, $this->pubOfficer] as $actor) {
            $this->assertProblem($this->get('/v2/recommendations/' . $this->rec['pub'], [], $actor), 404, 'not_found');
            $r = $this->get($path('pub'), [], $actor);
            $this->assertProblem($r, 404, 'not_found');
            $this->assertStringNotContainsString('PUB-SECOND', (string) $r->body);
        }
    }

    // ---- /recommendations/export.csv --------------------------------------------------------------------------

    public function testExportIsForCourtOfficersAndEscapesFormulas(): void
    {
        $awardId = (int) $this->pdo->query('SELECT award_id FROM ' . DB_PREFIX . 'kingdomaward WHERE kingdomaward_id = ' . $this->pubAward)->fetchColumn();
        $evil = $this->fx->player(['persona' => '@evil ' . $this->tag, 'kingdom_id' => $this->pubKingdom, 'park_id' => $this->pubPark, 'has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => '']);
        foreach (['=HYPERLINK("http://x/?"&A1,"y")', '+1+1', '-2+3', "\tTAB", "\n=LF", "\u{FF1D}1+1", "\u{FF0B}2", "\u{FF0D}3", "\u{FF20}at"] as $i => $reason) {
            $this->fx->insert('recommendations', ['mundane_id' => $evil, 'kingdomaward_id' => $this->pubAward, 'award_id' => $awardId, 'rank' => 1 + $i,
                'recommended_by_id' => $this->author, 'date_recommended' => sprintf('2026-08-%02d', 1 + $i), 'mask_giver' => 0, 'reason' => $reason]);
        }
        $q = ['kingdom_id' => $this->pubKingdom];
        $this->assertProblem($this->get('/v2/recommendations/export.csv', $q), 401, 'actor_required');
        foreach ([$this->stranger, $this->farOfficer, $this->privOfficer, $this->pubRecipient] as $actor) {
            $this->assertProblem($this->get('/v2/recommendations/export.csv', $q, $actor), 403, 'forbidden');
        }
        $this->assertProblem($this->get('/v2/recommendations/export.csv', ['kingdom_id' => 2147000000], $this->pubOfficer), 404, 'not_found');

        $r = $this->get('/v2/recommendations/export.csv', $q, $this->pubOfficer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertStringStartsWith('text/csv', $this->header($r, 'Content-Type'));
        $this->assertStringContainsString('attachment; filename="recommendations-kingdom-' . $this->pubKingdom . '-', $this->header($r, 'Content-Disposition'));
        $csv = $this->streamBody($r);
        $this->assertStringStartsWith("\xEF\xBB\xBFRecipient,Park,Award", $csv);
        $fh = fopen('php://memory', 'w+');
        fwrite($fh, substr($csv, 3));
        rewind($fh);
        $cells = [];
        while (($row = fgetcsv($fh, null, ',', '"', '')) !== false) {
            $cells = array_merge($cells, array_map('strval', $row));
        }
        fclose($fh);
        foreach (['\'=HYPERLINK("http://x/?"&A1,"y")', "'+1+1", "'-2+3", "'@evil {$this->tag}", "'\tTAB", "'\n=LF", "'\u{FF1D}1+1", "'\u{FF0B}2", "'\u{FF0D}3", "'\u{FF20}at"] as $want) {
            $this->assertContains($want, $cells);
        }
        foreach ($cells as $c) {
            $this->assertSame(0, preg_match('/^[=+\-@\t\r\n\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]/u', $c), 'unescaped formula cell: ' . $c);
        }
        // per viewer and never cached: an officer's export must not sit in a shared or browser cache
        $this->assertSame('private, no-store', $this->header($r, 'Cache-Control'));
        $this->assertStringContainsString('HIDDEN-REASON', $csv, 'the kingdom officer sees Monarchy Only rows');
        $this->assertStringNotContainsString('DISMISSED-REASON', $csv);
        $this->assertStringContainsString('Anonymous', $csv);
        $this->assertStringContainsString('Kingdom', $csv, 'the Monarchy Only column is filled');

        // the sensitive-read audit tags the export by its operation id (P2-37)
        $st = $this->pdo->prepare('SELECT operation, actor_mundane_id FROM ' . DB_PREFIX . 'api_audit WHERE request_id = ?');
        $st->execute([$this->lastRequest->requestId]);
        $this->assertSame(['operation' => 'getRecommendationsExportCsv', 'actor_mundane_id' => $this->pubOfficer], array_map(fn ($v) => is_numeric($v) ? (int) $v : $v, (array) $st->fetch(PDO::FETCH_ASSOC)));

        // a park export by a stranger to that park: refused; by the kingdom officer: the park's rows only
        $this->assertProblem($this->get('/v2/recommendations/export.csv', ['park_id' => $this->privPark], $this->pubOfficer), 403, 'forbidden');
        $park = $this->streamBody($this->get('/v2/recommendations/export.csv', ['park_id' => $this->privPark], $this->privOfficer));
        $this->assertStringContainsString("{$this->tag} Priv Recipient", $park);
        $this->assertStringNotContainsString("{$this->tag} Pub Recipient", $park);
    }

    private function streamBody(\Ork\Api\Kernel\Response $r): string
    {
        $this->assertNotNull($r->emit, 'a stream response');
        ob_start();
        ($r->emit)();
        return (string) ob_get_clean();
    }

    private function member(array $body, int $recId): array
    {
        foreach ($body['data'] as $g) {
            foreach ($g['members'] as $m) {
                if ($m['recommendation_id'] === $recId) {
                    return $m;
                }
            }
        }
        $this->fail("recommendation $recId is not listed");
    }
}
