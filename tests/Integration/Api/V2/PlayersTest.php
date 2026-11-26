<?php

declare(strict_types=1);

/**
 * F-28: the Players reference resource through the real kernel and the compiled routes (run
 * `php tools/api-spec/build.php` first). This is the shape every v2 resource test copies:
 *
 *   - extends ApiTestCase (one connection, keys and sessions from the fixtures, cleanup in tearDown);
 *   - assertBoundary() once per route for the generic cases (key, scope, actor, credentials in query, body);
 *   - one test per viewer tier: anonymous key, authenticated stranger, self, home-park officer, other-kingdom
 *     officer, admin; each asserts the exact property set the tier sees and the response against its schema;
 *   - the data it needs is seeded in setUp and removed in tearDown; no real account is logged in.
 */
final class PlayersTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['players:read', 'attendance:read', 'players:sensitive']];

    /** Properties every viewer sees (the schema's `public` set). */
    private const PUBLIC = [
        'player_id', 'persona', 'park_id', 'kingdom_id', 'active', 'suspended', 'is_legend', 'legend_year', 'pronouns',
        'park_member_since', 'about_persona', 'about_story', 'heraldry_url', 'image_url',
    ];
    /** Properties behind player.self_or_officer. */
    private const PRIVATE = ['other_name', 'waivered', 'restricted', 'suspended_at', 'suspended_until', 'suspension_reason'];

    private ApiFactsFixture $fx;
    private int $kingdom;
    private int $park;
    private int $target;      // the player viewed: home park $park, opted in to given name and email, not surname
    private int $stranger;    // signed in, no authority
    private int $officer;     // edit authority over $park
    private int $farOfficer;  // edit authority over a park in another kingdom
    private int $admin;
    /** @var list<int> attendance ids of $target, newest first */
    private array $attendance = [];
    /** @var list<int> mundane_design rows to remove (the table has no auto-increment key, so the fixture cannot track them) */
    private array $designs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $tag = bin2hex(random_bytes(2));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "PLT$tag", 'abbreviation' => 'PL', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "PLTpark$tag", 'abbreviation' => 'PP', 'active' => 'Active']);
        $farKingdom = $this->fx->insert('kingdom', ['name' => "PLTfar$tag", 'abbreviation' => 'PF', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $farPark = $this->fx->insert('park', ['kingdom_id' => $farKingdom, 'name' => "PLTfarpark$tag", 'abbreviation' => 'PF', 'active' => 'Active']);

        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park];
        $plain = ['has_heraldry' => 0, 'has_image' => 0, 'is_legend' => 0, 'legend_year' => 0, 'waivered' => 0, 'suspended_at' => null, 'suspension' => ''];
        $this->target = $this->fx->player([
            'persona' => 'Target Persona', 'given_name' => 'Given', 'surname' => 'Sur', 'email' => 'target@example.org',
            'other_name' => 'Other', 'waivered' => 1, 'park_member_since' => '2015-04-11',
        ] + $home + $plain);
        $this->design($this->target, ['show_mundane_first' => 1, 'show_mundane_last' => 0, 'show_email' => 1, 'about_persona' => 'A wandering bard.']);
        $this->stranger = $this->fx->player(['kingdom_id' => 0, 'park_id' => 0] + $plain);
        $this->officer = $this->fx->player($home + $plain);
        $this->farOfficer = $this->fx->player(['kingdom_id' => $farKingdom, 'park_id' => $farPark] + $plain);
        $this->admin = $this->fx->player(['kingdom_id' => $farKingdom, 'park_id' => $farPark] + $plain);
        $grant = fn (int $p, array $scope, string $role) => $this->fx->insert('authorization', $scope + ['mundane_id' => $p, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
        $grant($this->officer, ['park_id' => $this->park], 'edit');
        $grant($this->farOfficer, ['park_id' => $farPark], 'edit');
        $grant($this->admin, [], 'admin');

        // Four sign-ins: two on the same day, so the keyset's tie-break on the id matters.
        $class = (int) $this->pdo->query('SELECT class_id FROM ' . DB_PREFIX . 'class ORDER BY class_id LIMIT 1')->fetchColumn();
        foreach (['2026-10-03', '2026-10-10', '2026-10-10', '2026-10-17'] as $i => $date) {
            $this->attendance[] = $this->signIn($date, $class, "n$i");
        }
        $this->attendance = array_reverse($this->attendance); // newest first: the 17th, then the 10th (higher id first)
    }

    protected function tearDown(): void
    {
        if (isset($this->fx)) {
            foreach ($this->designs as $id) {
                $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'mundane_design WHERE mundane_id = ?')->execute([$id]);
            }
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    private function design(int $playerId, array $values): void
    {
        $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'mundane_design WHERE mundane_id = ?')->execute([$playerId]);
        $cols = ['mundane_id' => $playerId] + $values;
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . 'mundane_design (`' . implode('`,`', array_keys($cols)) . '`) VALUES ('
            . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($cols));
        $this->designs[] = $playerId;
    }

    private function signIn(string $date, int $class, string $note): int
    {
        return $this->fx->insert('attendance', [
            'mundane_id' => $this->target, 'class_id' => $class, 'date' => $date, 'park_id' => $this->park, 'kingdom_id' => $this->kingdom,
            'event_id' => 0, 'event_calendardetail_id' => 0, 'credits' => 1, 'persona' => '', 'flavor' => '', 'note' => $note,
            'by_whom_id' => $this->officer, 'entry_method' => 'manual', 'online' => 0, 'entered_at' => '2026-10-01 10:00:00',
        ]);
    }

    private function profile(?int $actor = null, ?int $player = null): array
    {
        $r = $this->call('GET', '/v2/players/' . ($player ?? $this->target), ['key' => self::KEY] + ($actor !== null ? ['actor' => $actor] : []));
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Player');
        return $this->json($r)['data'];
    }

    private function assertKeys(array $expected, array $data): void
    {
        $keys = array_keys($data);
        sort($keys);
        sort($expected);
        $this->assertSame($expected, $keys);
    }

    // ---- boundary --------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $this->assertBoundary('getPlayer', ['player_id' => $this->target]);
        $this->assertBoundary('listPlayerAttendance', ['player_id' => $this->target]);
    }

    // ---- GET /players/{player_id}, one test per tier ---------------------------------------------------------

    public function testAnonymousKeySeesThePublicProfileOnly(): void
    {
        $d = $this->profile();
        $this->assertKeys(self::PUBLIC, $d);
        $this->assertSame($this->target, $d['player_id']);
        $this->assertSame($this->park, $d['park_id']);
        $this->assertSame('2015-04-11', $d['park_member_since']);
        $this->assertSame('A wandering bard.', $d['about_persona']);
        $this->assertNull($d['heraldry_url']);
    }

    public function testAuthenticatedStrangerSeesOnlyTheNamesAndEmailThePlayerOptedInto(): void
    {
        $d = $this->profile($this->stranger);
        $this->assertKeys([...self::PUBLIC, 'given_name', 'email'], $d);
        $this->assertSame('Given', $d['given_name']);
        $this->assertSame('target@example.org', $d['email']);
    }

    public function testSelfSeesEverything(): void
    {
        $d = $this->profile($this->target);
        $this->assertKeys([...self::PUBLIC, 'given_name', 'surname', 'email', ...self::PRIVATE], $d);
        $this->assertSame('Sur', $d['surname']);
        $this->assertSame('Other', $d['other_name']);
        $this->assertTrue($d['waivered']);
    }

    public function testHomeParkOfficerSeesEverything(): void
    {
        $d = $this->profile($this->officer);
        $this->assertKeys([...self::PUBLIC, 'given_name', 'surname', 'email', ...self::PRIVATE], $d);
        $this->assertSame('Sur', $d['surname']);
    }

    public function testOtherKingdomOfficerIsAStranger(): void
    {
        $this->assertKeys([...self::PUBLIC, 'given_name', 'email'], $this->profile($this->farOfficer));
    }

    public function testAdminSeesEverything(): void
    {
        $d = $this->profile($this->admin);
        $this->assertKeys([...self::PUBLIC, 'given_name', 'surname', 'email', ...self::PRIVATE], $d);
        $this->assertSame('Other', $d['other_name']);
    }

    public function testRestrictedPlayerFollowsTheWebsitesRule(): void
    {
        // "Restrict mundane name visibility" hides the names and email from strangers, not the player.
        $this->fx->updatePlayer($this->target, ['restricted' => 1]);
        $this->assertKeys(self::PUBLIC, $this->profile());
        $this->assertKeys(self::PUBLIC, $this->profile($this->stranger));
        $d = $this->profile($this->officer);
        $this->assertSame('Given', $d['given_name']);
        $this->assertTrue($d['restricted']);
    }

    public function testTheProfileNeverCarriesAWaiverUrlOrAccountDetails(): void
    {
        $this->fx->updatePlayer($this->target, ['waiver_ext' => 'jpg']);
        foreach ([null, $this->target, $this->officer, $this->admin] as $actor) {
            $r = $this->call('GET', '/v2/players/' . $this->target, ['key' => self::KEY] + ($actor !== null ? ['actor' => $actor] : []));
            $body = (string) $r->body;
            $this->assertStringNotContainsStringIgnoringCase('waivers/', $body);
            $this->assertStringNotContainsString('.jpg', $body);
            $this->assertStringNotContainsString('APIFACTS-', $body, 'the username (the fixture tags it) is never in the profile');
            $this->assertStringNotContainsStringIgnoringCase('password', $body);
        }
    }

    public function testUnknownPlayerIs404(): void
    {
        $this->assertProblem($this->call('GET', '/v2/players/2147000000', ['key' => self::KEY]), 404, 'not_found');
    }

    public function testOfficerReadOfAProfileIsAuditedAndAnAnonymousReadIsNot(): void
    {
        $this->profile();
        $this->assertSame([], $this->auditRows($this->lastRequest->requestId));
        $this->profile($this->officer);
        $rows = $this->auditRows($this->lastRequest->requestId);
        $this->assertCount(1, $rows);
        $this->assertSame('request.read_sensitive', $rows[0]['event']);
    }

    // ---- GET /players/{player_id}/attendance -----------------------------------------------------------------

    public function testAttendanceTiers(): void
    {
        $officerOnly = ['note', 'entered_by_id', 'entered_by', 'entry_method'];
        foreach ([[null, false], [$this->stranger, false], [$this->farOfficer, false], [$this->target, false], [$this->officer, true], [$this->admin, true]] as [$actor, $sees]) {
            $r = $this->call('GET', "/v2/players/{$this->target}/attendance", ['key' => self::KEY] + ($actor !== null ? ['actor' => $actor] : []));
            $this->assertSame(200, $r->status, (string) $r->body);
            $this->assertMatchesSchema($r, 'PlayerAttendanceEntry');
            $first = $this->json($r)['data'][0];
            $this->assertSame($this->attendance[0], $first['attendance_id']);
            foreach ($officerOnly as $k) {
                $this->assertSame($sees, array_key_exists($k, $first), "actor $actor, property $k");
            }
            if ($sees) {
                $this->assertSame($this->officer, $first['entered_by_id']);
                $this->assertSame('manual', $first['entry_method']);
            }
        }
    }

    public function testRestrictedPlayersAttendanceIsStillListed(): void
    {
        $this->fx->updatePlayer($this->target, ['restricted' => 1]);
        $r = $this->call('GET', "/v2/players/{$this->target}/attendance", ['key' => self::KEY]);
        $this->assertSame(200, $r->status);
        $this->assertCount(4, $this->json($r)['data']);
    }

    public function testAttendancePagesAreStableAcrossAnInsertBetweenPages(): void
    {
        $page = fn (?string $cursor) => $this->json($this->call('GET', "/v2/players/{$this->target}/attendance", [
            'key' => self::KEY, 'query' => ['limit' => 2] + ($cursor !== null ? ['cursor' => $cursor] : []),
        ]));
        $one = $page(null);
        $this->assertSame(array_slice($this->attendance, 0, 2), array_column($one['data'], 'attendance_id'));
        $this->assertNotNull($one['meta']['next_cursor']);
        $this->assertStringContainsString('cursor=', (string) $one['links']['next']);

        // A newer sign-in and one on the boundary day arrive before page two is fetched.
        $class = (int) $this->pdo->query('SELECT class_id FROM ' . DB_PREFIX . 'class ORDER BY class_id LIMIT 1')->fetchColumn();
        $this->signIn('2026-11-01', $class, 'late1');
        $this->signIn('2026-10-10', $class, 'late2');

        $two = $page($one['meta']['next_cursor']);
        $this->assertSame(array_slice($this->attendance, 2, 2), array_column($two['data'], 'attendance_id'), 'no row repeated or skipped');
        $this->assertNull($two['meta']['next_cursor']);
        $this->assertNull($two['links']['next']);
    }

    public function testACursorIsBoundToItsPlayerAndCannotBeTamperedWith(): void
    {
        $one = $this->json($this->call('GET', "/v2/players/{$this->target}/attendance", ['key' => self::KEY, 'query' => ['limit' => 1]]));
        $cursor = (string) $one['meta']['next_cursor'];
        $this->assertProblem($this->call('GET', "/v2/players/{$this->stranger}/attendance", ['key' => self::KEY, 'query' => ['cursor' => $cursor]]), 400, 'invalid_cursor');
        $this->assertProblem($this->call('GET', "/v2/players/{$this->target}/attendance", ['key' => self::KEY, 'query' => ['cursor' => substr($cursor, 0, -2) . 'AA']]), 400, 'invalid_cursor');
    }

    public function testAttendanceLimitIsBounded(): void
    {
        $this->assertProblem($this->call('GET', "/v2/players/{$this->target}/attendance", ['key' => self::KEY, 'query' => ['limit' => 201]]), 422, 'validation_failed');
        $this->assertProblem($this->call('GET', '/v2/players/2147000000/attendance', ['key' => self::KEY]), 404, 'not_found');
    }
}
