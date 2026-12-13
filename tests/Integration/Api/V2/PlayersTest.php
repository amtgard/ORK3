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

    /** Properties every viewer sees (the schema's `public` set; `suspended_until` is public under J-5). */
    private const PUBLIC = [
        'player_id', 'persona', 'park_id', 'kingdom_id', 'active', 'suspended', 'suspended_until', 'is_legend', 'legend_year', 'pronouns',
        'park_member_since', 'about_persona', 'about_story', 'heraldry_url', 'image_url',
    ];
    /** Properties behind player.self_or_officer. */
    private const PRIVATE = ['other_name', 'waivered', 'restricted', 'suspended_at', 'suspension_reason'];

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
    private int $note;        // a note on $target
    private int $otherNote;   // a note on $stranger (a child id under the wrong parent)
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
        // A legacy row stored without a date (383 such rows in the production copy): it sorts last and presents date null.
        $this->pdo->exec("SET SESSION sql_mode = REPLACE(REPLACE(@@sql_mode, 'NO_ZERO_DATE', ''), 'NO_ZERO_IN_DATE', '')");
        $this->attendance[] = $this->signIn('0000-00-00', $class, 'zero');

        $note = fn (int $p, string $title) => $this->fx->insert('mundane_note', [
            'mundane_id' => $p, 'note' => $title, 'description' => 'seeded', 'given_by' => (string) $this->officer, 'date' => '2026-09-01', 'date_complete' => '0000-00-00',
        ]);
        $this->note = $note($this->target, 'Seeded note');
        $this->otherNote = $note($this->stranger, 'Someone else\'s note');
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

    public function testALegendsEmailIsHiddenFromEveryoneButSelfOfficerAndAdmin(): void
    {
        // Website parity: no public mailto on a memorial (Playernew_index.tpl:143), even when the player opted in.
        $this->fx->updatePlayer($this->target, ['is_legend' => 1, 'legend_year' => 2025]);
        $d = $this->profile($this->stranger);
        $this->assertArrayNotHasKey('email', $d);
        $this->assertSame('Given', $d['given_name'], 'the name opt-ins are unaffected');
        $this->assertTrue($d['is_legend']);
        $this->assertSame(2025, $d['legend_year']);
        $this->assertArrayNotHasKey('email', $this->profile($this->farOfficer));
        // (No self case: a Legend's own session is refused at sign-in, restricted_now includes Legends.)
        foreach ([$this->officer, $this->admin] as $actor) {
            $this->assertSame('target@example.org', $this->profile($actor)['email'] ?? null, "actor $actor");
        }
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
        $this->assertCount(5, $this->json($r)['data']);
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

        $three = $page($two['meta']['next_cursor']);
        $this->assertSame(array_slice($this->attendance, 4), array_column($three['data'], 'attendance_id'), 'the zero-date row comes last');
        $this->assertNull($three['meta']['next_cursor']);
        $this->assertNull($three['links']['next']);
    }

    public function testALegacyAttendanceRowWithoutADatePresentsNull(): void
    {
        $r = $this->call('GET', "/v2/players/{$this->target}/attendance", ['key' => self::KEY]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerAttendanceEntry');
        $last = $this->json($r)['data'][4];
        $this->assertSame(end($this->attendance), $last['attendance_id']);
        $this->assertNull($last['date']);
    }

    public function testACursorIsBoundToItsPlayerAndCannotBeTamperedWith(): void
    {
        $one = $this->json($this->call('GET', "/v2/players/{$this->target}/attendance", ['key' => self::KEY, 'query' => ['limit' => 1]]));
        $cursor = (string) $one['meta']['next_cursor'];
        $this->assertProblem($this->call('GET', "/v2/players/{$this->stranger}/attendance", ['key' => self::KEY, 'query' => ['cursor' => $cursor]]), 400, 'invalid_cursor');
        $this->assertProblem($this->call('GET', "/v2/players/{$this->target}/attendance", ['key' => self::KEY, 'query' => ['cursor' => $this->tamperedMiddleByte($cursor)]]), 400, 'invalid_cursor');
    }

    /** Flips one byte in the middle of the decoded payload and re-encodes, so the change can never be a no-op. */
    private function tamperedMiddleByte(string $cursor): string
    {
        $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
        $this->assertNotFalse($raw);
        $i = intdiv(strlen($raw), 2);
        $raw[$i] = chr(ord($raw[$i]) ^ 0x01);

        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public function testAttendanceLimitIsBounded(): void
    {
        $this->assertProblem($this->call('GET', "/v2/players/{$this->target}/attendance", ['key' => self::KEY, 'query' => ['limit' => 201]]), 422, 'validation_failed');
        $this->assertProblem($this->call('GET', '/v2/players/2147000000/attendance', ['key' => self::KEY]), 404, 'not_found');
    }

    // ---- notes: officer-only sub-resource --------------------------------------------------------------------

    private const NOTE = ['title' => 'Completed reeve training', 'description' => 'Shadowed two tournaments.', 'date' => '2026-11-01', 'date_complete' => null];

    private function notesPath(?int $note = null, ?int $player = null): string
    {
        return '/v2/players/' . ($player ?? $this->target) . '/notes' . ($note !== null ? "/$note" : '');
    }

    private function noteCount(int $player): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'mundane_note WHERE mundane_id = ?');
        $st->execute([$player]);
        return (int) $st->fetchColumn();
    }

    public function testNotesBoundaryCases(): void
    {
        $p = ['player_id' => $this->target];
        $n = $p + ['note_id' => $this->note];
        $this->assertBoundary('listPlayerNotes', $p);
        $this->assertBoundary('createPlayerNote', $p, self::NOTE);
        $this->assertBoundary('updatePlayerNote', $n, ['title' => 'x']);
        $this->assertBoundary('deletePlayerNote', $n);
        $this->assertBoundary('deletePlayerNotes', $p);
        $this->assertSame(1, $this->noteCount($this->target), 'no boundary case reached a handler');
    }

    /** Every notes route answers each principal the same way; only the home-park officer and the admin get through. */
    public function testNotesRoutesPerPrincipal(): void
    {
        $routes = [
            ['GET', $this->notesPath(), null, 200],
            ['POST', $this->notesPath(), self::NOTE, 201],
            ['PATCH', $this->notesPath($this->note), ['date_complete' => '2026-11-20'], 200],
            ['DELETE', $this->notesPath($this->note), null, 204],
            ['DELETE', $this->notesPath(), null, 204],
        ];
        $noScope = ['key_type' => 'secret', 'scopes' => ['players:read']];
        foreach ($routes as [$method, $path, $body, $ok]) {
            $o = $body !== null ? ['body' => $body] : [];
            // the scope check runs before the policy: an officer with a key lacking the scope is still refused
            $this->assertProblem($this->call($method, $path, $o + ['key' => $noScope, 'actor' => $this->officer]), 403, 'insufficient_scope');
            $this->assertProblem($this->call($method, $path, $o + ['key' => self::KEY]), 401, 'actor_required');
            // A note route is decided on the path player before the note is read (F-30 G-05): a refused caller gets 403.
            foreach ([$this->stranger, $this->target, $this->farOfficer] as $actor) {
                $this->assertProblem($this->call($method, $path, $o + ['key' => self::KEY, 'actor' => $actor]), 403, 'forbidden');
            }
            $unknown = str_replace("/players/{$this->target}/", '/players/2147000000/', $path);
            $this->assertProblem($this->call($method, $unknown, $o + ['key' => self::KEY, 'actor' => $this->admin]), 404, 'not_found');
        }
        $this->assertSame(1, $this->noteCount($this->target), 'no refused request changed anything');

        // W-00.2 (U-P3-2): the admin holds no grant over the target, so their writes need a key with admin:write.
        foreach ($routes as [$method, $path, $body, $ok]) {
            $r = $this->call($method, $path, ($body !== null ? ['body' => $body] : []) + ['key' => self::KEY, 'actor' => $this->admin]);
            if ($method === 'GET') {
                $this->assertSame(200, $r->status, 'reads are unchanged');
            } else {
                $this->assertProblem($r, 403, 'insufficient_scope');
            }
        }
        $this->assertSame(1, $this->noteCount($this->target), 'no refused admin write changed anything');

        // the home-park officer, then the admin with admin:write (the note is re-seeded after the deletes)
        foreach ([[$this->officer, self::KEY], [$this->admin, $this->adminWriteKey()]] as [$actor, $key]) {
            foreach ($routes as [$method, $path, $body, $ok]) {
                $r = $this->call($method, $path, ($body !== null ? ['body' => $body] : []) + ['key' => $key, 'actor' => $actor]);
                $this->assertSame($ok, $r->status, "$method $path as $actor: " . $r->body);
            }
            $this->note = $this->fx->insert('mundane_note', ['mundane_id' => $this->target, 'note' => 'again', 'description' => '', 'given_by' => '', 'date' => '2026-09-02', 'date_complete' => '0000-00-00']);
            $routes[2][1] = $routes[3][1] = $this->notesPath($this->note);
        }
    }

    public function testListNotesIsOfficerDataAndAudited(): void
    {
        $r = $this->call('GET', $this->notesPath(), ['key' => self::KEY, 'actor' => $this->officer]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerNote');
        $body = $this->json($r);
        $this->assertSame(1, $body['meta']['count']);
        $this->assertSame([
            'note_id' => $this->note, 'title' => 'Seeded note', 'description' => 'seeded', 'given_by' => (string) $this->officer,
            'date' => '2026-09-01', 'date_complete' => null,
        ], $body['data'][0]);
        $rows = $this->auditRows($this->lastRequest->requestId);
        $this->assertCount(1, $rows, 'one request.read_sensitive row per read');
        $this->assertSame('request.read_sensitive', $rows[0]['event']);
    }

    public function testCreateUpdateDeleteANote(): void
    {
        $r = $this->call('POST', $this->notesPath(), ['key' => self::KEY, 'actor' => $this->officer, 'body' => self::NOTE]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerNote');
        $note = $this->json($r)['data'];
        $this->assertSame('/api/v2/players/' . $this->target . '/notes/' . $note['note_id'], $this->header($r, 'Location'));
        $this->assertSame('Completed reeve training', $note['title']);
        $this->assertSame((string) $this->officer, $note['given_by'], 'the author is the actor');
        $this->assertNull($note['date_complete']);
        $audit = $this->auditRows($this->lastRequest->requestId);
        $this->assertSame(['request.write'], array_column($audit, 'event'));
        $this->assertSame('201', (string) $audit[0]['status']);

        $path = $this->notesPath($note['note_id']);
        $r = $this->call('PATCH', $path, ['key' => self::KEY, 'actor' => $this->officer, 'body' => ['date_complete' => '2026-11-20']]);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['request.write'], array_column($this->auditRows($this->lastRequest->requestId), 'event'));
        $after = $this->json($r)['data'];
        $this->assertSame('2026-11-20', $after['date_complete']);
        $this->assertSame(['title' => $note['title'], 'description' => $note['description'], 'date' => $note['date']], array_intersect_key($after, array_flip(['title', 'description', 'date'])), 'absent properties are unchanged');
        $r = $this->call('PATCH', $path, ['key' => self::KEY, 'actor' => $this->officer, 'body' => ['date_complete' => null]]);
        $this->assertNull($this->json($r)['data']['date_complete'], 'null clears');

        $this->assertSame(204, $this->call('DELETE', $path, ['key' => self::KEY, 'actor' => $this->officer])->status);
        $this->assertSame(['request.write'], array_column($this->auditRows($this->lastRequest->requestId), 'event'));
        $this->assertSame(1, $this->noteCount($this->target));

        $this->assertSame(204, $this->call('DELETE', $this->notesPath(), ['key' => self::KEY, 'actor' => $this->officer])->status);
        $audit = $this->auditRows($this->lastRequest->requestId);
        $this->assertSame(['request.write'], array_column($audit, 'event'));
        $this->assertSame('204', (string) $audit[0]['status']);
        $this->assertSame(0, $this->noteCount($this->target));
    }

    public function testCreateNoteHonoursAnOptionalIdempotencyKey(): void
    {
        $idem = 'fxe-' . bin2hex(random_bytes(8));
        $opts = ['key' => self::KEY, 'actor' => $this->officer, 'body' => self::NOTE, 'headers' => ['Idempotency-Key' => $idem]];
        $before = $this->noteCount($this->target);
        try {
            $first = $this->call('POST', $this->notesPath(), $opts);
            $this->assertSame(201, $first->status, (string) $first->body);
            $this->assertSame('', $this->header($first, 'Idempotent-Replayed'));

            $replay = $this->call('POST', $this->notesPath(), $opts);
            $this->assertSame(201, $replay->status, (string) $replay->body);
            $this->assertSame('true', $this->header($replay, 'Idempotent-Replayed'));
            $this->assertSame((string) $first->body, (string) $replay->body, 'the replay is byte-identical');
            $this->assertSame($this->header($first, 'Location'), $this->header($replay, 'Location'));
            $this->assertSame($before + 1, $this->noteCount($this->target), 'one row, not two');

            $other = $opts;
            $other['body']['title'] = 'A different note';
            $this->assertProblem($this->call('POST', $this->notesPath(), $other), 422, 'idempotency_key_reuse');
            $this->assertSame($before + 1, $this->noteCount($this->target));

            // Without a key the route is unchanged: every call creates a note.
            $noKey = ['key' => self::KEY, 'actor' => $this->officer, 'body' => self::NOTE];
            $this->call('POST', $this->notesPath(), $noKey);
            $this->call('POST', $this->notesPath(), $noKey);
            $this->assertSame($before + 3, $this->noteCount($this->target));
        } finally {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'api_idempotency WHERE idem_key_hash = ?')->execute([hash('sha256', $idem)]);
        }
    }

    public function testANoteOfAnotherPlayerIs404UnderThisPlayersPath(): void
    {
        foreach ([['PATCH', ['title' => 'hijack']], ['DELETE', null]] as [$method, $body]) {
            $r = $this->call($method, $this->notesPath($this->otherNote), ['key' => self::KEY, 'actor' => $this->admin] + ($body !== null ? ['body' => $body] : []));
            $this->assertProblem($r, 404, 'not_found');
        }
        $this->assertSame(1, $this->noteCount($this->stranger));
    }

    public function testInvalidNoteBodyIs422(): void
    {
        $r = $this->call('POST', $this->notesPath(), ['key' => self::KEY, 'actor' => $this->officer, 'body' => ['title' => '', 'date' => '2026-13-40']]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertEqualsCanonicalizing(['body.title', 'body.date'], array_column($this->json($r)['errors'], 'field'));
    }

    public function testADomainRefusalMapsThroughTheFlatStatus(): void
    {
        // A Legend's record is editable by kingdom officers and admins only (Legend::blocksEdit). The park officer passes
        // the route's policy, and Player::AddNote refuses with a flat NoAuthorization (Status 5) -> 403 forbidden.
        $this->fx->updatePlayer($this->target, ['is_legend' => 1, 'legend_year' => 2025]);
        $this->assertSame(200, $this->call('GET', $this->notesPath(), ['key' => self::KEY, 'actor' => $this->officer])->status, 'the policy allows the officer');
        $this->assertProblem($this->call('POST', $this->notesPath(), ['key' => self::KEY, 'actor' => $this->officer, 'body' => self::NOTE]), 403, 'forbidden');
        $this->assertProblem($this->call('DELETE', $this->notesPath($this->note), ['key' => self::KEY, 'actor' => $this->officer]), 403, 'forbidden');
        $this->assertSame(1, $this->noteCount($this->target));
        $this->assertProblem($this->call('POST', $this->notesPath(), ['key' => self::KEY, 'actor' => $this->admin, 'body' => self::NOTE]), 403, 'insufficient_scope');
        $this->assertSame(201, $this->call('POST', $this->notesPath(), ['key' => $this->adminWriteKey(), 'actor' => $this->admin, 'body' => self::NOTE])->status);
    }

    /** A secret key owned by the admin with admin:write (W-00.2, U-P3-2: an admin's write without a scoped grant needs it). */
    private function adminWriteKey(): array
    {
        return ['key_type' => 'secret', 'scopes' => ['players:read', 'attendance:read', 'players:sensitive', 'admin:write'], 'owner_mundane_id' => $this->admin];
    }
}
