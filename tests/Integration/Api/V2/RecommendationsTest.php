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
    private int $stranger;
    private int $pubOfficer;
    private int $privOfficer;
    private int $farOfficer;
    private int $admin;
    private int $pubAward;
    private int $privAward;
    /** @var array<string,int> */
    private array $rec = [];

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
        $this->rec['pubAnon'] = $r($this->pubRecipient, $this->pubAward, 2, "{$this->tag} ANON-REASON", '2026-10-01', ['mask_giver' => 1]);
        $this->rec['pubDismissed'] = $r($this->pubRecipient, $this->pubAward, 7, "{$this->tag} DISMISSED-REASON", '2026-09-01', ['deleted_at' => '2026-11-20 10:00:00', 'deleted_by' => $this->pubOfficer]);
        $this->rec['priv'] = $r($this->privRecipient, $this->privAward, 3, "{$this->tag} PRIVATE-REASON", '2026-11-02');
        $this->rec['privAnon'] = $r($this->privRecipient, $this->privAward, 4, "{$this->tag} PRIVANON-REASON", '2026-11-03', ['mask_giver' => 1, 'deleted_at' => '2026-11-21 10:00:00', 'deleted_by' => $this->privOfficer]);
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
    }

    // ---- GET /recommendations: the kingdom gate ---------------------------------------------------------------

    public function testPublicKingdomListsVisibleRecommendationsToAnAnonymousKey(): void
    {
        $body = $this->ok('/v2/recommendations', 'RecommendationGroup', ['kingdom_id' => $this->pubKingdom]);
        $this->assertSame([$this->rec['pub'], $this->rec['pubAnon']], self::recIds($body));
        $raw = json_encode($body);
        $this->assertStringNotContainsString('HIDDEN-REASON', $raw, 'a Monarchy Only reason never leaks to the public');
        $this->assertStringNotContainsString('DISMISSED-REASON', $raw);
        $this->assertStringContainsString('PUBLIC-REASON', $raw);
        // officer-tier triage fields are absent for an anonymous caller
        $this->assertArrayNotHasKey('is_snoozed', $body['data'][0]);
        $this->assertArrayNotHasKey('is_snoozed', $body['data'][0]['members'][0]);
    }

    public function testAnonymousRecommenderIsMaskedForEveryoneButAnAdmin(): void
    {
        foreach ([[null, self::KEY], [$this->stranger, self::KEY], [$this->pubOfficer, self::KEY], [$this->admin, self::KEY]] as [$actor, $key]) {
            $body = $this->ok('/v2/recommendations', 'RecommendationGroup', ['kingdom_id' => $this->pubKingdom], $actor, $key);
            $anon = $this->member($body, $this->rec['pubAnon']);
            $this->assertTrue($anon['is_anonymous']);
            $this->assertNull($anon['recommended_by_id'], 'masked for actor ' . var_export($actor, true));
            $this->assertNull($anon['recommended_by_persona']);
        }
        // an admin key without admin:read is capped at officer (G-17); with it the recommender is shown
        $body = $this->ok('/v2/recommendations', 'RecommendationGroup', ['kingdom_id' => $this->pubKingdom], $this->admin, self::ADMIN_KEY);
        $this->assertSame($this->author, $this->member($body, $this->rec['pubAnon'])['recommended_by_id']);
        $this->assertSame($this->author, $this->member($body, $this->rec['pub'])['recommended_by_id']);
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
        $park = $this->ok('/v2/recommendations', 'RecommendationGroup', ['park_id' => $this->pubPark]);
        $this->assertSame([$this->rec['pub'], $this->rec['pubAnon']], self::recIds($park));
        $player = $this->ok('/v2/recommendations', 'RecommendationGroup', ['player_id' => $this->pubRecipient]);
        $this->assertSame([$this->rec['pub'], $this->rec['pubAnon']], self::recIds($player));
        $this->assertSame([$this->rec['pub']], $player['data'][0]['recommendation_ids'], 'newest group first');
        $officer = $this->ok('/v2/recommendations', 'RecommendationGroup', ['player_id' => $this->pubRecipient], $this->pubOfficer);
        $this->assertContains($this->rec['pubHidden'], self::recIds($officer));
    }

    public function testScopeValidationAndUnknownIds(): void
    {
        foreach ([[], ['kingdom_id' => $this->pubKingdom, 'park_id' => $this->pubPark]] as $q) {
            $r = $this->get('/v2/recommendations', $q);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertSame('query.kingdom_id', $this->json($r)['errors'][0]['field']);
        }
        $this->assertProblem($this->get('/v2/recommendations', ['kingdom_id' => 2147000000]), 404, 'not_found');
        $this->assertProblem($this->get('/v2/recommendations', ['park_id' => 2147000000]), 404, 'not_found');
        $this->assertProblem($this->get('/v2/recommendations', ['player_id' => 2147000000]), 404, 'not_found');
        $this->assertProblem($this->get('/v2/recommendations', ['kingdom_id' => $this->pubKingdom], null, self::NO_SCOPE_KEY), 403, 'insufficient_scope');
        $this->assertProblem($this->get('/v2/recommendations', ['kingdom_id' => $this->pubKingdom, 'limit' => 201]), 422, 'validation_failed');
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
        $this->assertSame($this->author, $adm['data'][0]['recommended_by_id']);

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
