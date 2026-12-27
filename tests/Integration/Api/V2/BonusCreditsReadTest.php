<?php

declare(strict_types=1);

/**
 * R-19 (Bonus credits, reads), through the real kernel and the compiled routes (run `php tools/api-spec/build.php`
 * first). The BonusCredit readers take no actor and check nothing (ruling P2-07), so every route here goes through an
 * ApiDataBonusCredits wrapper: the tests below are the NEGATIVE test of each wrapper (a cross-tenant actor is refused
 * 403, a stranger is refused 403) plus the happy path of each authority tier. Two kingdoms are seeded so "the other
 * kingdom's officer" is always a real, powerful, wrong-tenant actor.
 */
final class BonusCreditsReadTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['credits:read']];

    private ApiFactsFixture $fx;
    private string $tag;
    private int $kingdom;
    private int $park;
    private int $park2;       // a second park of $kingdom
    private int $farKingdom;
    private int $farPark;
    private int $admin;
    private int $definer;     // CREATE on $kingdom
    private int $editor;      // EDIT on $kingdom
    private int $granterAll;  // granter row, every credit of $kingdom
    private int $granterOne;  // granter row for $catLive only
    private int $parkOfficer; // EDIT on $park
    private int $farDefiner;  // CREATE on $farKingdom
    private int $farOfficer;  // EDIT on $farPark
    private int $stranger;
    private int $target;      // home $park
    private int $other;       // home $park2
    private int $farPlayer;   // home $farPark
    private int $catLive;
    private int $catArchived;
    private int $catOrk;
    private int $catFar;
    private int $creditTarget;
    private int $creditOther;
    private int $creditRevoked;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->tag = bin2hex(random_bytes(2));
        $t = $this->tag;
        $fx = $this->fx;
        $this->kingdom = $fx->insert('kingdom', ['name' => "BCK$t", 'abbreviation' => 'BK', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "BCpark$t", 'abbreviation' => 'BP', 'active' => 'Active']);
        $this->park2 = $fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "BCpark2$t", 'abbreviation' => 'B2', 'active' => 'Active']);
        $this->farKingdom = $fx->insert('kingdom', ['name' => "BCfar$t", 'abbreviation' => 'BF', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->farPark = $fx->insert('park', ['kingdom_id' => $this->farKingdom, 'name' => "BCfarpark$t", 'abbreviation' => 'BF', 'active' => 'Active']);

        $plain = ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => ''];
        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park] + $plain;
        $far = ['kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark] + $plain;
        $this->admin = $fx->player($far);
        $this->definer = $fx->player($home);
        $this->editor = $fx->player($home);
        $this->granterAll = $fx->player($home);
        $this->granterOne = $fx->player($home);
        $this->parkOfficer = $fx->player($home);
        $this->farDefiner = $fx->player($far);
        $this->farOfficer = $fx->player($far);
        $this->stranger = $fx->player(['kingdom_id' => 0, 'park_id' => 0] + $plain);
        $this->target = $fx->player(['persona' => "Target$t"] + $home);
        $this->other = $fx->player(['persona' => "Other$t", 'park_id' => $this->park2] + $home);
        $this->farPlayer = $fx->player(['persona' => "FarPlayer$t"] + $far);

        $grant = fn (int $p, array $scope, string $role) => $fx->insert('authorization', $scope + ['mundane_id' => $p, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
        $grant($this->admin, [], 'admin');
        $grant($this->definer, ['kingdom_id' => $this->kingdom], 'create');
        $grant($this->editor, ['kingdom_id' => $this->kingdom], 'edit');
        $grant($this->parkOfficer, ['park_id' => $this->park], 'edit');
        $grant($this->farDefiner, ['kingdom_id' => $this->farKingdom], 'create');
        $grant($this->farOfficer, ['park_id' => $this->farPark], 'edit');

        $cat = fn (array $o) => $fx->insert('bonus_credit_category', $o + [
            'scope_type' => 'kingdom', 'scope_id' => $this->kingdom, 'description' => '', 'default_credits' => 1.0, 'repeatable' => 0,
            'source_type' => 'manual', 'source_id' => 0, 'created_by' => $this->definer, 'created_at' => '2026-10-14 09:30:00',
        ]);
        $this->catLive = $cat(['name' => "Live$t"]);
        $this->catArchived = $cat(['name' => "Archived$t", 'archived_at' => '2026-11-01 00:00:00']);
        $this->catOrk = $cat(['name' => "Ork$t", 'scope_type' => 'ork', 'scope_id' => 0]);
        $this->catFar = $cat(['name' => "Far$t", 'scope_id' => $this->farKingdom]);
        $fx->insert('bonus_credit_granter', ['kingdom_id' => $this->kingdom, 'mundane_id' => $this->granterAll, 'category_id' => 0, 'added_by' => $this->definer, 'added_at' => '2026-11-01 00:00:00']);
        $fx->insert('bonus_credit_granter', ['kingdom_id' => $this->kingdom, 'mundane_id' => $this->granterOne, 'category_id' => $this->catLive, 'added_by' => $this->definer, 'added_at' => '2026-11-01 00:00:00']);

        $credit = fn (int $player, int $cat, array $o = []) => $fx->insert('bonus_credit', $o + [
            'mundane_id' => $player, 'category_id' => $cat, 'class_id' => 1, 'credits' => 0.5, 'credit_date' => '2026-11-02',
            'note' => "Note$t", 'granted_by' => $this->definer, 'granted_at' => '2026-11-02 20:15:00', 'revoke_note' => '',
        ]);
        $this->creditTarget = $credit($this->target, $this->catLive);
        $this->creditOther = $credit($this->other, $this->catLive);
        $this->creditRevoked = $credit($this->target, $this->catLive, ['revoked_at' => '2026-11-03 00:00:00', 'revoked_by' => $this->definer, 'revoke_note' => "Why$t"]);
        $credit($this->farPlayer, $this->catFar);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    private function get(string $path, ?int $actor = null, array $query = []): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', $path, ['key' => self::KEY, 'query' => $query] + ($actor !== null ? ['actor' => $actor] : []));
    }

    /** @return list<int> */
    private function ids(\Ork\Api\Kernel\Response $r, string $field): array
    {
        return array_map('intval', array_column($this->json($r)['data'], $field));
    }

    // ---- boundary ----------------------------------------------------------------------------------------------

    public function testBoundaryCasesDispatch1(): void
    {
        $this->assertBoundary('listBonusCreditCategories', [], null, ['scope_type' => 'ork']);
        $this->assertBoundary('listBonusCreditCategoryCredits', ['bonus_credit_category_id' => $this->catLive]);
        $this->assertBoundary('getBonusCreditCategoryAllowance', ['bonus_credit_category_id' => $this->catLive], null, ['player_id' => $this->target]);
    }

    // ---- read_categories ---------------------------------------------------------------------------------------

    public function testCategoriesOrkIsAdminOnly(): void
    {
        $r = $this->get('/v2/bonus-credit-categories', $this->admin, ['scope_type' => 'ork']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'BonusCreditCategory');
        $ids = $this->ids($r, 'bonus_credit_category_id');
        $this->assertContains($this->catOrk, $ids);
        $this->assertNotContains($this->catLive, $ids);
        $ork = array_column($this->json($r)['data'], null, 'bonus_credit_category_id')[$this->catOrk];
        $this->assertNull($ork['scope_id'], 'scope id 0 is null');
        $this->assertNull($ork['source_id']);
        $this->assertSame('manual', $ork['source_type']);
        // The wrong-tenant negatives: every officer but an ORK admin, including a kingdom CREATE holder, is refused.
        foreach ([$this->definer, $this->farDefiner, $this->editor, $this->parkOfficer, $this->stranger] as $actor) {
            $this->assertProblem($this->get('/v2/bonus-credit-categories', $actor, ['scope_type' => 'ork']), 403, 'forbidden');
        }
    }

    public function testCategoriesKingdomTiers(): void
    {
        $q = ['scope_type' => 'kingdom', 'scope_id' => $this->kingdom];
        // CREATE: defines, so may list archived ones.
        $r = $this->get('/v2/bonus-credit-categories', $this->definer, $q);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([$this->catLive], array_values(array_intersect($this->ids($r, 'bonus_credit_category_id'), [$this->catLive, $this->catArchived])));
        $r = $this->get('/v2/bonus-credit-categories', $this->definer, $q + ['archived' => 'true']);
        $this->assertEqualsCanonicalizing([$this->catLive, $this->catArchived], array_values(array_intersect($this->ids($r, 'bonus_credit_category_id'), [$this->catLive, $this->catArchived])));
        $archived = array_column($this->json($r)['data'], null, 'bonus_credit_category_id')[$this->catArchived];
        $this->assertSame('2026-11-01T00:00:00Z', $archived['archived_at']);
        // EDIT grants but does not define: the archived flag is ignored, as on the website (controller line 50).
        $r = $this->get('/v2/bonus-credit-categories', $this->editor, $q + ['archived' => 'true']);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertNotContains($this->catArchived, $this->ids($r, 'bonus_credit_category_id'));
        $this->assertContains($this->catLive, $this->ids($r, 'bonus_credit_category_id'));
        // A granter row for every credit sees the live one; a per-credit granter sees only theirs; neither sees another kingdom's.
        $this->assertContains($this->catLive, $this->ids($this->get('/v2/bonus-credit-categories', $this->granterAll, $q), 'bonus_credit_category_id'));
        $this->assertSame([$this->catLive], $this->ids($this->get('/v2/bonus-credit-categories', $this->granterOne, $q), 'bonus_credit_category_id'));
        // Wrong tenant: the other kingdom's CREATE holder, a park officer without kingdom authority, a stranger.
        foreach ([$this->farDefiner, $this->farOfficer, $this->parkOfficer, $this->stranger] as $actor) {
            $this->assertProblem($this->get('/v2/bonus-credit-categories', $actor, $q), 403, 'forbidden');
        }
    }

    public function testCategoriesParkAndInputErrors(): void
    {
        $q = ['scope_type' => 'park', 'scope_id' => $this->park];
        $r = $this->get('/v2/bonus-credit-categories', $this->parkOfficer, $q);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertContains($this->catLive, $this->ids($r, 'bonus_credit_category_id'));
        $this->assertNotContains($this->catFar, $this->ids($r, 'bonus_credit_category_id'));
        foreach ([$this->farOfficer, $this->farDefiner, $this->stranger] as $actor) {
            $this->assertProblem($this->get('/v2/bonus-credit-categories', $actor, $q), 403, 'forbidden');
        }
        $this->assertProblem($this->get('/v2/bonus-credit-categories', $this->admin, ['scope_type' => 'kingdom']), 422, 'validation_failed');
        $this->assertProblem($this->get('/v2/bonus-credit-categories', $this->admin, ['scope_type' => 'galaxy']), 422, 'validation_failed');
        $this->assertProblem($this->get('/v2/bonus-credit-categories', $this->admin, []), 422, 'validation_failed');
        // A scope that does not exist: a stranger is refused (no existence oracle), an admin who passed the gate gets 404.
        $this->assertProblem($this->get('/v2/bonus-credit-categories', $this->stranger, ['scope_type' => 'kingdom', 'scope_id' => 4294967290]), 403, 'forbidden');
        $this->assertProblem($this->get('/v2/bonus-credit-categories', $this->admin, ['scope_type' => 'kingdom', 'scope_id' => 4294967290]), 404, 'not_found');
    }

    public function testRequestCannotNameTheViewer(): void
    {
        // Unknown query keys are ignored; the viewer is only ever the session's actor.
        $q = ['scope_type' => 'kingdom', 'scope_id' => $this->kingdom, 'actor' => $this->definer, 'viewer_id' => $this->definer, 'uid' => $this->definer, 'mundane_id' => $this->definer];
        $this->assertProblem($this->get('/v2/bonus-credit-categories', $this->stranger, $q), 403, 'forbidden');
    }

    // ---- read_category_credits ---------------------------------------------------------------------------------

    public function testCategoryCreditsDefinerSeesEveryLiveHolder(): void
    {
        $r = $this->get("/v2/bonus-credit-categories/{$this->catLive}/credits", $this->definer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'BonusCredit');
        $this->assertEqualsCanonicalizing([$this->creditTarget, $this->creditOther], $this->ids($r, 'bonus_credit_id'), 'live only, every park');
        $this->assertNotContains($this->creditRevoked, $this->ids($r, 'bonus_credit_id'));
        $row = array_column($this->json($r)['data'], null, 'bonus_credit_id')[$this->creditTarget];
        $this->assertSame($this->target, $row['player_id']);
        $this->assertSame("Target{$this->tag}", $row['persona']);
        $this->assertSame('2026-11-02', $row['date']);
        $this->assertSame('2026-11-02T20:15:00Z', $row['granted_at']);
        $this->assertNull($row['revoked_at']);
        $this->assertSame(0.5, $row['credits']);
        $this->assertFalse($this->json($r)['meta']['truncated']);
        // The other kingdom's own definer is refused for this kingdom's category, and a stranger and an editor are too (no host named).
        foreach ([$this->farDefiner, $this->farOfficer, $this->stranger, $this->editor, $this->granterAll] as $actor) {
            $this->assertProblem($this->get("/v2/bonus-credit-categories/{$this->catLive}/credits", $actor), 403, 'forbidden');
        }
        $this->assertProblem($this->get('/v2/bonus-credit-categories/4294967290/credits', $this->definer), 404, 'not_found');
    }

    public function testCategoryCreditsParkHost(): void
    {
        $q = ['park_id' => $this->park];
        $r = $this->get("/v2/bonus-credit-categories/{$this->catLive}/credits", $this->parkOfficer, $q);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([$this->creditTarget], $this->ids($r, 'bonus_credit_id'), 'only the park\'s own players');
        // Not the other kingdom's officer, not a stranger; and not for a category that park's kingdom does not offer.
        $this->assertProblem($this->get("/v2/bonus-credit-categories/{$this->catLive}/credits", $this->farOfficer, $q), 403, 'forbidden');
        $this->assertProblem($this->get("/v2/bonus-credit-categories/{$this->catLive}/credits", $this->stranger, $q), 403, 'forbidden');
        $this->assertProblem($this->get("/v2/bonus-credit-categories/{$this->catFar}/credits", $this->parkOfficer, $q), 403, 'forbidden');
        $this->assertProblem($this->get("/v2/bonus-credit-categories/{$this->catLive}/credits", $this->parkOfficer, ['park_id' => $this->farPark]), 403, 'forbidden');
    }

    public function testCategoryCreditsKingdomHost(): void
    {
        $q = ['kingdom_id' => $this->kingdom];
        foreach ([$this->editor, $this->definer, $this->granterAll] as $actor) {
            $r = $this->get("/v2/bonus-credit-categories/{$this->catLive}/credits", $actor, $q);
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertEqualsCanonicalizing([$this->creditTarget, $this->creditOther], $this->ids($r, 'bonus_credit_id'));
        }
        foreach ([$this->farDefiner, $this->farOfficer, $this->stranger, $this->parkOfficer] as $actor) {
            $this->assertProblem($this->get("/v2/bonus-credit-categories/{$this->catLive}/credits", $actor, $q), 403, 'forbidden');
        }
        // The other kingdom's definer acting as host of ITS OWN kingdom does not reach this kingdom's category.
        $this->assertProblem($this->get("/v2/bonus-credit-categories/{$this->catLive}/credits", $this->farDefiner, ['kingdom_id' => $this->farKingdom]), 403, 'forbidden');
    }

    public function testCategoryCreditsLeaveRowsUnchanged(): void
    {
        $count = fn () => (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "bonus_credit WHERE category_id = {$this->catLive}")->fetchColumn();
        $before = $count();
        $this->get("/v2/bonus-credit-categories/{$this->catLive}/credits", $this->definer);
        $this->get("/v2/bonus-credit-categories/{$this->catLive}/allowance", $this->definer, ['player_id' => $this->target, 'scope_type' => 'kingdom', 'scope_id' => $this->kingdom]);
        $this->assertSame($before, $count());
    }

    // ---- read_allowance ----------------------------------------------------------------------------------------

    public function testAllowanceWithAHostPage(): void
    {
        $base = "/v2/bonus-credit-categories/{$this->catLive}/allowance";
        $r = $this->get($base, $this->parkOfficer, ['player_id' => $this->target, 'scope_type' => 'park', 'scope_id' => $this->park]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'BonusAllowance');
        $d = $this->json($r)['data'];
        $this->assertEquals(1.0, $d['allowance']);
        $this->assertEquals(0.5, $d['held'], 'the revoked credit does not count');
        $this->assertEquals(0.5, $d['remaining']);
        $this->assertFalse($d['repeatable']);
        $r = $this->get($base, $this->granterOne, ['player_id' => $this->target, 'scope_type' => 'kingdom', 'scope_id' => $this->kingdom]);
        $this->assertSame(200, $r->status, (string) $r->body);
        // Wrong tenant: the far officer at this park, a stranger, a granter of one credit asking about another kingdom's category host.
        $this->assertProblem($this->get($base, $this->farOfficer, ['player_id' => $this->target, 'scope_type' => 'park', 'scope_id' => $this->park]), 403, 'forbidden');
        $this->assertProblem($this->get($base, $this->stranger, ['player_id' => $this->target, 'scope_type' => 'park', 'scope_id' => $this->park]), 403, 'forbidden');
        // The category is not offered at a host in another kingdom, even to that host's own officer.
        $this->assertProblem($this->get($base, $this->farOfficer, ['player_id' => $this->farPlayer, 'scope_type' => 'park', 'scope_id' => $this->farPark]), 403, 'forbidden');
    }

    public function testAllowanceWithoutAHostPage(): void
    {
        $base = "/v2/bonus-credit-categories/{$this->catLive}/allowance";
        // The defining kingdom's people, or authority at the player's own park.
        $this->assertSame(200, $this->get($base, $this->editor, ['player_id' => $this->target])->status);
        $this->assertSame(200, $this->get($base, $this->parkOfficer, ['player_id' => $this->target])->status);
        // The defining kingdom's people speak for the category wherever the player lives (controller line 246), but only for their own.
        $this->assertSame(200, $this->get($base, $this->parkOfficer, ['player_id' => $this->farPlayer])->status);
        $this->assertProblem($this->get("/v2/bonus-credit-categories/{$this->catFar}/allowance", $this->parkOfficer, ['player_id' => $this->farPlayer]), 403, 'forbidden');
        $this->assertProblem($this->get("/v2/bonus-credit-categories/{$this->catOrk}/allowance", $this->farOfficer, ['player_id' => $this->target]), 403, 'forbidden');
        foreach ([$this->farOfficer, $this->farDefiner, $this->stranger] as $actor) {
            $this->assertProblem($this->get($base, $actor, ['player_id' => $this->target]), 403, 'forbidden');
        }
    }

    public function testAllowanceWithoutAHostPageNeedsAHomePark(): void
    {
        // A player with no home park is refused even for the defining kingdom's own people and an ORK admin (no host, no park).
        $base = "/v2/bonus-credit-categories/{$this->catLive}/allowance";
        foreach ([$this->definer, $this->editor, $this->admin] as $actor) {
            $this->assertProblem($this->get($base, $actor, ['player_id' => $this->stranger]), 403, 'forbidden');
        }
        $w = new ApiDataBonusCredits();
        $this->assertSame(5, $w->read_allowance($this->definer, $this->catLive, $this->stranger, '', 0)['Status']);
        $this->assertSame(0, $w->read_allowance($this->definer, $this->catLive, $this->target, '', 0)['Status']);
    }

    public function testIncludeRevokedIsRefusedByTheWrapperItself(): void
    {
        // Independent of the route policy: the wrapper refuses a non-officer's include_revoked, and still serves the live list.
        $w = new ApiDataBonusCredits();
        $this->assertSame(5, $w->read_player_credits($this->target, $this->target, true)['Status'], 'the player themself');
        $this->assertArrayNotHasKey('Items', $w->read_player_credits($this->target, $this->target, true));
        $this->assertSame(0, $w->read_player_credits($this->target, $this->target, false)['Status']);
        $this->assertSame(0, $w->read_player_credits($this->parkOfficer, $this->target, true)['Status']);
        // A granter without an authorization row passes the wrapper's officer test (the website's rule) with revoked credits.
        $this->assertSame(0, $w->read_player_credits($this->granterAll, $this->target, true)['Status']);
        $this->assertSame(5, $w->read_player_credits($this->other, $this->target, true)['Status']);
    }

    public function testAdminOnAPublishableKeyActsThroughTheSessionOnly(): void
    {
        // A publishable key carries no authority of its own: the signed-in admin's session does (H-4 parity), and without
        // one the same routes refuse.
        $pub = ['key_type' => 'publishable', 'scopes' => ['credits:read']];
        $adoptions = "/v2/bonus-credit-categories/{$this->catOrk}/adoptions";
        $r = $this->call('GET', $adoptions, ['key' => $pub, 'actor' => $this->admin]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $r = $this->call('GET', "/v2/players/{$this->target}/bonus-credits", ['key' => $pub, 'actor' => $this->admin]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame([$this->creditTarget], $this->ids($r, 'bonus_credit_id'));
        foreach ([$adoptions, "/v2/players/{$this->target}/bonus-credits"] as $path) {
            $r = $this->call('GET', $path, ['key' => $pub]);
            $this->assertContains($r->status, [401, 403], $path);
            $this->assertStringNotContainsString("Note{$this->tag}", (string) $r->body);
        }
        // A non-admin on the same publishable key is still refused on the admin-only route.
        $this->assertProblem($this->call('GET', $adoptions, ['key' => $pub, 'actor' => $this->definer]), 403, 'forbidden');
    }

    public function testAllowanceInputErrors(): void
    {
        $base = "/v2/bonus-credit-categories/{$this->catLive}/allowance";
        $this->assertProblem($this->get($base, $this->editor, []), 422, 'validation_failed');
        $this->assertProblem($this->get($base, $this->editor, ['player_id' => $this->target, 'scope_type' => 'park']), 422, 'validation_failed');
        $this->assertProblem($this->get($base, $this->editor, ['player_id' => $this->target, 'scope_id' => $this->park]), 422, 'validation_failed');
        $this->assertProblem($this->get("/v2/bonus-credit-categories/4294967290/allowance", $this->editor, ['player_id' => $this->target]), 404, 'not_found');
        // A host-page grant for a player who does not exist: authorized caller gets 404, an unauthorized one 403.
        $q = ['player_id' => 4294967290, 'scope_type' => 'park', 'scope_id' => $this->park];
        $this->assertProblem($this->get($base, $this->parkOfficer, $q), 404, 'not_found');
        $this->assertProblem($this->get($base, $this->stranger, $q), 403, 'forbidden');
    }

    // ---- dispatch 2: boundary ----------------------------------------------------------------------------------

    public function testBoundaryCasesDispatch2(): void
    {
        $this->assertBoundary('listBonusCreditCategoryAdoptions', ['bonus_credit_category_id' => $this->catOrk]);
        $this->assertBoundary('getKingdomBonusCreditOutsideSetting', ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listKingdomBonusCreditGranters', ['kingdom_id' => $this->kingdom]);
        $this->assertBoundary('listPlayerBonusCredits', ['player_id' => $this->target]);
    }

    // ---- read_adoptions ----------------------------------------------------------------------------------------

    public function testAdoptionsAreAdminOnly(): void
    {
        $this->fx->insert('bonus_credit_adoption', ['category_id' => $this->catOrk, 'kingdom_id' => $this->kingdom, 'adopted_by' => $this->definer, 'adopted_at' => '2026-11-01 09:00:00']);
        $path = "/v2/bonus-credit-categories/{$this->catOrk}/adoptions";
        $r = $this->get($path, $this->admin);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'BonusAdoption');
        $row = $this->json($r)['data'][0];
        $this->assertSame($this->kingdom, $row['kingdom_id']);
        $this->assertSame("BCK{$this->tag}", $row['kingdom_name']);
        $this->assertSame('2026-11-01T09:00:00Z', $row['adopted_at']);
        foreach ([$this->definer, $this->farDefiner, $this->editor, $this->parkOfficer, $this->stranger] as $actor) {
            $this->assertProblem($this->get($path, $actor), 403, 'forbidden');
        }
        $this->assertProblem($this->get('/v2/bonus-credit-categories/4294967290/adoptions', $this->admin), 404, 'not_found');
        $this->assertProblem($this->get('/v2/bonus-credit-categories/4294967290/adoptions', $this->stranger), 403, 'forbidden');
    }

    // ---- read_outside_setting ----------------------------------------------------------------------------------

    public function testOutsideSettingTiers(): void
    {
        $path = "/v2/kingdoms/{$this->kingdom}/bonus-credit-outside-setting";
        $r = $this->get($path, $this->definer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'BonusOutsideSetting');
        $d = $this->json($r)['data'];
        $this->assertSame(['effective' => true, 'source' => 'default', 'accepts_outside' => null], array_intersect_key($d, array_flip(['effective', 'source', 'accepts_outside'])));
        foreach ([$this->editor, $this->granterOne, $this->granterAll, $this->admin] as $actor) {
            $this->assertSame(200, $this->get($path, $actor)->status);
        }
        $this->fx->insert('bonus_credit_kingdom_setting', ['kingdom_id' => $this->kingdom, 'accepts_outside' => 0, 'updated_by' => $this->definer, 'updated_at' => '2026-11-05 10:00:00']);
        $d = $this->json($this->get($path, $this->definer))['data'];
        $this->assertSame('own', $d['source']);
        $this->assertFalse($d['effective']);
        $this->assertFalse($d['accepts_outside']);
        $this->assertSame('2026-11-05T10:00:00Z', $d['updated_at']);
        foreach ([$this->farDefiner, $this->farOfficer, $this->parkOfficer, $this->stranger] as $actor) {
            $this->assertProblem($this->get($path, $actor), 403, 'forbidden');
        }
        $this->assertProblem($this->get('/v2/kingdoms/4294967290/bonus-credit-outside-setting', $this->admin), 404, 'not_found');
        $this->assertProblem($this->get('/v2/kingdoms/4294967290/bonus-credit-outside-setting', $this->stranger), 403, 'forbidden');
    }

    // ---- read_granters -----------------------------------------------------------------------------------------

    public function testGrantersNeedTheAppointAuthority(): void
    {
        $path = "/v2/kingdoms/{$this->kingdom}/bonus-credit-granters";
        foreach ([$this->definer, $this->admin] as $actor) {
            $r = $this->get($path, $actor);
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertMatchesSchema($r, 'BonusGranter');
            $rows = array_column($this->json($r)['data'], null, 'player_id');
            $this->assertEqualsCanonicalizing([$this->granterAll, $this->granterOne], array_keys($rows));
            $this->assertTrue($rows[$this->granterAll]['all_credits']);
            $this->assertNull($rows[$this->granterAll]['bonus_credit_category_id']);
            $this->assertFalse($rows[$this->granterOne]['all_credits']);
            $this->assertSame($this->catLive, $rows[$this->granterOne]['bonus_credit_category_id']);
            $this->assertSame("Live{$this->tag}", $rows[$this->granterOne]['category_name']);
            $this->assertSame($this->definer, $rows[$this->granterOne]['added_by']);
        }
        // EDIT does not appoint, and a granter cannot appoint other granters; nor can another kingdom's CREATE holder.
        foreach ([$this->editor, $this->granterAll, $this->granterOne, $this->parkOfficer, $this->farDefiner, $this->farOfficer, $this->stranger] as $actor) {
            $this->assertProblem($this->get($path, $actor), 403, 'forbidden');
        }
        $this->assertProblem($this->get('/v2/kingdoms/4294967290/bonus-credit-granters', $this->admin), 404, 'not_found');
    }

    // ---- read_player_credits -----------------------------------------------------------------------------------

    public function testPlayerCreditsSelfAndOfficers(): void
    {
        $path = "/v2/players/{$this->target}/bonus-credits";
        foreach ([$this->target, $this->parkOfficer, $this->editor, $this->definer, $this->admin] as $actor) {
            $r = $this->get($path, $actor);
            $this->assertSame(200, $r->status, "actor $actor: " . $r->body);
            $this->assertMatchesSchema($r, 'BonusCredit');
            $this->assertSame([$this->creditTarget], $this->ids($r, 'bonus_credit_id'), 'live credits of this player only');
            $this->assertFalse($this->json($r)['meta']['truncated']);
        }
        // Wrong tenant and strangers: a stranger, another player of the same park, the other kingdom's CREATE holder and park officer.
        foreach ([$this->stranger, $this->other, $this->farDefiner, $this->farOfficer, $this->farPlayer] as $actor) {
            $r = $this->get($path, $actor);
            $this->assertProblem($r, 403, 'forbidden');
            $this->assertStringNotContainsString("Note{$this->tag}", (string) $r->body, 'the refusal carries no credit data');
        }
        // A granter who holds no authorization row is not an "officer" for self_or_officer (catalog, P2-07): refused here though the website shows them.
        $this->assertProblem($this->get($path, $this->granterAll), 403, 'forbidden');
        $this->assertProblem($this->get('/v2/players/4294967290/bonus-credits', $this->admin), 404, 'not_found');
    }

    public function testPlayerCreditsIncludeRevokedNeedsAnOfficer(): void
    {
        $path = "/v2/players/{$this->target}/bonus-credits";
        foreach ([$this->parkOfficer, $this->editor, $this->admin] as $actor) {
            $r = $this->get($path, $actor, ['include_revoked' => 'true']);
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertEqualsCanonicalizing([$this->creditTarget, $this->creditRevoked], $this->ids($r, 'bonus_credit_id'));
            $rev = array_column($this->json($r)['data'], null, 'bonus_credit_id')[$this->creditRevoked];
            $this->assertSame("Why{$this->tag}", $rev['revoke_note']);
            $this->assertSame('2026-11-03T00:00:00Z', $rev['revoked_at']);
        }
        // The player themself passes self_or_officer but not player.officer: 403, and nothing revoked leaks.
        $r = $this->get($path, $this->target, ['include_revoked' => 'true']);
        $this->assertProblem($r, 403, 'forbidden');
        $this->assertStringNotContainsString("Why{$this->tag}", (string) $r->body);
        foreach ([$this->stranger, $this->farOfficer, $this->farDefiner, $this->other] as $actor) {
            $this->assertProblem($this->get($path, $actor, ['include_revoked' => 'true']), 403, 'forbidden');
        }
        $this->assertProblem($this->get($path, $this->parkOfficer, ['include_revoked' => 'maybe']), 422, 'validation_failed');
    }

    public function testWrappersRefuseAMissingActorDirectly(): void
    {
        // The wrappers themselves never trust the caller: actor 0 is a refusal for every read, whatever the policy layer did.
        $w = new ApiDataBonusCredits();
        $refused = [
            $w->read_categories(0, 'ork', 0, false), $w->read_categories(0, 'kingdom', $this->kingdom, false),
            $w->read_category_credits(0, $this->catLive, 0, 0), $w->read_allowance(0, $this->catLive, $this->target, '', 0),
            $w->read_adoptions(0, $this->catOrk), $w->read_outside_setting(0, $this->kingdom), $w->read_granters(0, $this->kingdom),
            $w->read_player_credits(0, $this->target, false),
        ];
        foreach ($refused as $i => $r) {
            $this->assertSame(5, $r['Status'], "wrapper #$i");
            $this->assertArrayNotHasKey('Items', $r);
        }
        // And a real actor with no authority over the target is refused (cross-tenant), not given an empty list.
        $this->assertSame(5, $w->read_player_credits($this->farOfficer, $this->target, false)['Status']);
        $this->assertSame(5, $w->read_granters($this->farDefiner, $this->kingdom)['Status']);
        $this->assertSame(0, $w->read_granters($this->definer, $this->kingdom)['Status']);
    }
}
