<?php

declare(strict_types=1);

/**
 * Phase 3 W-26: the global award catalogue writes (POST/PATCH/DELETE /awards) through the real kernel. Fixtures are the
 * test's own admin and stranger players, award definitions named with a per-test tag, and the rows that reference one.
 */
final class AwardCatalogWriteTest extends ApiTestCase
{
    private ApiFactsFixture $fx;
    private string $tag;
    private int $admin;
    private int $stranger;
    private int $kingdom;
    /** @var list<string> idempotency keys to remove */
    private array $idemKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->tag = strtoupper(bin2hex(random_bytes(3)));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "ACK{$this->tag}", 'abbreviation' => 'AC', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $plain = ['kingdom_id' => 0, 'park_id' => 0, 'is_legend' => 0, 'legend_year' => 0, 'suspended_at' => null];
        $this->admin = $this->fx->player($plain);
        $this->stranger = $this->fx->player($plain);
        $this->fx->insert('authorization', ['mundane_id' => $this->admin, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'admin']);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'award WHERE name LIKE ?')->execute(["AC{$this->tag}%"]);
            foreach ($this->idemKeys as $k) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $k)]);
            }
        }
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    private function adminKey(): array
    {
        return ['key_type' => 'secret', 'scopes' => ['admin:write'], 'owner_mundane_id' => $this->admin];
    }

    private function idem(): array
    {
        $k = 'w26-' . bin2hex(random_bytes(8));
        $this->idemKeys[] = $k;
        return ['Idempotency-Key' => $k];
    }

    private function send(string $method, string $path, ?int $actor, ?array $body = null, ?array $key = null, array $headers = []): \Ork\Api\Kernel\Response
    {
        $o = ['key' => $key ?? $this->adminKey()];
        if ($actor !== null) {
            $o['actor'] = $actor;
        }
        if ($body !== null) {
            $o['body'] = $body;
        }
        if ($headers !== []) {
            $o['headers'] = $headers;
        }
        return $this->call($method, $path, $o);
    }

    /** @return array<string,mixed> */
    private function row(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'award WHERE award_id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : [];
    }

    private function newAward(array $over = []): int
    {
        return $this->fx->insert('award', $over + ['name' => "AC{$this->tag} base", 'proposed_name' => '', 'is_ladder' => 0, 'is_title' => 0, 'title_class' => 0, 'peerage' => 'None', 'officer_role' => 'none']);
    }

    private function countNamed(string $like): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'award WHERE name LIKE ?');
        $st->execute([$like . '%']);
        return (int) $st->fetchColumn();
    }

    public function testBoundary(): void
    {
        $id = $this->newAward();
        $this->assertBoundary('createAward', [], ['name' => "AC{$this->tag} new"], null, $this->idem());
        $this->assertBoundary('updateAward', ['award_id' => $id], ['title_class' => 5]);
        $this->assertBoundary('deleteAward', ['award_id' => $id]);
        $this->assertSame(0, $this->countNamed("AC{$this->tag} new"), 'no boundary case reached the domain');
        $this->assertSame(1, $this->countNamed("AC{$this->tag} base"));
        $this->assertSame(0, (int) $this->row($id)['title_class']);
    }

    public function testAnAdminCreatesAnAward(): void
    {
        $r = $this->send('POST', '/v2/awards', $this->admin, ['name' => "AC{$this->tag} Order", 'is_ladder' => true, 'title_class' => 3, 'peerage' => 'man_at_arms', 'officer_role' => 'other_officer'], null, $this->idem());
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame("/api/v2/awards/{$d['award_id']}", $this->header($r, 'Location'));
        $this->assertSame(['award_id' => $d['award_id'], 'name' => "AC{$this->tag} Order", 'is_ladder' => true, 'is_title' => false, 'title_class' => 3, 'peerage' => 'man_at_arms', 'officer_role' => 'other_officer', 'deprecated' => false], $d);
        $this->assertMatchesSchema($r, 'Award');
        $row = $this->row($d['award_id']);
        $this->assertSame('Man-At-Arms', $row['peerage']);
        $this->assertSame('other-officer', $row['officer_role']);
        // the public list shows it
        $list = $this->call('GET', '/v2/awards', ['query' => ['is_ladder' => 'true']]);
        $this->assertContains($d['award_id'], array_column($this->json($list)['data'], 'award_id'));
    }

    public function testCreateDefaultsAndValidation(): void
    {
        $r = $this->send('POST', '/v2/awards', $this->admin, ['name' => "  AC{$this->tag} Plain  "], null, $this->idem());
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame("AC{$this->tag} Plain", $d['name']);
        $this->assertFalse($d['is_ladder']);
        $this->assertFalse($d['is_title']);
        $this->assertSame('none', $d['peerage']);
        foreach ([['name' => '   '], ['name' => ''], [], ['name' => 'x', 'peerage' => 'duke'], ['name' => 'x', 'title_class' => -1], ['name' => 'x', 'is_ladder' => 'yes']] as $bad) {
            $this->assertProblem($this->send('POST', '/v2/awards', $this->admin, $bad, null, $this->idem()), 422, 'validation_failed');
        }
        $this->assertSame(1, $this->countNamed("AC{$this->tag}"));
    }

    public function testADuplicateNameIsConflict(): void
    {
        $this->newAward(['name' => "AC{$this->tag} Dup"]);
        $this->assertProblem($this->send('POST', '/v2/awards', $this->admin, ['name' => "AC{$this->tag} dup"], null, $this->idem()), 409, 'conflict');
        $this->assertSame(1, $this->countNamed("AC{$this->tag} Dup"));
    }

    public function testCreateReplaysOnTheSameIdempotencyKey(): void
    {
        $h = $this->idem();
        $first = $this->send('POST', '/v2/awards', $this->admin, ['name' => "AC{$this->tag} Once"], null, $h);
        $second = $this->send('POST', '/v2/awards', $this->admin, ['name' => "AC{$this->tag} Once"], null, $h);
        $this->assertSame(201, $first->status);
        $this->assertSame(201, $second->status);
        $this->assertSame($this->json($first)['data']['award_id'], $this->json($second)['data']['award_id']);
        $this->assertSame(1, $this->countNamed("AC{$this->tag} Once"));
    }

    public function testAnAdminOnAKeyWithoutAdminWriteIsInsufficientScope(): void
    {
        $id = $this->newAward();
        foreach (['org:write', 'admin:read', 'players:read'] as $scope) {
            $key = ['key_type' => 'secret', 'scopes' => [$scope], 'owner_mundane_id' => $this->admin];
            $this->assertProblem($this->send('POST', '/v2/awards', $this->admin, ['name' => "AC{$this->tag} nope"], $key, $this->idem()), 403, 'insufficient_scope');
            $this->assertProblem($this->send('PATCH', "/v2/awards/$id", $this->admin, ['title_class' => 9], $key), 403, 'insufficient_scope');
            $this->assertProblem($this->send('DELETE', "/v2/awards/$id", $this->admin, null, $key), 403, 'insufficient_scope');
        }
        $this->assertSame(0, $this->countNamed("AC{$this->tag} nope"));
        $this->assertSame(0, (int) $this->row($id)['title_class']);
    }

    public function testANonAdminOnAnAdminWriteKeyIsForbiddenAndNothingChanges(): void
    {
        $id = $this->newAward();
        $this->assertProblem($this->send('POST', '/v2/awards', $this->stranger, ['name' => "AC{$this->tag} nope"], null, $this->idem()), 403, 'forbidden');
        $this->assertProblem($this->send('PATCH', "/v2/awards/$id", $this->stranger, ['title_class' => 9]), 403, 'forbidden');
        $this->assertProblem($this->send('DELETE', "/v2/awards/$id", $this->stranger), 403, 'forbidden');
        $this->assertSame(0, $this->countNamed("AC{$this->tag} nope"));
        $this->assertNotEmpty($this->row($id), 'the award is still there');
        $this->assertSame(0, (int) $this->row($id)['title_class']);
    }

    public function testAnActingKeyNeverReachesTheRoutes(): void
    {
        // CO-5: admin:write is forbidden on acting keys, so the scope is dropped and the route refuses before the policy.
        $id = $this->newAward();
        $acting = ['key_type' => 'secret', 'scopes' => ['admin:write', 'org:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->admin];
        $this->assertProblem($this->call('POST', '/v2/awards', ['key' => $acting, 'body' => ['name' => "AC{$this->tag} nope"], 'headers' => $this->idem()]), 403, 'insufficient_scope');
        $this->assertProblem($this->call('PATCH', "/v2/awards/$id", ['key' => $acting, 'body' => ['title_class' => 9]]), 403, 'insufficient_scope');
        $this->assertProblem($this->call('DELETE', "/v2/awards/$id", ['key' => $acting]), 403, 'insufficient_scope');
        $publishable = ['key_type' => 'publishable', 'scopes' => ['admin:write']];
        $this->assertContains($this->call('DELETE', "/v2/awards/$id", ['key' => $publishable, 'actor' => $this->admin])->status, [401, 403]);
        $this->assertSame(0, $this->countNamed("AC{$this->tag} nope"));
        $this->assertNotEmpty($this->row($id));
    }

    public function testPatchChangesOnlyTheFieldsSent(): void
    {
        $id = $this->newAward(['title_class' => 4, 'peerage' => 'Knight', 'is_ladder' => 1]);
        $r = $this->send('PATCH', "/v2/awards/$id", $this->admin, ['name' => "AC{$this->tag} renamed", 'deprecated' => true]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Award');
        $d = $this->json($r)['data'];
        $this->assertSame("AC{$this->tag} renamed", $d['name']);
        $this->assertTrue($d['deprecated']);
        $this->assertTrue($d['is_ladder']);
        $this->assertSame(4, $d['title_class']);
        $this->assertSame('knight', $d['peerage']);
        $row = $this->row($id);
        $this->assertSame('1', (string) $row['deprecate']);
        $this->assertSame('1', (string) $row['is_ladder']);
        $un = $this->send('PATCH', "/v2/awards/$id", $this->admin, ['deprecated' => false, 'title_class' => 7]);
        $this->assertFalse($this->json($un)['data']['deprecated']);
        $this->assertSame(7, $this->json($un)['data']['title_class']);
        // an empty patch changes nothing
        $none = $this->send('PATCH', "/v2/awards/$id", $this->admin, []);
        $this->assertSame(200, $none->status);
        $this->assertSame(7, $this->json($none)['data']['title_class']);
    }

    public function testPatchCannotFlipIsLadderOrIsTitleOrSendUnknownFields(): void
    {
        $id = $this->newAward(['is_ladder' => 1]);
        foreach ([['is_ladder' => false], ['is_title' => true], ['award_id' => 5], ['crown_points' => 3], ['zz' => 1]] as $bad) {
            $r = $this->send('PATCH', "/v2/awards/$id", $this->admin, $bad);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains('body.' . array_key_first($bad), array_column($this->json($r)['errors'] ?? [], 'field'));
        }
        $row = $this->row($id);
        $this->assertSame('1', (string) $row['is_ladder']);
        $this->assertSame('0', (string) $row['is_title']);
    }

    public function testPatchRenameToATakenNameIsConflictAndBlankIsInvalid(): void
    {
        $a = $this->newAward(['name' => "AC{$this->tag} A"]);
        $this->newAward(['name' => "AC{$this->tag} B"]);
        $this->assertProblem($this->send('PATCH', "/v2/awards/$a", $this->admin, ['name' => "AC{$this->tag} b"]), 409, 'conflict');
        $this->assertProblem($this->send('PATCH', "/v2/awards/$a", $this->admin, ['name' => '  ']), 422, 'validation_failed');
        $this->assertSame("AC{$this->tag} A", $this->row($a)['name']);
        // renaming to its own name is fine
        $this->assertSame(200, $this->send('PATCH', "/v2/awards/$a", $this->admin, ['name' => "AC{$this->tag} A"])->status);
    }

    public function testPatchOfPeerageOrOfficeIsRefusedOnceTheAwardIsHeld(): void
    {
        $id = $this->newAward(['peerage' => 'None']);
        // free to change while nobody holds it
        $this->assertSame(200, $this->send('PATCH', "/v2/awards/$id", $this->admin, ['peerage' => 'master'])->status);
        $this->assertSame('Master', $this->row($id)['peerage']);
        $ka = $this->fx->insert('kingdomaward', ['kingdom_id' => $this->kingdom, 'award_id' => $id, 'name' => "AC{$this->tag} ka"]);
        $this->fx->insert('awards', ['kingdomaward_id' => $ka, 'award_id' => $id, 'mundane_id' => $this->stranger, 'kingdom_id' => $this->kingdom, 'rank' => 1, 'date' => '2001-01-01']);
        foreach ([['peerage' => 'knight'], ['officer_role' => 'kingdom']] as $change) {
            $r = $this->send('PATCH', "/v2/awards/$id", $this->admin, $change);
            $this->assertProblem($r, 409, 'conflict');
        }
        $this->assertSame('Master', $this->row($id)['peerage']);
        $this->assertSame('none', $this->row($id)['officer_role']);
        // the harmless fields still change, and a no-op peerage is not a change
        $this->assertSame(200, $this->send('PATCH', "/v2/awards/$id", $this->admin, ['title_class' => 9, 'peerage' => 'master'])->status);
        $this->assertSame(9, (int) $this->row($id)['title_class']);
    }

    public function testUnknownAwardIs404(): void
    {
        $this->assertProblem($this->send('PATCH', '/v2/awards/2147000000', $this->admin, ['title_class' => 1]), 404, 'not_found');
        $this->assertProblem($this->send('DELETE', '/v2/awards/2147000000', $this->admin), 404, 'not_found');
    }

    public function testDeleteRemovesAnUnusedAward(): void
    {
        $id = $this->newAward();
        $r = $this->send('DELETE', "/v2/awards/$id", $this->admin);
        $this->assertSame(204, $r->status, (string) $r->body);
        $this->assertSame([], $this->row($id));
        $this->assertProblem($this->send('DELETE', "/v2/awards/$id", $this->admin), 404, 'not_found');
    }

    public function testDeleteIsConflictWithACountWhileAnythingReferencesTheAward(): void
    {
        $id = $this->newAward();
        $ka = $this->fx->insert('kingdomaward', ['kingdom_id' => $this->kingdom, 'award_id' => $id, 'name' => "AC{$this->tag} ka"]);
        $r = $this->send('DELETE', "/v2/awards/$id", $this->admin);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertStringContainsString('1 kingdom awards', (string) $this->json($r)['detail']);
        $this->assertNotEmpty($this->row($id));

        $this->fx->insert('awards', ['kingdomaward_id' => $ka, 'award_id' => $id, 'mundane_id' => $this->stranger, 'kingdom_id' => $this->kingdom, 'rank' => 1, 'date' => '2001-01-01']);
        $this->fx->insert('awards', ['kingdomaward_id' => $ka, 'award_id' => $id, 'mundane_id' => $this->admin, 'kingdom_id' => $this->kingdom, 'rank' => 1, 'date' => '2001-01-02']);
        $r = $this->send('DELETE', "/v2/awards/$id", $this->admin);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertStringContainsString('2 player awards', (string) $this->json($r)['detail']);
        $this->assertNotEmpty($this->row($id), 'nothing cascades');
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "kingdomaward WHERE kingdomaward_id = $ka")->fetchColumn());
        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "awards WHERE award_id = $id")->fetchColumn());
    }

    public function testAPlayerAwardAloneBlocksTheDelete(): void
    {
        $id = $this->newAward();
        $this->fx->insert('awards', ['kingdomaward_id' => 0, 'award_id' => $id, 'mundane_id' => $this->stranger, 'kingdom_id' => $this->kingdom, 'rank' => 1, 'date' => '2001-01-01']);
        $r = $this->send('DELETE', "/v2/awards/$id", $this->admin);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertStringContainsString('1 player awards', (string) $this->json($r)['detail']);
        $this->assertNotEmpty($this->row($id));
    }

    public function testARecommendationOrCourtAwardAloneBlocksTheDelete(): void
    {
        $a = $this->newAward(['name' => "AC{$this->tag} rec"]);
        $this->fx->insert('recommendations', ['mundane_id' => $this->stranger, 'award_id' => $a, 'kingdomaward_id' => 0, 'rank' => 1, 'recommended_by_id' => $this->admin, 'date_recommended' => '2001-01-01', 'reason' => 'w26']);
        $this->assertProblem($this->send('DELETE', "/v2/awards/$a", $this->admin), 409, 'conflict');
        $b = $this->newAward(['name' => "AC{$this->tag} court"]);
        $this->fx->insert('court_award', ['award_id' => $b]);
        $this->assertProblem($this->send('DELETE', "/v2/awards/$b", $this->admin), 409, 'conflict');
        $this->assertNotEmpty($this->row($a));
        $this->assertNotEmpty($this->row($b));
    }

    public function testACustomTitleAliasBlocksTheDeleteAndTheStandingChange(): void
    {
        // A Custom Title row points at the catalogue award through alias_award_id; its own award_id is a sentinel.
        $id = $this->newAward(['peerage' => 'None']);
        $sentinel = $this->newAward(['name' => "AC{$this->tag} sentinel"]);
        $this->fx->insert('awards', ['kingdomaward_id' => 0, 'award_id' => $sentinel, 'alias_award_id' => $id, 'mundane_id' => $this->stranger, 'kingdom_id' => $this->kingdom, 'rank' => 0, 'date' => '2001-01-01', 'custom_name' => 'Sir Test']);
        $r = $this->send('DELETE', "/v2/awards/$id", $this->admin);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertStringContainsString('1 custom titles', (string) $this->json($r)['detail']);
        $this->assertNotEmpty($this->row($id), 'nothing removed');
        foreach ([['peerage' => 'knight'], ['officer_role' => 'kingdom']] as $change) {
            $this->assertProblem($this->send('PATCH', "/v2/awards/$id", $this->admin, $change), 409, 'conflict');
        }
        $this->assertSame('None', $this->row($id)['peerage']);
        $this->assertSame(200, $this->send('PATCH', "/v2/awards/$id", $this->admin, ['title_class' => 2])->status);
    }

    /** award_id => row for every award holding a reserved name (the real system rows of the shared database). @return array<int,array<string,mixed>> */
    private function reservedRows(): array
    {
        $in = implode(',', array_fill(0, count(ApiDataAwardCatalog::RESERVED_NAMES), '?'));
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . "award WHERE name IN ($in) ORDER BY award_id");
        $st->execute(ApiDataAwardCatalog::RESERVED_NAMES);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['award_id']] = $r;
        }
        return $out;
    }

    /** Puts a reserved row back if a refusal under test failed to refuse, so a red run cannot break the shared catalogue. */
    private function restore(array $before): void
    {
        foreach ($before as $id => $r) {
            if ($this->row($id) !== $r) {
                $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'award SET name = ?, peerage = ?, officer_role = ?, title_class = ?, deprecate = ? WHERE award_id = ?')
                    ->execute([$r['name'], $r['peerage'], $r['officer_role'], $r['title_class'], $r['deprecate'], $id]);
            }
        }
    }

    public function testNoAwardIsCreatedUnderAReservedNameInAnyCaseOrSpacing(): void
    {
        $before = $this->reservedRows();
        foreach (['Custom Title', 'custom title', '  CUSTOM   TITLE ', "Custom\u{00A0}Award", 'defender', 'MASTER', 'Weaponmaster', 'apprentice', 'Esquire'] as $name) {
            $r = $this->send('POST', '/v2/awards', $this->admin, ['name' => $name], null, $this->idem());
            $this->assertProblem($r, 409, 'conflict');
            $this->assertStringContainsString('reserved', (string) $this->json($r)['detail'], $name);
        }
        $this->assertSame($before, $this->reservedRows(), 'no row was added or changed');
        // a name that only contains a reserved one is free
        $this->assertSame(201, $this->send('POST', '/v2/awards', $this->admin, ['name' => "AC{$this->tag} Master of Tests"], null, $this->idem())->status);
    }

    public function testNoAwardIsRenamedToAReservedName(): void
    {
        $id = $this->newAward(['name' => "AC{$this->tag} plain"]);
        $before = $this->reservedRows();
        foreach (['Custom Title', 'custom  award', ' defender ', 'WEAPONMASTER', 'Esquire'] as $name) {
            $this->assertProblem($this->send('PATCH', "/v2/awards/$id", $this->admin, ['name' => $name]), 409, 'conflict');
        }
        $this->assertSame("AC{$this->tag} plain", $this->row($id)['name']);
        $this->assertSame($before, $this->reservedRows());
    }

    public function testAReservedAwardKeepsItsNameStandingAndRow(): void
    {
        $before = $this->reservedRows();
        $this->assertNotEmpty($before, 'the shared database carries the system awards');
        try {
            foreach ($before as $id => $r) {
                foreach ([$r['name'] . ' (free text)', strtolower($r['name']), strtoupper($r['name']), "AC{$this->tag} renamed"] as $name) {
                    $this->assertProblem($this->send('PATCH', "/v2/awards/$id", $this->admin, ['name' => $name]), 409, 'conflict');
                }
                $this->assertProblem($this->send('PATCH', "/v2/awards/$id", $this->admin, ['officer_role' => $r['officer_role'] === 'none' ? 'kingdom' : 'none']), 409, 'conflict');
                $this->assertProblem($this->send('PATCH', "/v2/awards/$id", $this->admin, ['peerage' => $r['peerage'] === 'Knight' ? 'none' : 'knight']), 409, 'conflict');
                $this->assertProblem($this->send('DELETE', "/v2/awards/$id", $this->admin), 409, 'conflict');
                // sending its own name unchanged is not a rename
                $this->assertSame(200, $this->send('PATCH', "/v2/awards/$id", $this->admin, ['name' => $r['name']])->status);
            }
            $this->assertSame($before, $this->reservedRows(), 'no reserved row changed');
        } finally {
            $this->restore($before);
        }
    }

    public function testTheRouteDescriptionsNameEveryReservedName(): void
    {
        $routes = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/orkservice/Api/spec/openapi.v2.json'), true)['paths'];
        $texts = [$routes['/v2/awards']['post']['description'], $routes['/v2/awards/{award_id}']['patch']['description'], $routes['/v2/awards/{award_id}']['delete']['description']];
        foreach (ApiDataAwardCatalog::RESERVED_NAMES as $name) {
            foreach ($texts as $text) {
                $this->assertStringContainsString("`$name`", $text);
            }
        }
        preg_match_all('/`([A-Z][a-z]+(?: [A-Z][a-z]+)?)`/', $texts[2], $m);
        $this->assertEqualsCanonicalizing(ApiDataAwardCatalog::RESERVED_NAMES, array_values(array_unique($m[1])), 'the delete text lists exactly the reserved names');
    }

    /**
     * Minors 2 and 4 of the wave 3D review: a catalogue write and a kingdom-award create both wait on the one catalogue
     * lock, and a wait that runs out is 503 `busy` with Retry-After (not 409), with nothing written.
     */
    public function testTheCatalogueLockSerialisesKingdomAwardCreatesAndContentionIs503Busy(): void
    {
        $id = $this->newAward(['name' => "AC{$this->tag} locked"]);
        $name = ApiNamedLock::lock_name('awardcatalog');
        $this->assertSame(1, (int) $this->pdo->query("SELECT GET_LOCK('$name', 0)")->fetchColumn());
        try {
            $patch = $this->send('PATCH', "/v2/awards/$id", $this->admin, ['title_class' => 4]);
            $ka = $this->send('POST', "/v2/kingdoms/{$this->kingdom}/awards", $this->admin, ['name' => "AC{$this->tag} ka", 'award_id' => $id], ['key_type' => 'secret', 'scopes' => ['admin:write', 'org:write'], 'owner_mundane_id' => $this->admin]);
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('$name')")->fetchColumn();
        }
        $this->assertProblem($patch, 503, 'busy');
        $this->assertSame((string) ApiDataAwardCatalog::BUSY_RETRY_AFTER, $this->header($patch, 'Retry-After'));
        $this->assertProblem($ka, 503, 'busy');
        $this->assertSame(0, (int) $this->row($id)['title_class']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "kingdomaward WHERE award_id = $id")->fetchColumn());
        // free again once released
        $this->assertSame(200, $this->send('PATCH', "/v2/awards/$id", $this->admin, ['title_class' => 4])->status);
    }

    /** Minor 1 of the wave 3D review, ruled informational: a deprecated award can still be offered by a kingdom. */
    public function testDeprecatedIsInformationalAndAKingdomMayStillOfferTheAward(): void
    {
        $id = $this->newAward(['name' => "AC{$this->tag} old"]);
        $this->assertSame(200, $this->send('PATCH', "/v2/awards/$id", $this->admin, ['deprecated' => true])->status);
        $this->assertSame('1', (string) $this->row($id)['deprecate']);
        try {
            $r = $this->send('POST', "/v2/kingdoms/{$this->kingdom}/awards", $this->admin, ['name' => "AC{$this->tag} ka", 'award_id' => $id], ['key_type' => 'secret', 'scopes' => ['admin:write', 'org:write'], 'owner_mundane_id' => $this->admin]);
            $this->assertSame(201, $r->status, (string) $r->body);
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'kingdomaward WHERE award_id = ?')->execute([$id]);
        }
    }

    public function testEveryWriteLeavesAnAuditRowAndNoMemcachedFlushIsReachable(): void
    {
        $r = $this->send('POST', '/v2/awards', $this->admin, ['name' => "AC{$this->tag} audited"], null, $this->idem());
        $this->assertSame(201, $r->status, (string) $r->body);
        $rows = array_values(array_filter($this->auditRows((string) $this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $rows);
        $src = (string) file_get_contents(dirname(__DIR__, 4) . '/system/lib/ork3/class.ApiDataAwardCatalog.php')
            . (string) file_get_contents(dirname(__DIR__, 4) . '/orkservice/Api/src/V2/Resources/AwardCatalogWriteResource.php');
        $code = '';
        foreach (token_get_all($src) as $t) {
            if (!is_array($t) || !in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $code .= is_array($t) ? $t[1] : $t;
            }
        }
        $src = $code;
        $this->assertDoesNotMatchRegularExpression('/->flush\(|Memcached|ghettocache|CacheFlush|->CreateAward\(|->EditAward\(|->RemoveAward\(/i', $src);
    }
}
