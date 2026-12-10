<?php

declare(strict_types=1);

/**
 * R-09 (Players read II): awards, revoked awards, reconciliation, classes, milestones, ladder progress, officer
 * roles, beltline, voting eligibility, grants, dues, dues standing and dietary preferences, through the real kernel
 * and the compiled routes (run `php tools/api-spec/build.php` first). Personal data: every route has a leak canary
 * (the player's username, email and real name never appear) and one test per policy tier.
 */
final class PlayerRecordsTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['players:read', 'players:sensitive', 'awards:write']];

    private ApiFactsFixture $fx;
    private int $kingdom;
    private int $park;
    private int $farPark;
    private int $target;     // home park $park
    private int $stranger;
    private int $officer;    // edit over $park
    private int $farOfficer;
    private int $admin;
    private int $restricted; // a restricted player of $park
    private int $legend;     // a Legend of $park
    private int $ladder;     // kingdom award row of a ladder award
    /** @var list<int> */
    private array $awards = []; // target's award ids, oldest first
    private int $revoked;
    private int $historical;
    private string $tag;
    /** @var list<string> strings that must never appear in a response */
    private array $canary = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->tag = bin2hex(random_bytes(2));
        $tag = $this->tag;
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "PRK$tag", 'abbreviation' => 'PR', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "PRKpark$tag", 'abbreviation' => 'PP', 'active' => 'Active']);
        $farKingdom = $this->fx->insert('kingdom', ['name' => "PRKfar$tag", 'abbreviation' => 'PF', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->farPark = $this->fx->insert('park', ['kingdom_id' => $farKingdom, 'name' => "PRKfarpark$tag", 'abbreviation' => 'PF', 'active' => 'Active']);

        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park];
        $plain = ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => ''];
        $this->target = $this->fx->player([
            'persona' => "Target$tag", 'given_name' => "CanaryGiven$tag", 'surname' => "CanarySur$tag", 'email' => "canary$tag@example.org",
        ] + $home + $plain);
        $this->stranger = $this->fx->player(['kingdom_id' => 0, 'park_id' => 0] + $plain);
        $this->officer = $this->fx->player($home + $plain);
        $this->farOfficer = $this->fx->player(['kingdom_id' => $farKingdom, 'park_id' => $this->farPark] + $plain);
        $this->admin = $this->fx->player(['kingdom_id' => $farKingdom, 'park_id' => $this->farPark] + $plain);
        $this->restricted = $this->fx->player(['restricted' => 1, 'given_name' => "RestrictedGiven$tag", 'surname' => "RestrictedSur$tag"] + $home + $plain);
        $this->legend = $this->fx->player(['is_legend' => 1, 'legend_year' => 2020] + $home + array_diff_key($plain, ['is_legend' => 1, 'legend_year' => 1]));
        $grant = fn (int $p, array $scope, string $role) => $this->fx->insert('authorization', $scope + ['mundane_id' => $p, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
        $grant($this->officer, ['park_id' => $this->park], 'edit');
        $grant($this->farOfficer, ['park_id' => $this->farPark], 'edit');
        $grant($this->admin, [], 'admin');
        $this->canary = [
            (string) $this->pdo->query('SELECT username FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $this->target)->fetchColumn(),
            "CanaryGiven$tag", "CanarySur$tag", "canary$tag@example.org", "RestrictedGiven$tag", "RestrictedSur$tag",
        ];

        $rose = (int) $this->pdo->query("SELECT award_id FROM " . DB_PREFIX . "award WHERE name = 'Order of the Rose' LIMIT 1")->fetchColumn();
        $this->ladder = $this->fx->insert('kingdomaward', ['kingdom_id' => $this->kingdom, 'award_id' => $rose, 'name' => "Rose$tag"]);

        $this->pdo->exec("SET SESSION sql_mode = REPLACE(REPLACE(@@sql_mode, 'NO_ZERO_DATE', ''), 'NO_ZERO_IN_DATE', '')");
        foreach ([['2025-01-10', 1, 'Plain <b>note</b> & more'], ['2025-06-10', 2, ''], ['2025-06-10', 3, ''], ['0000-00-00', 4, '']] as [$date, $rank, $note]) {
            $this->awards[] = $this->award($this->target, $rose, $date, $rank, $note);
        }
        $this->historical = $this->award($this->stranger, $rose, '2015-06-01', 0, '', 0, 0);
        $this->revoked = $this->award(0, $rose, '2024-02-03', 2, '', $this->officer, $this->officer, [
            'stripped_from' => $this->target, 'revoked' => 1, 'revoked_at' => '2026-02-01', 'revocation' => "Revoked reason$tag", 'revoked_by_id' => $this->officer,
        ]);
        $this->fx->insert('awards', ['mundane_id' => $this->restricted, 'kingdomaward_id' => $this->ladder, 'award_id' => $rose, 'rank' => 1, 'date' => '2025-02-02', 'given_by_id' => $this->officer, 'by_whom_id' => $this->officer, 'at_park_id' => 0, 'at_kingdom_id' => 0, 'at_event_id' => 0, 'custom_name' => '', 'note' => '', 'entered_at' => '2025-02-02 10:00:00']);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    private function award(int $player, int $awardId, string $date, int $rank, string $note, ?int $givenBy = null, ?int $byWhom = null, array $extra = []): int
    {
        return $this->fx->insert('awards', $extra + [
            'mundane_id' => $player, 'kingdomaward_id' => $this->ladder, 'award_id' => $awardId, 'rank' => $rank, 'date' => $date,
            'given_by_id' => $givenBy ?? $this->officer, 'by_whom_id' => $byWhom ?? $this->officer, 'note' => $note,
            'at_park_id' => $this->park, 'at_kingdom_id' => $this->kingdom, 'at_event_id' => 0, 'custom_name' => '', 'entered_at' => '2025-01-10 10:00:00',
        ]);
    }

    private function get(string $path, ?int $actor = null, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', $path, $opts + ['key' => self::KEY] + ($actor !== null ? ['actor' => $actor] : []));
    }

    private function assertNoCanary(\Ork\Api\Kernel\Response $r): void
    {
        foreach ($this->canary as $c) {
            $this->assertStringNotContainsString($c, (string) $r->body, "leaked $c");
        }
    }

    // ---- boundary --------------------------------------------------------------------------------------------

    public function testBoundaryCasesDispatch1(): void
    {
        foreach (['listPlayerAwards', 'listPlayerClasses', 'listPlayerMilestones', 'listPlayerRevokedAwards', 'getPlayerAwardReconciliation'] as $op) {
            $this->assertBoundary($op, ['player_id' => $this->target]);
        }
    }

    // ---- awards ----------------------------------------------------------------------------------------------

    public function testAwardsHideTheNameAndIdOfADraftEvent(): void
    {
        $rose = (int) $this->pdo->query("SELECT award_id FROM " . DB_PREFIX . "award WHERE name = 'Order of the Rose' LIMIT 1")->fetchColumn();
        $mk = fn (string $name, string $status): int => $this->fx->insert('event', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'mundane_id' => $this->officer, 'unit_id' => 0, 'name' => $name, 'status' => $status]);
        $draft = $mk("DraftEvt{$this->tag}", 'draft');
        $pub = $mk("PubEvt{$this->tag}", 'published');
        $atDraft = $this->award($this->target, $rose, '2026-03-01', 5, '', null, null, ['at_event_id' => $draft]);
        $atPub = $this->award($this->target, $rose, '2026-03-02', 6, '', null, null, ['at_event_id' => $pub]);
        foreach ([null, $this->officer, $this->admin] as $actor) {
            $r = $this->get("/v2/players/{$this->target}/awards", $actor);
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertStringNotContainsString("DraftEvt{$this->tag}", (string) $r->body, 'a draft event name never appears on a list');
            $rows = array_column($this->json($r)['data'], null, 'player_award_id');
            $this->assertNull($rows[$atDraft]['event_name']);
            $this->assertNull($rows[$atDraft]['event_id']);
            $this->assertSame("PubEvt{$this->tag}", $rows[$atPub]['event_name']);
            $this->assertSame($pub, $rows[$atPub]['event_id']);
        }
    }

    public function testAwardsAnonymousKeyPageOne(): void
    {
        $r = $this->get("/v2/players/{$this->target}/awards");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerAward');
        $this->assertNoCanary($r);
        $data = $this->json($r)['data'];
        $this->assertCount(4, $data, 'revoked and other players\' awards are not listed');
        $this->assertSame([$this->awards[2], $this->awards[1], $this->awards[0], $this->awards[3]], array_column($data, 'player_award_id'));
        $this->assertNull($data[3]['date'], 'a zero date is null');
        $this->assertSame('Plain <b>note</b> & more', $data[2]['note'], 'the note is plain text, public');
        $this->assertSame("Rose{$this->tag}", $data[0]['name']);
        $this->assertTrue($data[0]['is_ladder']);
        $this->assertSame(3, $data[0]['rank']);
        $this->assertSame($this->park, $data[0]['park_id']);
        $this->assertNotContains($this->revoked, array_column($data, 'player_award_id'));
    }

    public function testAwardsKeysetPagesNeverRepeatOrSkip(): void
    {
        $seen = [];
        $cursor = null;
        for ($i = 0; $i < 6; $i++) {
            $r = $this->get("/v2/players/{$this->target}/awards", null, ['query' => ['limit' => 1] + ($cursor !== null ? ['cursor' => $cursor] : [])]);
            $this->assertSame(200, $r->status, (string) $r->body);
            $body = $this->json($r);
            $seen = array_merge($seen, array_column($body['data'], 'player_award_id'));
            $cursor = $body['meta']['next_cursor'] ?? null;
            if ($cursor === null) {
                break;
            }
        }
        $this->assertSame([$this->awards[2], $this->awards[1], $this->awards[0], $this->awards[3]], $seen);
    }

    public function testAwardsCursorAndLimitValidation(): void
    {
        $r = $this->get("/v2/players/{$this->target}/awards", null, ['query' => ['limit' => 1]]);
        $cursor = $this->json($r)['meta']['next_cursor'];
        $this->assertProblem($this->get("/v2/players/{$this->target}/awards", null, ['query' => ['cursor' => $cursor . 'x']]), 400, 'invalid_cursor');
        // a cursor of another player's list is refused
        $this->assertProblem($this->get("/v2/players/{$this->stranger}/awards", null, ['query' => ['cursor' => $cursor]]), 400, 'invalid_cursor');
        $this->assertSame(422, $this->get("/v2/players/{$this->target}/awards", null, ['query' => ['limit' => 201]])->status);
    }

    public function testAwardsUnknownPlayerAndRestrictedAndLegend(): void
    {
        $this->assertSame(404, $this->get('/v2/players/2147000000/awards')->status);
        $r = $this->get("/v2/players/{$this->restricted}/awards", $this->stranger);
        $this->assertSame(200, $r->status, 'a restricted player is never hidden');
        $this->assertNoCanary($r);
        $this->assertCount(1, $this->json($r)['data']);
        $this->assertSame(200, $this->get("/v2/players/{$this->legend}/awards")->status, 'a Legend\'s awards stay visible');
    }

    public function testAwardsNeedThePlayersReadScope(): void
    {
        $this->assertProblem($this->call('GET', "/v2/players/{$this->target}/awards", ['key' => ['key_type' => 'secret', 'scopes' => ['account']]]), 403, 'insufficient_scope');
    }

    // ---- classes ---------------------------------------------------------------------------------------------

    public function testClassesListEveryActiveClassAndAreCachedPrivately(): void
    {
        $classId = (int) $this->pdo->query('SELECT class_id FROM ' . DB_PREFIX . 'class WHERE active = 1 ORDER BY class_id LIMIT 1')->fetchColumn();
        $this->fx->insert('attendance', [
            'mundane_id' => $this->target, 'class_id' => $classId, 'date' => '2026-10-03', 'park_id' => $this->park, 'kingdom_id' => $this->kingdom,
            'event_id' => 0, 'event_calendardetail_id' => 0, 'credits' => 1, 'persona' => '', 'flavor' => '', 'note' => 'ATTNOTE',
            'by_whom_id' => $this->officer, 'entry_method' => 'manual', 'online' => 0, 'entered_at' => '2026-10-01 10:00:00',
        ]);
        $r = $this->get("/v2/players/{$this->target}/classes");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerClass');
        $this->assertNoCanary($r);
        $this->assertStringNotContainsString('ATTNOTE', (string) $r->body);
        $rows = array_column($this->json($r)['data'], null, 'class_id');
        $this->assertGreaterThan(1, count($rows));
        $this->assertSame(1, $rows[$classId]['attendances']);
        $this->assertEquals(1.0, $rows[$classId]['credits']);
        $this->assertStringStartsWith('private, max-age=60', $this->header($r, 'Cache-Control'));
        $etag = $this->header($r, 'ETag');
        $this->assertNotSame('', $etag);
        $this->assertSame(304, $this->get("/v2/players/{$this->target}/classes", null, ['headers' => ['If-None-Match' => $etag]])->status);
        $signed = $this->get("/v2/players/{$this->target}/classes", $this->stranger);
        $this->assertStringContainsString('no-store', $this->header($signed, 'Cache-Control'));
        $this->assertSame(404, $this->get('/v2/players/2147000000/classes')->status);
    }

    // ---- milestones ------------------------------------------------------------------------------------------

    public function testMilestonesIncludeFirstSigninAndCustomEntries(): void
    {
        $classId = (int) $this->pdo->query('SELECT class_id FROM ' . DB_PREFIX . 'class ORDER BY class_id LIMIT 1')->fetchColumn();
        $this->fx->insert('attendance', [
            'mundane_id' => $this->target, 'class_id' => $classId, 'date' => '2019-05-04', 'park_id' => $this->park, 'kingdom_id' => $this->kingdom,
            'event_id' => 0, 'event_calendardetail_id' => 0, 'credits' => 1, 'persona' => '', 'flavor' => '', 'note' => '',
            'by_whom_id' => $this->officer, 'entry_method' => 'manual', 'online' => 0, 'entered_at' => '2019-05-04 10:00:00',
        ]);
        $this->fx->insert('player_milestones', ['mundane_id' => $this->target, 'icon' => 'fa-star', 'description' => "Custom$this->tag", 'milestone_date' => '2022-02-02']);
        $r = $this->get("/v2/players/{$this->target}/milestones");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerMilestone');
        $this->assertNoCanary($r);
        $types = array_column($this->json($r)['data'], 'type');
        $this->assertContains('first_signin', $types);
        $this->assertContains('custom', $types);
        $this->assertSame(404, $this->get('/v2/players/2147000000/milestones')->status);
    }

    // ---- revoked awards (self_or_officer) --------------------------------------------------------------------

    public function testRevokedAwardsPerTier(): void
    {
        $path = "/v2/players/{$this->target}/awards/revoked";
        $this->assertSame(403, $this->get($path, $this->stranger)->status);
        $this->assertSame(403, $this->get($path, $this->farOfficer)->status);
        $this->assertSame(403, $this->get($path, $this->target)->status, 'the website shows revocations to officers only, not to the player');
        // a legacy row flagged revoked yet still held by the player is listed too (and stays in /awards)
        $held = $this->award($this->target, (int) $this->pdo->query("SELECT award_id FROM " . DB_PREFIX . "award WHERE name = 'Order of the Rose' LIMIT 1")->fetchColumn(), '2023-03-03', 1, '', null, null, ['revoked' => 1, 'revoked_at' => '2026-03-03', 'revocation' => 'Held row']);
        foreach ([$this->officer, $this->admin] as $actor) {
            $r = $this->get($path, $actor);
            $this->assertSame(200, $r->status, "actor $actor: " . $r->body);
            $this->assertMatchesSchema($r, 'PlayerRevokedAward');
            $this->assertEqualsCanonicalizing([$this->revoked, $held], array_column($this->json($r)['data'], 'player_award_id'));
            $this->assertContains($held, array_column($this->json($this->get("/v2/players/{$this->target}/awards"))['data'], 'player_award_id'));
            $this->assertNoCanary($r);
            $row = array_column($this->json($r)['data'], null, 'player_award_id')[$this->revoked];
            $this->assertSame($this->revoked, $row['player_award_id']);
            $this->assertSame("Revoked reason{$this->tag}", $row['revocation']);
            $this->assertSame('award', $row['kind']);
        }
        $this->assertSame(404, $this->get('/v2/players/2147000000/awards/revoked', $this->officer)->status);
    }

    public function testMilestonesHonourTheHideSettings(): void
    {
        $classId = (int) $this->pdo->query('SELECT class_id FROM ' . DB_PREFIX . 'class ORDER BY class_id LIMIT 1')->fetchColumn();
        $this->fx->insert('attendance', [
            'mundane_id' => $this->target, 'class_id' => $classId, 'date' => '2019-05-04', 'park_id' => $this->park, 'kingdom_id' => $this->kingdom,
            'event_id' => 0, 'event_calendardetail_id' => 0, 'credits' => 1, 'persona' => '', 'flavor' => '', 'note' => '',
            'by_whom_id' => $this->officer, 'entry_method' => 'manual', 'online' => 0, 'entered_at' => '2019-05-04 10:00:00',
        ]);
        $this->fx->insert('player_milestones', ['mundane_id' => $this->target, 'icon' => 'fa-star', 'description' => "Custom{$this->tag}", 'milestone_date' => '2022-02-02']);
        $path = "/v2/players/{$this->target}/milestones";
        $before = array_column($this->json($this->get($path))['data'], 'type');
        $this->assertContains('first_signin', $before);
        $this->assertContains('custom', $before);
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'mundane_design WHERE mundane_id = ?')->execute([$this->target]);
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'mundane_design (mundane_id, milestone_config) VALUES (?, ?)')->execute([$this->target, '{"custom":false,"first_signin":false,"newest_first":true}']);
        try {
            foreach ([null, $this->stranger, $this->target, $this->officer, $this->admin] as $actor) {
                $r = $this->get($path, $actor);
                $this->assertSame(200, $r->status, (string) $r->body);
                $types = array_column($this->json($r)['data'], 'type');
                $this->assertNotContains('custom', $types, 'actor ' . var_export($actor, true));
                $this->assertNotContains('first_signin', $types);
                $this->assertStringNotContainsString("Custom{$this->tag}", (string) $r->body);
            }
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'mundane_design WHERE mundane_id = ?')->execute([$this->target]);
        }
    }

    public function testRevokedAwardsKeyWithoutSensitiveScopeIsRefused(): void
    {
        $r = $this->call('GET', "/v2/players/{$this->target}/awards/revoked", ['key' => ['key_type' => 'secret', 'scopes' => ['players:read']], 'actor' => $this->target]);
        $this->assertProblem($r, 403, 'insufficient_scope');
    }

    // ---- reconciliation (player.officer edit) ----------------------------------------------------------------

    public function testReconciliationPerTier(): void
    {
        $path = "/v2/players/{$this->stranger}/awards/reconciliation";
        $this->assertSame(403, $this->get($path, $this->stranger)->status, 'a player may not reconcile their own awards');
        $this->assertSame(403, $this->get($path, $this->farOfficer)->status);
        $r = $this->get($path, $this->admin);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerAwardReconciliation');
        $d = $this->json($r)['data'];
        $this->assertSame(1, $d['total_count']);
        $this->assertSame($this->historical, $d['historical_awards'][0]['player_award_id']);
        $this->assertSame(1, $d['historical_awards'][0]['suggested_rank']);
        $this->assertNoCanary($r);
    }

    public function testReconciliationHomeOfficerSeesItForAHomePlayer(): void
    {
        $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'mundane SET park_id = ?, kingdom_id = ? WHERE mundane_id = ?')->execute([$this->park, $this->kingdom, $this->stranger]);
        $r = $this->get("/v2/players/{$this->stranger}/awards/reconciliation", $this->officer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(404, $this->get('/v2/players/2147000000/awards/reconciliation', $this->officer)->status);
    }
    // ---- dispatch 2: ladder progress, officer roles, beltline, voting eligibility, authorizations -----------------

    public function testBoundaryCasesDispatch2(): void
    {
        foreach (['listPlayerLadderProgress', 'getPlayerVotingEligibility', 'listPlayerOfficerRoles', 'getPlayerBeltline', 'listPlayerAuthorizations'] as $op) {
            $this->assertBoundary($op, ['player_id' => $this->target]);
        }
    }

    public function testLadderProgress(): void
    {
        $r = $this->get("/v2/players/{$this->target}/ladder-progress");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerLadderProgress');
        $this->assertNoCanary($r);
        $row = $this->json($r)['data'][0];
        $this->assertSame(4, $row['rank']);
        $this->assertSame(10, $row['max_rank']);
        $this->assertEqualsCanonicalizing($this->awards, $row['player_award_ids']);
        $this->assertSame(404, $this->get('/v2/players/2147000000/ladder-progress')->status);
        $this->assertSame(200, $this->get("/v2/players/{$this->legend}/ladder-progress")->status);
    }

    public function testVotingEligibilityIsBadgeBooleansOnly(): void
    {
        $r = $this->get("/v2/players/{$this->target}/voting-eligibility");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerVotingEligibility');
        $d = $this->json($r)['data'];
        $this->assertFalse($d['supported'], 'the fixture kingdom has no voting rules');
        $this->assertFalse($d['eligible']);
        $this->assertSame($this->kingdom, $d['kingdom_id']);
        foreach (['dues', 'waiver', 'att', 'DuesPaid', 'Waivered', 'DuesUntil'] as $leak) {
            $this->assertStringNotContainsString($leak, (string) $r->body);
        }
        $this->assertNoCanary($r);
        // a kingdom with rules: the answer is computed, still booleans only
        $supported = VotingRules::supportedKingdomIds()[0];
        $r = $this->get("/v2/players/{$this->target}/voting-eligibility", null, ['query' => ['kingdom_id' => $supported]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertTrue($d['supported']);
        $this->assertFalse($d['eligible']);
        $this->assertSame(422, $this->get("/v2/players/{$this->target}/voting-eligibility", null, ['query' => ['kingdom_id' => 'abc']])->status);
        $this->assertSame(404, $this->get('/v2/players/2147000000/voting-eligibility')->status);
        // a retired player is never eligible
        $this->fx->updatePlayer($this->target, ['active' => 0]);
        $this->assertFalse($this->json($this->get("/v2/players/{$this->target}/voting-eligibility", null, ['query' => ['kingdom_id' => $supported]]))['data']['eligible']);
    }

    public function testOfficerRolesPerTier(): void
    {
        $this->fx->insert('officer', ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'mundane_id' => $this->target, 'role' => 'Monarch', 'system' => 0, 'authorization_id' => 0]);
        $path = "/v2/players/{$this->target}/officer-roles";
        $this->assertSame(403, $this->get($path, $this->stranger)->status);
        $this->assertSame(403, $this->get($path, $this->farOfficer)->status);
        foreach ([$this->target, $this->officer, $this->admin] as $actor) {
            $r = $this->get($path, $actor);
            $this->assertSame(200, $r->status, "actor $actor: " . $r->body);
            $this->assertMatchesSchema($r, 'PlayerOfficerRole');
            $this->assertNoCanary($r);
            $this->assertSame('Monarch', $this->json($r)['data'][0]['role']);
        }
        $this->assertSame(404, $this->get('/v2/players/2147000000/officer-roles', $this->officer)->status);
    }

    public function testBeltlinePerTierAndViewerIsTheActor(): void
    {
        $squire = (int) $this->pdo->query("SELECT award_id FROM " . DB_PREFIX . "award WHERE peerage = 'Squire' LIMIT 1")->fetchColumn();
        $ka = $this->fx->insert('kingdomaward', ['kingdom_id' => $this->kingdom, 'award_id' => $squire, 'name' => "Squire{$this->tag}"]);
        $this->fx->insert('awards', ['mundane_id' => $this->target, 'kingdomaward_id' => $ka, 'award_id' => $squire, 'rank' => 0, 'date' => '2025-04-01', 'given_by_id' => $this->officer, 'by_whom_id' => $this->officer, 'at_park_id' => 0, 'at_kingdom_id' => 0, 'at_event_id' => 0, 'custom_name' => '', 'note' => '', 'entered_at' => '2025-04-01 10:00:00']);
        $path = "/v2/players/{$this->target}/beltline";
        $this->assertSame(403, $this->get($path, $this->stranger)->status);
        $this->assertSame(403, $this->get($path, $this->farOfficer)->status);
        foreach ([$this->target, $this->officer, $this->admin] as $actor) {
            $r = $this->get($path, $actor);
            $this->assertSame(200, $r->status, "actor $actor: " . $r->body);
            $this->assertMatchesSchema($r, 'PlayerBeltline');
            $this->assertNoCanary($r);
            $d = $this->json($r)['data'];
            $this->assertSame($this->officer, $d['peers'][0]['player_id']);
            $this->assertSame('squire', $d['peers'][0]['peerage']);
        }
        // the officer's own associates list shows the target, and a client cannot pick the viewer
        $r = $this->get("/v2/players/{$this->officer}/beltline", $this->officer, ['query' => ['ViewerMundaneId' => $this->target]]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame($this->target, $this->json($r)['data']['associates'][0]['player_id']);
        $this->assertSame(404, $this->get('/v2/players/2147000000/beltline', $this->officer)->status);
    }

    public function testAuthorizationsPerTierAndLeakCanary(): void
    {
        $path = "/v2/players/{$this->officer}/authorizations";
        $this->assertSame(403, $this->get($path, $this->stranger)->status);
        $this->assertSame(403, $this->get($path, $this->farOfficer)->status);
        foreach ([$this->officer, $this->admin] as $actor) {
            $r = $this->get($path, $actor);
            $this->assertSame(200, $r->status, "actor $actor: " . $r->body);
            $this->assertMatchesSchema($r, 'AuthorizationGrant');
            $this->assertNoCanary($r);
            $row = $this->json($r)['data'][0];
            $this->assertSame('park', $row['scope_type']);
            $this->assertSame($this->park, $row['scope_id']);
            $this->assertSame('edit', $row['role']);
            $this->assertSame("PRKpark{$this->tag}", $row['scope_name']);
        }
        // the admin's own grant is global
        $r = $this->get("/v2/players/{$this->admin}/authorizations", $this->admin);
        $this->assertSame('ork', $this->json($r)['data'][0]['scope_type']);
        $this->assertSame(404, $this->get('/v2/players/2147000000/authorizations', $this->officer)->status);
    }
    // ---- dispatch 3: dues, dues standing, dietary preferences ------------------------------------------------------

    private function dues(int $player, array $values): int
    {
        return $this->fx->insert('dues', $values + [
            'mundane_id' => $player, 'kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'created_on' => '2026-01-02', 'created_by' => $this->officer,
            'dues_from' => '2026-01-01', 'terms' => 1, 'dues_until' => '2026-12-31', 'dues_for_life' => 0, 'revoked' => 0,
        ]);
    }

    public function testBoundaryCasesDispatch3(): void
    {
        foreach (['listPlayerDues', 'getPlayerDuesStanding', 'getPlayerDietaryPreferences'] as $op) {
            $this->assertBoundary($op, ['player_id' => $this->target]);
        }
    }

    public function testDuesPerTierRevokedFilterAndCanary(): void
    {
        $live = $this->dues($this->target, []);
        $gone = $this->dues($this->target, ['revoked' => 1, 'revoked_on' => '2026-03-03', 'dues_until' => '2025-12-31', 'dues_from' => '2025-01-01']);
        $path = "/v2/players/{$this->target}/dues";
        $this->assertSame(403, $this->get($path, $this->stranger)->status);
        $this->assertSame(403, $this->get($path, $this->farOfficer)->status);
        foreach ([$this->target, $this->officer, $this->admin] as $actor) {
            $r = $this->get($path, $actor);
            $this->assertSame(200, $r->status, "actor $actor: " . $r->body);
            $this->assertMatchesSchema($r, 'PlayerDuesEntry');
            $this->assertNoCanary($r);
            $this->assertSame([$live], array_column($this->json($r)['data'], 'dues_id'));
            $this->assertStringContainsString('no-store', $this->header($r, 'Cache-Control'));
        }
        $all = $this->get($path, $this->officer, ['query' => ['include_revoked' => 'true']]);
        $this->assertSame([$gone, $live], array_column($this->json($all)['data'], 'dues_id'));
        $this->assertSame(422, $this->get($path, $this->officer, ['query' => ['include_revoked' => 'maybe']])->status);
        $this->assertSame(404, $this->get('/v2/players/2147000000/dues', $this->officer)->status);
    }

    public function testDuesOfALegendAreHiddenForEveryViewer(): void
    {
        $this->dues($this->legend, []);
        foreach (["/v2/players/{$this->legend}/dues", "/v2/players/{$this->legend}/dues/standing"] as $path) {
            $r = $this->get($path, $this->admin);
            $this->assertSame(200, $r->status, (string) $r->body);
        }
        $this->assertSame([], $this->json($this->get("/v2/players/{$this->legend}/dues", $this->admin))['data']);
        $s = $this->json($this->get("/v2/players/{$this->legend}/dues/standing", $this->admin))['data'];
        $this->assertNull($s['dues_until']);
        $this->assertFalse($s['paid']);
    }

    public function testDuesStandingPerTier(): void
    {
        $this->dues($this->target, ['dues_until' => '2999-01-01']);
        $this->dues($this->target, ['revoked' => 1, 'dues_until' => '3000-01-01']);
        $path = "/v2/players/{$this->target}/dues/standing";
        $this->assertSame(403, $this->get($path, $this->stranger)->status);
        $this->assertSame(403, $this->get($path, $this->farOfficer)->status);
        foreach ([$this->target, $this->officer, $this->admin] as $actor) {
            $r = $this->get($path, $actor);
            $this->assertSame(200, $r->status, "actor $actor: " . $r->body);
            $this->assertMatchesSchema($r, 'PlayerDuesStanding');
            $this->assertNoCanary($r);
            $d = $this->json($r)['data'];
            $this->assertSame('2999-01-01', $d['dues_until'], 'a revoked record never counts');
            $this->assertTrue($d['paid']);
            $this->assertFalse($d['dues_for_life']);
        }
        $none = $this->json($this->get("/v2/players/{$this->officer}/dues/standing", $this->officer))['data'];
        $this->assertNull($none['dues_until']);
        $this->assertFalse($none['paid']);
        $this->assertSame(404, $this->get('/v2/players/2147000000/dues/standing', $this->officer)->status);
    }

    public function testDietaryPreferencesAreSelfOnly(): void
    {
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'mundane_dietary (mundane_id, is_anonymous, no_restrictions, diet_vegan, allergen_peanuts, allergen_milk) VALUES (?, 0, 0, 1, 2, 1)')->execute([$this->target]);
        try {
            $path = "/v2/players/{$this->target}/dietary-preferences";
            foreach ([$this->stranger, $this->officer, $this->farOfficer, $this->admin] as $actor) {
                $this->assertSame(403, $this->get($path, $actor)->status, "actor $actor");
            }
            $r = $this->get($path, $this->target);
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertMatchesSchema($r, 'PlayerDietaryPreferences');
            $this->assertNoCanary($r);
            $d = $this->json($r)['data'];
            $this->assertFalse($d['is_anonymous']);
            $this->assertTrue($d['diet_vegan']);
            $this->assertSame('severe', $d['allergen_peanuts']);
            $this->assertSame('mild', $d['allergen_milk']);
            $this->assertSame('none', $d['allergen_soy']);
            $this->assertStringContainsString('no-store', $this->header($r, 'Cache-Control'));
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'mundane_dietary WHERE mundane_id = ?')->execute([$this->target]);
        }
    }

    public function testDietaryDefaultsForAPlayerWhoNeverSaved(): void
    {
        $r = $this->get("/v2/players/{$this->stranger}/dietary-preferences", $this->stranger);
        $this->assertSame(200, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertTrue($d['is_anonymous']);
        $this->assertFalse($d['diet_vegan']);
        // the self policy reveals nothing about other ids: an unknown player is the same 403 as someone else's
        $this->assertSame(403, $this->get('/v2/players/2147000000/dietary-preferences', $this->stranger)->status);
    }
}
