<?php

declare(strict_types=1);

/**
 * R-08.2: GET /v2/search (searchAll) and GET /v2/search/locations (searchLocations), ruling P2-12. Both are public
 * routes whose answer widens with a session token only in what MATCHES (never in what is returned): the leak
 * canaries assert no username, email or real name is ever in a response, and that a stranger, an anonymous caller
 * and another kingdom's officer cannot find a player by one.
 */
final class SearchTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'publishable', 'scopes' => []];
    /** The admin tier needs admin:read among the effective scopes (G-17). */
    private const ADMIN_KEY = ['key_type' => 'secret', 'scopes' => ['admin:read']];

    private ApiFactsFixture $fx;
    private string $tag;
    private int $kingdom;
    private int $park;
    private int $farKingdom;
    private int $farPark;
    private int $principality;
    /** @var array<string,int> */
    private array $p = [];
    /** @var array<string,string> */
    private array $user = [];
    /** @var array<string,int> */
    private array $e = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $t = $this->tag = strtoupper(bin2hex(random_bytes(3)));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "XQ$t Realm", 'abbreviation' => 'XQ', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "XQ$t Grove", 'abbreviation' => 'XG', 'active' => 'Active']);
        $this->farKingdom = $this->fx->insert('kingdom', ['name' => "XQ$t Farland", 'abbreviation' => 'XF', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->farPark = $this->fx->insert('park', ['kingdom_id' => $this->farKingdom, 'name' => "XQ$t Farpark", 'abbreviation' => 'XP', 'active' => 'Active']);
        $this->fx->insert('kingdom', ['name' => "XQ$t Retired Realm", 'abbreviation' => 'XR', 'parent_kingdom_id' => 0, 'active' => 'Retired']);
        $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "XQ$t Retired Park", 'abbreviation' => 'XT', 'active' => 'Retired']);
        $this->fx->insert('unit', ['name' => "XQ$t Company", 'type' => 'Company', 'active' => 'Active']);
        $this->fx->insert('unit', ['name' => "XQ$t Retired Unit", 'type' => 'Household', 'active' => 'Retired']);

        $this->principality = $this->fx->insert('kingdom', ['name' => "PZ$t Principality", 'abbreviation' => 'XI', 'parent_kingdom_id' => $this->kingdom, 'active' => 'Active']);
        $prinPark = $this->fx->insert('park', ['kingdom_id' => $this->principality, 'name' => "PZ$t Prinpark", 'abbreviation' => 'XJ', 'active' => 'Active']);

        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park];
        $far = ['kingdom_id' => $this->farKingdom, 'park_id' => $this->farPark];
        $base = ['is_legend' => 0, 'penalty_box' => 0, 'restricted' => 0];
        $mk = function (string $key, array $v) use ($t, $base): void {
            $id = $this->fx->player($v + $base);
            $this->p[$key] = $id;
            $this->user[$key] = "xu$key$t";
            $this->fx->updatePlayer($id, ['username' => $this->user[$key], 'email' => "$key.$t@example.org"]);
        };
        $mk('bold', ['persona' => "XQ$t Bold", 'given_name' => "Gwen$t", 'surname' => "Zorbatch$t"] + $home);
        $mk('restricted', ['persona' => "XQ$t Quiet", 'given_name' => "Rhiannon$t", 'surname' => "Sekrit$t", 'restricted' => 1] + $home);
        $mk('farp', ['persona' => "XQ$t Faraway", 'given_name' => "Farwin$t", 'surname' => "Distant$t"] + $far);
        $mk('prin', ['persona' => "PZ$t Prin", 'given_name' => "Prinz$t", 'surname' => "Chi$t", 'kingdom_id' => $this->principality, 'park_id' => $prinPark]);
        $mk('obrien', ['persona' => "PZ$t Fold", 'given_name' => "O\u{2019}Brien$t", 'surname' => "Fold$t"] + $home);
        $mk('pct', ['persona' => "PZ$t 50%off_x"] + $home);
        $mk('suspended', ['persona' => "XQ$t Suspended", 'suspended' => 1] + $home);
        $mk('legend', ['persona' => "XQ$t Legend", 'is_legend' => 1] + $home);
        $mk('stranger', ['persona' => "VX$t Stranger", 'kingdom_id' => 0, 'park_id' => 0]);
        $mk('officer', ['persona' => "VX$t Officer"] + $home);
        $mk('farOfficer', ['persona' => "VX$t FarOfficer"] + $far);
        $mk('admin', ['persona' => "VX$t Admin"] + $far);
        $grant = fn (int $pl, array $scope, string $role) => $this->fx->insert('authorization', $scope + ['mundane_id' => $pl, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
        $this->p['kofficer'] = $this->fx->player(['persona' => "VX$t KOfficer", 'kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'is_legend' => 0, 'penalty_box' => 0, 'restricted' => 0]);
        $grant($this->p['kofficer'], ['kingdom_id' => $this->kingdom], 'edit');
        $grant($this->p['officer'], ['park_id' => $this->park], 'edit');
        $grant($this->p['farOfficer'], ['park_id' => $this->farPark], 'edit');
        $grant($this->p['admin'], [], 'admin');

        // Events: a published one on the day, a draft one on the day, a published one on another day.
        $ev = fn (string $key, string $name, string $status, string $start, string $end) => $this->e[$key] = $this->fx->insert('event', [
            'kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'unit_id' => 0, 'mundane_id' => $this->p['officer'], 'name' => $name, 'status' => $status,
        ]);
        $ev('pub', "XQ$t Melee", 'published', '', '');
        $ev('draft', "XQ$t Secret Melee", 'draft', '', '');
        $ev('other', "XQ$t Later Melee", 'published', '', '');
        foreach (['pub' => ['2031-06-14 09:00:00', '2031-06-15 17:00:00'], 'draft' => ['2031-06-14 09:00:00', '2031-06-14 17:00:00'], 'other' => ['2031-08-01 09:00:00', '2031-08-02 17:00:00']] as $k => [$s, $en]) {
            $this->e["occ_$k"] = $this->fx->insert('event_calendardetail', ['event_id' => $this->e[$k], 'event_start' => $s, 'event_end' => $en, 'current' => 1]);
        }
        // The draft event is fully dressed: a schedule item and a staff row must not make it listable.
        $this->fx->insert('event_schedule', ['event_calendardetail_id' => $this->e['occ_draft']]);
        $this->fx->insert('event_staff', ['event_calendardetail_id' => $this->e['occ_draft'], 'mundane_id' => $this->p['officer'], 'role_name' => 'Marshal']);
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    private function get(string $path, array $query, ?string $viewer = null, bool $withKey = true, array $key = self::KEY): \Ork\Api\Kernel\Response
    {
        return $this->call('GET', $path, ($withKey ? ['key' => $key] : []) + ['query' => $query] + ($viewer !== null ? ['actor' => $this->p[$viewer]] : []));
    }

    /** @return list<array<string,mixed>> */
    private function hits(string $q, array $extra = [], ?string $viewer = null, bool $withKey = true, array $key = self::KEY): array
    {
        $r = $this->get('/v2/search', ['q' => $q] + $extra, $viewer, $withKey, $key);
        $this->assertSame(200, $r->status, (string) $r->body);
        return (array) $this->json($r)['data'];
    }

    /** @return list<string> "kind:id" of every hit */
    private function keys(array $hits): array
    {
        $k = array_map(static fn (array $h): string => $h['kind'] . ':' . $h['id'], $hits);
        sort($k);
        return $k;
    }

    private function playerKeys(string ...$keys): array
    {
        $k = array_map(fn (string $x): string => 'player:' . $this->p[$x], $keys);
        sort($k);
        return $k;
    }

    private function playersOf(array $hits): array
    {
        return $this->keys(array_values(array_filter($hits, static fn (array $h): bool => $h['kind'] === 'player')));
    }

    public function testBoundary(): void
    {
        $this->assertBoundary('searchAll', []);
        $this->assertBoundary('searchLocations', []);
    }

    public function testNoKeyIsEnoughAndSharedShapeIsValid(): void
    {
        $r = $this->get('/v2/search', ['q' => "XQ{$this->tag}", 'focus' => 'park'], null, false);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SearchHit');
        $hits = $this->json($r)['data'];
        $this->assertSame(['park:' . $this->park, 'park:' . $this->farPark], array_values(array_intersect($this->keys($hits), ['park:' . $this->park, 'park:' . $this->farPark])));
        $first = $hits[0];
        $this->assertSame(['kind', 'id', 'name', 'abbreviation', 'kingdom_id', 'kingdom_name', 'park_id', 'park_name', 'unit_type', 'active'], array_keys($first));
    }

    public function testAllKindsAndInactiveRules(): void
    {
        $t = $this->tag;
        $hits = $this->hits("XQ$t");
        $names = array_column($hits, 'name');
        $this->assertContains("XQ$t Bold", $names);
        $this->assertContains("XQ$t Grove", $names);
        $this->assertContains("XQ$t Realm", $names);
        $this->assertContains("XQ$t Company", $names);
        foreach (["XQ$t Retired Realm", "XQ$t Retired Park", "XQ$t Retired Unit", "XQ$t Suspended", "XQ$t Legend"] as $absent) {
            $this->assertNotContains($absent, $names);
        }
        $all = array_column($this->hits("XQ$t", ['focus' => 'kingdom', 'include_inactive' => 'true']), 'name');
        $this->assertContains("XQ$t Retired Realm", $all);
        $parks = array_column($this->hits("XQ$t", ['focus' => 'park', 'include_inactive' => 'true']), 'name');
        $this->assertContains("XQ$t Retired Park", $parks);
        $units = $this->hits("XQ$t", ['focus' => 'unit', 'include_inactive' => 'true']);
        $this->assertContains("XQ$t Retired Unit", array_column($units, 'name'));
        $this->assertContains('household', array_column($units, 'unit_type'));
        $players = array_column($this->hits("XQ$t", ['focus' => 'player', 'include_inactive' => 'true']), 'name');
        $this->assertNotContains("XQ$t Suspended", $players); // include_inactive is retired only
        $players = array_column($this->hits("XQ$t", ['focus' => 'player', 'include_suspended' => 'true']), 'name');
        $this->assertContains("XQ$t Suspended", $players);
        $this->assertNotContains("XQ$t Legend", $players);
        $legends = array_column($this->hits("XQ$t", ['focus' => 'player', 'include_legends' => 'true']), 'name');
        $this->assertContains("XQ$t Legend", $legends);
        // Hidden by default even for an admin.
        $admin = array_column($this->hits("XQ$t", ['focus' => 'player', 'include_inactive' => 'true', 'include_suspended' => 'true'], 'admin', true, self::ADMIN_KEY), 'name');
        $this->assertNotContains("XQ$t Legend", $admin);
    }

    public function testFocusReturnsOnlyThatKind(): void
    {
        foreach (['player', 'park', 'kingdom', 'unit'] as $kind) {
            $kinds = array_unique(array_column($this->hits("XQ{$this->tag}", ['focus' => $kind]), 'kind'));
            $this->assertSame([$kind], array_values($kinds), $kind);
        }
    }

    public function testLeakCanaryNoRealNameUsernameOrEmailAndNoMatchByThem(): void
    {
        $t = $this->tag;
        $secrets = [...array_values($this->user), "Zorbatch$t", "Gwen$t", "Sekrit$t", "Rhiannon$t", "Farwin$t", "Distant$t", '@example.org'];
        foreach ([[null, false], [null, true], ['stranger', true], ['farOfficer', true]] as [$viewer, $withKey]) {
            foreach (["Zorbatch$t", "Sekrit$t", "Gwen$t", $this->user['bold'], $this->user['restricted'], "Distant$t"] as $term) {
                $this->assertSame([], $this->hits($term, ['park_id' => $this->park, 'kingdom_id' => $this->kingdom], $viewer, $withKey), "matched by $term");
            }
            $r = $this->get('/v2/search', ['q' => "XQ$t", 'focus' => 'player', 'include_inactive' => 'true'], $viewer, $withKey);
            $this->assertSame(200, $r->status);
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString($secret, json_encode($this->json($r)['data']), "leaked $secret");
            }
        }
    }

    public function testRestrictedPlayerMatchesByPersonaOnly(): void
    {
        $t = $this->tag;
        $this->assertSame($this->playerKeys('restricted'), $this->playersOf($this->hits("XQ$t Quiet", ['focus' => 'player'], 'stranger')));
        $this->assertSame([], $this->hits("Sekrit$t", [], 'stranger'));
    }

    public function testOfficerAndAdminMatchByNameInTheirOwnOrgOnly(): void
    {
        $t = $this->tag;
        $own = ['park_id' => $this->park];
        $this->assertSame($this->playerKeys('bold'), $this->keys($this->hits("Zorbatch$t", $own, 'officer')));
        $this->assertSame($this->playerKeys('restricted'), $this->keys($this->hits($this->user['restricted'], $own, 'officer')));
        $this->assertSame([], $this->hits("Zorbatch$t", [], 'officer'));
        $this->assertSame([], $this->hits("Distant$t", $own, 'officer'));
        $this->assertSame([], $this->hits("Zorbatch$t", $own, 'farOfficer'));
        $this->assertSame($this->playerKeys('bold'), $this->keys($this->hits("Zorbatch$t", [], 'admin', true, self::ADMIN_KEY)));
        $this->assertSame($this->playerKeys('farp'), $this->keys($this->hits("Distant$t", [], 'admin', true, self::ADMIN_KEY)));
        // An admin on a key without admin:read (G-17) matches only inside a named org, like an officer.
        $this->assertSame([], $this->hits("Zorbatch$t", [], 'admin'));
        $this->assertSame($this->playerKeys('bold'), $this->keys($this->hits("Zorbatch$t", ['park_id' => $this->park], 'admin')));
        $this->assertSame([], $this->hits("Distant$t", ['park_id' => $this->park], 'admin'));
    }

    public function testParkOfficerNamingTheirKingdomIsNotWidenedAndKingdomOfficerReachesPrincipalities(): void
    {
        $t = $this->tag;
        $this->assertSame([], $this->hits("Chi$t", ['kingdom_id' => $this->kingdom], 'officer'));
        $this->assertSame([], $this->hits("Zorbatch$t", ['kingdom_id' => $this->kingdom], 'officer'));
        $this->assertSame($this->playerKeys('prin'), $this->keys($this->hits("Chi$t", ['kingdom_id' => $this->kingdom], 'kofficer')));
        $this->assertSame($this->playerKeys('bold'), $this->keys($this->hits("Zorbatch$t", ['kingdom_id' => $this->kingdom], 'kofficer')));
    }

    public function testOfficerNameClauseFoldsPunctuationAndLikeEscapingIsLiteral(): void
    {
        $t = $this->tag;
        $own = ['park_id' => $this->park];
        $this->assertSame($this->playerKeys('obrien'), $this->keys($this->hits("O'Brien$t", $own, 'officer')));
        $this->assertSame([], $this->hits("O'Brien$t", [], 'stranger'));
        $this->assertSame($this->playerKeys('pct'), $this->keys($this->hits("PZ$t 50%off_x")));
        $this->assertSame([], $this->hits("PZ$t 50%of__x"));
        $this->assertSame([], $this->hits("PZ{$t}%Fold"));
    }

    public function testRankingPrefersTheNamedPark(): void
    {
        $hits = $this->hits("XQ{$this->tag}", ['focus' => 'park', 'park_id' => $this->farPark]);
        $this->assertSame($this->farPark, $hits[0]['id']);
        $hits = $this->hits("XQ{$this->tag}", ['focus' => 'park', 'park_id' => $this->park]);
        $this->assertSame($this->park, $hits[0]['id']);
    }

    public function testInputIsBound(): void
    {
        foreach (["XQ' OR '1'='1", '%%', '__', "XQ\\", "x'; DROP TABLE ork_mundane; --"] as $q) {
            $this->assertSame([], $this->hits($q), $q);
        }
    }

    public function testValidation(): void
    {
        foreach ([['q' => 'a'], ['q' => '  a '], ['q' => str_repeat('a', 101)], [], ['q' => 'abc', 'focus' => 'event'], ['q' => 'abc', 'include_inactive' => 'maybe']] as $query) {
            $this->assertProblem($this->get('/v2/search', $query), 422, 'validation_failed');
        }
        $r = $this->get('/v2/search', ['q' => ' a']);
        $this->assertSame('query.q', $this->json($r)['errors'][0]['field']);
        foreach ([['q' => 'a'], ['q' => 'abc', 'date' => 'tomorrow'], ['q' => 'abc', 'date' => '2031-13-45'], []] as $query) {
            $this->assertProblem($this->get('/v2/search/locations', $query), 422, 'validation_failed');
        }
    }

    public function testLocationsListPublishedEventsOnTheDateAndNeverDrafts(): void
    {
        $t = $this->tag;
        $r = $this->get('/v2/search/locations', ['q' => "XQ$t", 'date' => '2031-06-14'], null, false);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'SearchLocationHit');
        $hits = $this->json($r)['data'];
        $byKind = [];
        foreach ($hits as $h) {
            $byKind[$h['kind']][] = $h['name'];
        }
        $this->assertSame(["XQ$t Melee"], $byKind['event']);
        $this->assertContains("XQ$t Realm", $byKind['kingdom']);
        $this->assertContains("XQ$t Grove", $byKind['park']);
        // Retired kingdoms and parks are listed, flagged, because they matter for past dates.
        $this->assertContains("XQ$t Retired Realm", $byKind['kingdom']);
        $this->assertContains("XQ$t Retired Park", $byKind['park']);
        $flags = array_column($hits, 'active', 'name');
        $this->assertFalse($flags["XQ$t Retired Realm"]);
        $this->assertFalse($flags["XQ$t Retired Park"]);
        $this->assertTrue($flags["XQ$t Realm"]);
        $this->assertTrue($flags["XQ$t Melee"]);
        $event = array_values(array_filter($hits, static fn (array $h): bool => $h['kind'] === 'event'))[0];
        $this->assertSame($this->e['pub'], $event['event_id']);
        $this->assertSame($this->e['occ_pub'], $event['occurrence_id']);
        $this->assertSame($this->park, $event['park_id']);
        $this->assertSame("XQ$t Realm: XQ$t Grove: XQ$t Melee", $event['label']);
        $this->assertStringNotContainsString('Secret', (string) $r->body);
    }

    public function testLocationsDateSelectsOccurrencesAndDraftStaysHiddenEvenForItsCreator(): void
    {
        $t = $this->tag;
        $names = fn (string $date, ?string $viewer = null) => array_column(array_filter(
            (array) $this->json($this->get('/v2/search/locations', ['q' => "XQ$t", 'date' => $date], $viewer))['data'],
            static fn (array $h): bool => $h['kind'] === 'event'
        ), 'name');
        $this->assertSame(["XQ$t Melee"], $names('2031-06-15'));   // the multi-day event's second day
        $this->assertSame([], $names('2031-06-16'));
        $this->assertSame(["XQ$t Later Melee"], $names('2031-08-01'));
        // The event picker is a public list: the draft's creator (the officer fixture) does not see it here either.
        $this->assertSame(["XQ$t Melee"], $names('2031-06-14', 'officer'));
    }

    public function testLocationsWildcardsAndQuotesAreLiteral(): void
    {
        foreach (["XQ' OR '1'='1", '%%', '__'] as $q) {
            $this->assertSame([], (array) $this->json($this->get('/v2/search/locations', ['q' => $q]))['data'], $q);
        }
    }

    public function testPublicRoutesAreNotSharedCachedAcrossActors(): void
    {
        $r = $this->get('/v2/search', ['q' => "XQ{$this->tag}"], 'stranger');
        $this->assertStringContainsString('no-store', $this->header($r, 'Cache-Control'));
    }
}
