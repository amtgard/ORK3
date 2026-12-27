<?php

declare(strict_types=1);

/**
 * R-08.1: GET /v2/players (listPlayers), ruling P2-12. The matching rule is the point: persona for everyone;
 * given name, surname and username only for an admin or an officer of the kingdom or park the request names, and
 * only for that kingdom's or park's own players. The leak canaries assert the raw body never carries a username,
 * email or real name, and that a non-officer cannot find a player by one.
 */
final class PlayerSearchTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['players:read']];
    /** The admin tier needs admin:read among the effective scopes (G-17). */
    private const ADMIN_KEY = ['key_type' => 'secret', 'scopes' => ['players:read', 'admin:read']];

    private ApiFactsFixture $fx;
    private string $tag;
    private int $kingdom;
    private int $park;
    private int $farKingdom;
    private int $farPark;
    private int $principality;
    /** @var array<string,int> */
    private array $p = [];
    /** @var array<string,string> username per fixture player */
    private array $user = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $t = $this->tag = strtoupper(bin2hex(random_bytes(3)));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "SK$t", 'abbreviation' => 'SK', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "SKpark$t", 'abbreviation' => 'SP', 'active' => 'Active']);
        $this->farKingdom = $this->fx->insert('kingdom', ['name' => "SF$t", 'abbreviation' => 'SF', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->farPark = $this->fx->insert('park', ['kingdom_id' => $this->farKingdom, 'name' => "SFpark$t", 'abbreviation' => 'SG', 'active' => 'Active']);

        $this->principality = $this->fx->insert('kingdom', ['name' => "SP$t", 'abbreviation' => 'SQ', 'parent_kingdom_id' => $this->kingdom, 'active' => 'Active']);
        $prinPark = $this->fx->insert('park', ['kingdom_id' => $this->principality, 'name' => "SPpark$t", 'abbreviation' => 'SR', 'active' => 'Active']);

        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park];
        $far = ['kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark];
        $base = ['is_legend' => 0, 'penalty_box' => 0, 'restricted' => 0];
        $mk = function (string $key, array $v) use ($t, $base): void {
            $id = $this->fx->player($v + $base);
            $this->p[$key] = $id;
            $this->user[$key] = "su$key$t";
            $this->fx->updatePlayer($id, ['username' => $this->user[$key], 'email' => "$key.$t@example.org"]);
        };
        // The searchable cast: every persona carries ZQ$t so a search stays inside this fixture.
        $mk('bold', ['persona' => "ZQ$t Bold", 'given_name' => "Gwen$t", 'surname' => "Zorbatch$t"] + $home);
        $mk('restricted', ['persona' => "ZQ$t Quiet", 'given_name' => "Rhiannon$t", 'surname' => "Sekrit$t", 'restricted' => 1] + $home);
        $mk('farp', ['persona' => "ZQ$t Faraway", 'given_name' => "Farwin$t", 'surname' => "Distant$t"] + $far);
        $mk('prin', ['persona' => "PN$t Prin", 'given_name' => "Prinz$t", 'surname' => "Chi$t", 'kingdom_id' => $this->principality, 'park_id' => $prinPark]);
        $mk('obrien', ['persona' => "PN$t Fold", 'given_name' => "O\u{2019}Brien$t", 'surname' => "Fold$t"] + $home);
        $mk('pct', ['persona' => "PN$t 50%off_x"] + $home);
        $mk('suspended', ['persona' => "ZQ$t Suspended", 'suspended' => 1] + $home);
        $mk('retired', ['persona' => "ZQ$t Retired", 'active' => 0] + $home);
        $mk('legend', ['persona' => "ZQ$t Legend", 'is_legend' => 1] + $home);
        $mk('banned', ['persona' => "ZQ$t Banned", 'penalty_box' => 1] + $home);
        // The viewers.
        $mk('stranger', ['persona' => "VW$t Stranger", 'kingdom_id' => 0, 'park_id' => 0]);
        $mk('officer', ['persona' => "VW$t Officer"] + $home);
        $mk('kofficer', ['persona' => "VW$t KingdomOfficer"] + $home);
        $mk('farOfficer', ['persona' => "VW$t FarOfficer"] + $far);
        $mk('admin', ['persona' => "VW$t Admin"] + $far);
        $grant = fn (int $pl, array $scope, string $role) => $this->fx->insert('authorization', $scope + ['mundane_id' => $pl, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
        $grant($this->p['officer'], ['park_id' => $this->park], 'edit');
        $grant($this->p['kofficer'], ['kingdom_id' => $this->kingdom], 'edit');
        $grant($this->p['farOfficer'], ['park_id' => $this->farPark], 'edit');
        $grant($this->p['admin'], [], 'admin');
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    /** @return array{0:\Ork\Api\Kernel\Response,1:list<array<string,mixed>>} */
    private function search(string $q, array $extra = [], ?string $viewer = null, array $key = self::KEY): array
    {
        $r = $this->call('GET', '/v2/players', ['key' => $key, 'query' => ['q' => $q] + $extra] + ($viewer !== null ? ['actor' => $this->p[$viewer]] : []));
        return [$r, (array) ($this->json($r)['data'] ?? [])];
    }

    /** @return list<int> player ids of the fixture players found by $q */
    private function found(string $q, array $extra = [], ?string $viewer = null, array $key = self::KEY): array
    {
        [$r, $data] = $this->search($q, $extra, $viewer, $key);
        $this->assertSame(200, $r->status, (string) $r->body);
        $ids = array_map(static fn (array $h): int => (int) $h['player_id'], $data);
        sort($ids);
        return $ids;
    }

    private function ids(string ...$keys): array
    {
        $ids = array_map(fn (string $k): int => $this->p[$k], $keys);
        sort($ids);
        return $ids;
    }

    public function testBoundary(): void
    {
        $this->assertBoundary('listPlayers', []);
    }

    public function testPersonaMatchesForAnonymousKeyAndLeavesOutInactiveSuspendedAndLegends(): void
    {
        [$r, $data] = $this->search("ZQ{$this->tag}");
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerSummary');
        $ids = array_map(static fn (array $h): int => (int) $h['player_id'], $data);
        sort($ids);
        $this->assertSame($this->ids('bold', 'restricted', 'farp', 'banned'), $ids);
        $this->assertSame(4, $this->json($r)['meta']['count']);
        // `include_inactive` is retired only; `include_suspended` is its own flag; Legends need `include_legends`.
        $q = "ZQ{$this->tag}";
        $this->assertSame($this->ids('bold', 'restricted', 'farp', 'banned', 'retired'), $this->found($q, ['include_inactive' => 'true']));
        $this->assertSame($this->ids('bold', 'restricted', 'farp', 'banned', 'suspended'), $this->found($q, ['include_suspended' => 'true']));
        $this->assertSame($this->ids('bold', 'restricted', 'farp', 'banned', 'suspended', 'retired'), $this->found($q, ['include_inactive' => 'true', 'include_suspended' => 'true']));
        $this->assertSame($this->ids('bold', 'restricted', 'farp', 'banned', 'legend'), $this->found($q, ['include_legends' => 'true']));
    }

    public function testHitShapeForAStrangerHasNoNamesUsernameEmailOrBannedFlag(): void
    {
        [$r, $data] = $this->search("ZQ{$this->tag} Bold", [], 'stranger');
        $this->assertCount(1, $data);
        $this->assertSame([
            'player_id', 'persona', 'park_id', 'park_name', 'kingdom_id', 'kingdom_name', 'active', 'suspended', 'is_legend',
        ], array_keys($data[0]));
        $this->assertSame($this->park, $data[0]['park_id']);
        $this->assertSame("SKpark{$this->tag}", $data[0]['park_name']);
    }

    public function testBannedFlagIsOfficerOnly(): void
    {
        $banned = fn (?string $viewer) => array_values(array_filter(
            $this->search("ZQ{$this->tag} Banned", [], $viewer)[1],
            fn (array $h) => $h['player_id'] === $this->p['banned']
        ))[0];
        $this->assertArrayNotHasKey('banned', $banned('stranger'));
        $this->assertArrayNotHasKey('banned', $banned('farOfficer'));
        $this->assertTrue($banned('officer')['banned']);
        $this->assertTrue($banned('admin')['banned']);
    }

    public function testLeakCanaryRealNameUsernameAndEmailNeverAppearAndNeverMatchForNonOfficers(): void
    {
        $t = $this->tag;
        $terms = ["Zorbatch$t", "Gwen$t", "Sekrit$t", "Rhiannon$t", "Distant$t", $this->user['bold'], $this->user['restricted'], "bold.$t@example.org"];
        foreach ([null, 'stranger', 'farOfficer'] as $viewer) {
            foreach ($terms as $term) {
                $this->assertSame([], $this->found($term, [], $viewer), "viewer " . ($viewer ?? 'anonymous') . " matched by $term");
            }
            // A persona search over the whole cast never echoes a real name, username or email.
            [$r] = $this->search("ZQ$t", ['include_inactive' => 'true', 'include_suspended' => 'true', 'include_legends' => 'true'], $viewer);
            foreach ([...array_values($this->user), "Zorbatch$t", "Gwen$t", "Sekrit$t", "Rhiannon$t", "Farwin$t", "Distant$t", '@example.org'] as $secret) {
                $this->assertStringNotContainsString($secret, (string) $r->body, "leaked $secret");
            }
        }
    }

    public function testRestrictedPlayerIsFoundByPersonaButNeverByRealNameForAStranger(): void
    {
        $t = $this->tag;
        $this->assertContains($this->p['restricted'], $this->found("ZQ$t Quiet", [], 'stranger'));
        $this->assertSame([], $this->found("Sekrit$t", [], 'stranger'));
        $this->assertSame([], $this->found("Sekrit$t", ['park_id' => $this->park], 'stranger'));
        $this->assertSame([], $this->found("Sekrit$t", ['park_id' => $this->park, 'scope' => 'park_own'], null));
    }

    public function testOfficerMatchesRealNamesAndUsernamesOnlyInsideTheNamedParkAndOnlyForItsPlayers(): void
    {
        $t = $this->tag;
        $own = ['park_id' => $this->park];
        // Their own park's players, restricted included, by surname, given name and username.
        $this->assertSame($this->ids('bold'), $this->found("Zorbatch$t", $own, 'officer'));
        $this->assertSame($this->ids('bold'), $this->found("Gwen$t", $own, 'officer'));
        $this->assertSame($this->ids('restricted'), $this->found("Sekrit$t", $own, 'officer'));
        $this->assertSame($this->ids('bold'), $this->found($this->user['bold'], $own, 'officer'));
        // Not without naming the park or kingdom, and not for a player of another park.
        $this->assertSame([], $this->found("Zorbatch$t", [], 'officer'));
        $this->assertSame([], $this->found("Distant$t", $own, 'officer'));
        $this->assertSame([], $this->found($this->user['farp'], $own, 'officer'));
        // Still persona for everyone else.
        $this->assertContains($this->p['farp'], $this->found("ZQ$t Faraway", $own, 'officer'));
    }

    public function testKingdomOfficerMatchesAcrossTheKingdomOnlyWhenTheKingdomIsNamed(): void
    {
        $t = $this->tag;
        $this->assertSame($this->ids('bold'), $this->found("Zorbatch$t", ['kingdom_id' => $this->kingdom], 'kofficer'));
        $this->assertSame($this->ids('restricted'), $this->found("Sekrit$t", ['kingdom_id' => $this->kingdom, 'scope' => 'kingdom_own'], 'kofficer'));
        $this->assertSame([], $this->found("Distant$t", ['kingdom_id' => $this->kingdom], 'kofficer'));
        $this->assertSame([], $this->found("Zorbatch$t", [], 'kofficer'));
    }

    public function testAnOfficerCannotBorrowAnotherOrgsAuthorityByNamingIt(): void
    {
        $t = $this->tag;
        foreach ([['park_id' => $this->park], ['kingdom_id' => $this->kingdom], ['park_id' => $this->park, 'kingdom_id' => $this->kingdom, 'scope' => 'park_own']] as $named) {
            $this->assertSame([], $this->found("Zorbatch$t", $named, 'farOfficer'));
            $this->assertSame([], $this->found($this->user['restricted'], $named, 'farOfficer'));
        }
    }

    public function testAdminWithAdminReadMatchesRealNamesAndUsernamesEverywhere(): void
    {
        $t = $this->tag;
        $k = self::ADMIN_KEY;
        $this->assertSame($this->ids('bold'), $this->found("Zorbatch$t", [], 'admin', $k));
        $this->assertSame($this->ids('restricted'), $this->found("Sekrit$t", [], 'admin', $k));
        $this->assertSame($this->ids('farp'), $this->found($this->user['farp'], [], 'admin', $k));
        // Even with the admin tier, no real name or username is returned.
        [, $data] = $this->search("Zorbatch$t", [], 'admin', $k);
        $this->assertCount(1, $data);
        $body = json_encode($data); // the data only: `links.self` echoes the caller's own query string
        $this->assertStringNotContainsString("Zorbatch$t", $body);
        $this->assertStringNotContainsString($this->user['bold'], $body);
    }

    public function testAdminOnAKeyWithoutAdminReadMustNameAnOrgLikeAnOfficer(): void
    {
        $t = $this->tag;
        // No site-wide matching (G-17): the admin tier needs admin:read.
        $this->assertSame([], $this->found("Zorbatch$t", [], 'admin'));
        $this->assertSame([], $this->found($this->user['farp'], [], 'admin'));
        // Naming an org still works: an admin is an officer of every org.
        $this->assertSame($this->ids('bold'), $this->found("Zorbatch$t", ['park_id' => $this->park], 'admin'));
        $this->assertSame([], $this->found("Distant$t", ['park_id' => $this->park], 'admin'));
    }

    public function testLegendsAreHiddenByDefaultEvenForAnAdminAndOptInForAnyone(): void
    {
        $q = "ZQ{$this->tag} Legend";
        $this->assertSame([], $this->found($q, ['include_inactive' => 'true', 'include_suspended' => 'true'], 'admin', self::ADMIN_KEY));
        $this->assertSame([], $this->found($q, [], 'stranger'));
        $this->assertSame($this->ids('legend'), $this->found($q, ['include_legends' => 'true'], 'stranger'));
        $this->assertSame($this->ids('legend'), $this->found($q, ['include_legends' => 'true']));
        [, $data] = $this->search($q, ['include_legends' => 'true']);
        $this->assertTrue($data[0]['is_legend']);
        // Most Legends no longer play: asking for Legends finds an inactive one too.
        $this->fx->updatePlayer($this->p['legend'], ['active' => 0]);
        $this->assertSame($this->ids('legend'), $this->found($q, ['include_legends' => 'true']));
        $this->assertSame([], $this->found($q, ['include_inactive' => 'true']));
    }

    public function testKingdomOwnIncludesPrincipalitiesAndAParentOfficerMatchesTheirNames(): void
    {
        $t = $this->tag;
        $q = "PN$t";
        $this->assertContains($this->p['prin'], $this->found($q, ['scope' => 'kingdom_own', 'kingdom_id' => $this->kingdom]));
        $this->assertNotContains($this->p['prin'], $this->found($q, ['scope' => 'kingdom_exclude', 'kingdom_id' => $this->kingdom]));
        $this->assertSame([$this->p['prin']], $this->found($q, ['scope' => 'kingdom_own', 'kingdom_id' => $this->principality]));
        // The parent kingdom's officer matches a principality player by real name when naming the parent kingdom.
        $this->assertSame($this->ids('prin'), $this->found("Chi$t", ['kingdom_id' => $this->kingdom], 'kofficer'));
        $this->assertSame([], $this->found("Chi$t", ['kingdom_id' => $this->kingdom], 'farOfficer'));
        $this->assertSame([], $this->found("Chi$t", ['kingdom_id' => $this->kingdom], 'officer'));
    }

    public function testAParkOfficerNamingTheirOwnKingdomIsNotWidened(): void
    {
        $t = $this->tag;
        // officer holds the park only: naming the kingdom grants nothing, naming the park grants that park alone.
        $this->assertSame([], $this->found("Zorbatch$t", ['kingdom_id' => $this->kingdom], 'officer'));
        $this->assertSame([], $this->found("Chi$t", ['kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'scope' => 'kingdom_own'], 'officer'));
        $this->assertSame($this->ids('bold'), $this->found("Zorbatch$t", ['kingdom_id' => $this->kingdom, 'park_id' => $this->park], 'officer'));
    }

    public function testOfficerNameClauseFoldsPunctuationLikeTheTerm(): void
    {
        $t = $this->tag;
        $own = ['park_id' => $this->park];
        $this->assertSame($this->ids('obrien'), $this->found("O'Brien$t", $own, 'officer'));
        $this->assertSame($this->ids('obrien'), $this->found("O\u{2019}Brien$t", $own, 'officer'));
        // A stranger still cannot find it by the real name, folded or not.
        $this->assertSame([], $this->found("O'Brien$t", [], 'stranger'));
    }

    public function testLikeWildcardsMatchLiterallyAndPositively(): void
    {
        $t = $this->tag;
        $this->assertSame($this->ids('pct'), $this->found("PN$t 50%off_x"));
        $this->assertSame([], $this->found("PN$t 50%of__x"));
        $this->assertSame([], $this->found("PN{$t}%Fold"));
    }

    public function testScopesNarrowAndRank(): void
    {
        $q = "ZQ{$this->tag}";
        $this->assertSame($this->ids('farp'), $this->found($q, ['scope' => 'park_own', 'park_id' => $this->farPark]));
        $this->assertSame($this->ids('bold', 'restricted', 'banned'), $this->found($q, ['scope' => 'kingdom_own', 'kingdom_id' => $this->kingdom]));
        $this->assertSame($this->ids('farp'), $this->found($q, ['scope' => 'kingdom_exclude', 'kingdom_id' => $this->kingdom]));
        $this->assertSame($this->ids('bold', 'restricted', 'banned'), $this->found($q, ['scope' => 'park_exclude', 'park_id' => $this->farPark]));
        // `all` ranks the named park first without dropping anyone.
        [, $data] = $this->search($q, ['scope' => 'park_all', 'park_id' => $this->farPark]);
        $this->assertCount(4, $data);
        $this->assertSame($this->p['farp'], $data[0]['player_id']);
        [, $data] = $this->search($q, ['park_id' => $this->park]);
        $this->assertSame($this->farKingdom, $data[3]['kingdom_id']);
    }

    public function testInputIsBoundAndWildcardsAreLiteral(): void
    {
        $this->assertSame([], $this->found("ZQ' OR '1'='1"));
        $this->assertSame([], $this->found("%%"));
        $this->assertSame([], $this->found("__"));
        $this->assertSame([], $this->found("ZQ\\"));
        $this->assertSame([], $this->found("x'; DROP TABLE ork_mundane; --"));
    }

    public function testValidation(): void
    {
        $r = $this->call('GET', '/v2/players', ['key' => self::KEY, 'query' => ['q' => 'a']]);
        $this->assertProblem($r, 422, 'validation_failed');
        $r = $this->call('GET', '/v2/players', ['key' => self::KEY, 'query' => ['q' => '  a ']]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('query.q', $this->json($r)['errors'][0]['field']);
        $r = $this->call('GET', '/v2/players', ['key' => self::KEY, 'query' => ['q' => 'abc', 'scope' => 'park_own']]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame('query.park_id', $this->json($r)['errors'][0]['field']);
        $r = $this->call('GET', '/v2/players', ['key' => self::KEY, 'query' => ['q' => 'abc', 'scope' => 'kingdom_exclude']]);
        $this->assertSame('query.kingdom_id', $this->json($r)['errors'][0]['field']);
        $r = $this->call('GET', '/v2/players', ['key' => self::KEY, 'query' => ['q' => 'abc', 'scope' => 'planet']]);
        $this->assertProblem($r, 422, 'validation_failed');
        $r = $this->call('GET', '/v2/players', ['key' => self::KEY, 'query' => ['q' => 'abc', 'limit' => '51']]);
        $this->assertProblem($r, 422, 'validation_failed');
        $r = $this->call('GET', '/v2/players', ['key' => self::KEY, 'query' => ['q' => str_repeat('a', 101)]]);
        $this->assertProblem($r, 422, 'validation_failed');
        $r = $this->call('GET', '/v2/players', ['key' => self::KEY, 'query' => ['limit' => '5']]);
        $this->assertProblem($r, 422, 'validation_failed');
    }

    public function testLimitCapsTheResult(): void
    {
        [, $data] = $this->search("ZQ{$this->tag}", ['limit' => '2']);
        $this->assertCount(2, $data);
    }

    public function testScopeKeyIsRequiredAndResponseIsNotCacheable(): void
    {
        $r = $this->call('GET', '/v2/players', ['key' => ['key_type' => 'secret', 'scopes' => ['attendance:read']], 'query' => ['q' => 'abc']]);
        $this->assertProblem($r, 403, 'insufficient_scope');
        [$r] = $this->search("ZQ{$this->tag}", [], 'stranger');
        $this->assertStringContainsString('no-store', $this->header($r, 'Cache-Control'));
    }
}
