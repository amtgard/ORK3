<?php

declare(strict_types=1);

/**
 * W-04 (dues write, P3-27): POST /players/{player_id}/dues and PUT /players/{player_id}/dues/{dues_id}/revocation,
 * through the real kernel and compiled routes (run `php tools/api-spec/build.php` first). Dues are money and
 * standing: every test scopes its counts to its own fixture players (the sandbox is shared), every response is
 * checked for the leak canary, and every refusal asserts that no fixture row changed.
 */
final class PlayerDuesWriteTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['dues:write']];
    private const PERIOD = '{"Type":"month","Period":"6"}';

    private ApiFactsFixture $fx;
    private int $kingdom;
    private int $park;
    private int $bareKingdom;   // no DuesPeriod configuration
    private int $barePark;
    private int $farPark;
    private int $target;        // home park $park
    private int $other;         // another player of $park
    private int $bare;          // a player of $barePark
    private int $legend;        // a Legend of $park
    private int $stranger;
    private int $officer;       // park edit over $park
    private int $kingdomOfficer; // kingdom edit over $kingdom
    private int $farOfficer;    // park edit over $farPark (another kingdom)
    private int $admin;         // global admin, no scoped grant
    /** @var list<int> fixture players whose dues and danger-audit rows tearDown removes */
    private array $players = [];
    /** @var list<string> */
    private array $canary = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $tag = bin2hex(random_bytes(2));
        $this->kingdom = $this->fx->insert('kingdom', ['name' => "W04K$tag", 'abbreviation' => 'WK', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->park = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => "W04park$tag", 'abbreviation' => 'WP', 'active' => 'Active']);
        $this->bareKingdom = $this->fx->insert('kingdom', ['name' => "W04bare$tag", 'abbreviation' => 'WB', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->barePark = $this->fx->insert('park', ['kingdom_id' => $this->bareKingdom, 'name' => "W04barepark$tag", 'abbreviation' => 'WB', 'active' => 'Active']);
        $farKingdom = $this->fx->insert('kingdom', ['name' => "W04far$tag", 'abbreviation' => 'WF', 'parent_kingdom_id' => 0, 'active' => 'Active']);
        $this->farPark = $this->fx->insert('park', ['kingdom_id' => $farKingdom, 'name' => "W04farpark$tag", 'abbreviation' => 'WF', 'active' => 'Active']);
        foreach ([$this->kingdom, $farKingdom] as $k) {
            $this->fx->insert('configuration', ['type' => 'Kingdom', 'id' => $k, 'key' => 'DuesPeriod', 'value' => self::PERIOD, 'var_type' => 'string', 'user_setting' => 1, 'allowed_values' => '']);
        }

        $home = ['kingdom_id' => $this->kingdom, 'park_id' => $this->park];
        $plain = ['is_legend' => 0, 'legend_year' => 0];
        $p = function (array $v): int {
            $id = $this->fx->player($v);
            $this->players[] = $id;
            return $id;
        };
        $this->target = $p(['persona' => "Target$tag", 'given_name' => "CanaryGiven$tag", 'surname' => "CanarySur$tag", 'email' => "canary$tag@example.org"] + $home + $plain);
        $this->other = $p($home + $plain);
        $this->bare = $p(['kingdom_id' => $this->bareKingdom, 'park_id' => $this->barePark] + $plain);
        $this->legend = $p(['is_legend' => 1, 'legend_year' => 2020] + $home);
        $this->stranger = $p(['kingdom_id' => $farKingdom, 'park_id' => $this->farPark] + $plain);
        $this->officer = $p($home + $plain);
        $this->kingdomOfficer = $p($home + $plain);
        $this->farOfficer = $p(['kingdom_id' => $farKingdom, 'park_id' => $this->farPark] + $plain);
        $this->admin = $p(['kingdom_id' => $farKingdom, 'park_id' => $this->farPark] + $plain);
        $grant = fn (int $who, array $scope, string $role) => $this->fx->insert('authorization', $scope + ['mundane_id' => $who, 'park_id' => 0, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => $role]);
        $grant($this->officer, ['park_id' => $this->park], 'edit');
        $grant($this->officer, ['park_id' => $this->barePark], 'edit');
        $grant($this->kingdomOfficer, ['kingdom_id' => $this->kingdom], 'edit');
        $grant($this->farOfficer, ['park_id' => $this->farPark], 'edit');
        $grant($this->admin, [], 'admin');
        $this->canary = [
            (string) $this->pdo->query('SELECT username FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $this->target)->fetchColumn(),
            "CanaryGiven$tag", "CanarySur$tag", "canary$tag@example.org",
        ];
    }

    protected function tearDown(): void
    {
        if ($this->players !== []) {
            $in = implode(',', array_map('intval', $this->players));
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "dues WHERE mundane_id IN ($in)");
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "danger_audit WHERE entity = 'Player' AND entity_id IN ($in) AND method_call IN ('Player::AddDues', 'Player::RevokeDues')");
        }
        if (isset($this->fx)) {
            $this->fx->cleanup();
            unset($this->fx);
        }
        parent::tearDown();
    }

    // ---- helpers ---------------------------------------------------------------------------------------------

    private function post(int $player, ?int $actor, array $body, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', "/v2/players/$player/dues", $opts + [
            'key' => self::KEY,
            'body' => $body,
            'headers' => ['Idempotency-Key' => 'w04-' . bin2hex(random_bytes(8))],
        ] + ($actor !== null ? ['actor' => $actor] : []));
    }

    private function revoke(int $player, int $dues, ?int $actor, array $opts = []): \Ork\Api\Kernel\Response
    {
        return $this->call('PUT', "/v2/players/$player/dues/$dues/revocation", $opts + ['key' => self::KEY] + ($actor !== null ? ['actor' => $actor] : []));
    }

    private function seedDues(int $player, array $values = []): int
    {
        return $this->fx->insert('dues', $values + [
            'mundane_id' => $player, 'kingdom_id' => $this->kingdom, 'park_id' => $this->park, 'created_on' => $this->dbDate(-30), 'created_by' => $this->officer,
            'dues_from' => $this->dbDate(-30), 'terms' => 1, 'dues_until' => $this->dbDate(150), 'dues_for_life' => 0, 'revoked' => 0,
        ]);
    }

    /** @return list<array<string,mixed>> */
    private function duesRows(int $player): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'dues WHERE mundane_id = ? ORDER BY dues_id');
        $st->execute([$player]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    private function duesRow(int $dues): array
    {
        $st = $this->pdo->prepare('SELECT * FROM ' . DB_PREFIX . 'dues WHERE dues_id = ?');
        $st->execute([$dues]);
        return (array) $st->fetch(PDO::FETCH_ASSOC);
    }

    private function assertNoCanary(\Ork\Api\Kernel\Response $r): void
    {
        foreach ($this->canary as $c) {
            $this->assertStringNotContainsString($c, (string) $r->body, "leaked $c");
        }
    }

    private static function plus(string $from, string $interval): string
    {
        return date('Y-m-d', (int) strtotime("$from + $interval"));
    }

    // ---- boundary --------------------------------------------------------------------------------------------

    public function testBoundaryCases(): void
    {
        $this->assertBoundary('setPlayerDuesRevocation', ['player_id' => $this->target, 'dues_id' => $this->seedDues($this->target)]);

        // createPlayerDues requires an Idempotency-Key, which Preconditions checks before the policy asks for an
        // actor, so its generic cases are written out here with the header.
        $path = "/v2/players/{$this->target}/dues";
        $body = ['dues_from' => $this->dbDate(), 'terms' => 1];
        $h = ['headers' => ['Idempotency-Key' => 'w04-boundary-' . bin2hex(random_bytes(4))]];
        $this->assertProblem($this->call('POST', $path, $h + ['body' => $body]), 401, 'key_required');
        $this->assertProblem($this->call('POST', $path, $h + ['body' => $body, 'key' => ['key_type' => 'secret', 'scopes' => ['players:read']]]), 403, 'insufficient_scope');
        $this->assertProblem($this->call('POST', $path, $h + ['body' => $body, 'key' => self::KEY]), 401, 'actor_required');
        $this->assertProblem($this->call('POST', $path, $h + ['body' => $body, 'key' => self::KEY, 'query' => ['key' => 'ork_sk_in_the_url']]), 400, 'credentials_in_query');
        $r = $this->post($this->target, $this->officer, $body + ['zz_not_a_property' => 1]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.zz_not_a_property', array_column($this->json($r)['errors'] ?? [], 'field'));
        $r = $this->call('POST', $path, ['key' => self::KEY, 'actor' => $this->officer, 'body' => $body]);
        $this->assertProblem($r, 400, 'idempotency_key_required');
        $this->assertCount(1, $this->duesRows($this->target), 'only the seeded record: no boundary case wrote one');
    }

    // ---- POST /players/{player_id}/dues ------------------------------------------------------------------------

    public function testParkOfficerAddsTermsDuesStampedWithThePlayersRealScope(): void
    {
        $from = $this->dbDate(-3);
        $r = $this->post($this->target, $this->officer, ['dues_from' => $from, 'terms' => 2]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerDuesEntry');
        $this->assertNoCanary($r);
        $d = $this->json($r)['data'];
        $rows = $this->duesRows($this->target);
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame((int) $row['dues_id'], $d['dues_id']);
        $this->assertSame("/api/v2/players/{$this->target}/dues/{$row['dues_id']}", $this->header($r, 'Location'));
        $this->assertSame($from, $d['dues_from']);
        $this->assertSame(self::plus($from, '12 month'), $d['dues_until'], 'two terms of a six-month period');
        $this->assertSame(2, $d['terms']);
        $this->assertFalse($d['dues_for_life']);
        $this->assertFalse($d['revoked']);
        $this->assertSame($this->kingdom, $d['kingdom_id']);
        $this->assertSame($this->park, $d['park_id']);
        $this->assertSame((string) $this->officer, (string) $row['created_by'], 'the officer is the actor');
        $this->assertSame((string) $this->park, (string) $row['park_id']);
        $this->assertSame((string) $this->kingdom, (string) $row['kingdom_id']);
    }

    public function testMonthsAndDuesForLife(): void
    {
        $from = $this->dbDate(-1);
        $r = $this->post($this->target, $this->kingdomOfficer, ['dues_from' => $from, 'months' => 3]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertSame(self::plus($from, '3 months'), $d['dues_until']);
        $this->assertSame(3, $d['terms']);

        $r = $this->post($this->target, $this->officer, ['dues_from' => $from, 'dues_for_life' => true]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $d = $this->json($r)['data'];
        $this->assertTrue($d['dues_for_life']);
        $this->assertNull($d['dues_until'], 'dues for life have no end');
        $this->assertCount(2, $this->duesRows($this->target));
    }

    public function testRefusedCallersChangeNothing(): void
    {
        $body = ['dues_from' => $this->dbDate(), 'terms' => 1];
        foreach ([$this->target, $this->stranger, $this->farOfficer] as $actor) {
            $this->assertProblem($this->post($this->target, $actor, $body), 403, 'forbidden');
        }
        // An admin whose only authority is the global grant needs admin:write on a secret key (U-P3-2).
        $this->assertProblem($this->post($this->target, $this->admin, $body), 403, 'insufficient_scope');
        $this->assertSame([], $this->duesRows($this->target));

        $adminKey = ['key_type' => 'secret', 'scopes' => ['dues:write', 'admin:write'], 'owner_mundane_id' => $this->admin];
        $r = $this->post($this->target, $this->admin, $body, ['key' => $adminKey]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame((string) $this->admin, (string) $this->duesRows($this->target)[0]['created_by']);
    }

    public function testLegendAndUnknownPlayer(): void
    {
        $body = ['dues_from' => $this->dbDate(), 'terms' => 1];
        $this->assertSame(403, $this->post($this->legend, $this->officer, $body)->status, 'a Legend has no dues');
        $this->assertSame([], $this->duesRows($this->legend));
        $this->assertSame(404, $this->post(2147000000, $this->officer, $body)->status);
    }

    public function testInvalidBodiesAre422AndWriteNothing(): void
    {
        $today = $this->dbDate();
        $cases = [
            [['terms' => 1], 'body.dues_from'],
            [['dues_from' => '2026-02-30', 'terms' => 1], 'body.dues_from'],
            [['dues_from' => $this->dbDate(400), 'terms' => 1], 'body.dues_from'],
            [['dues_from' => $today, 'terms' => 0], 'body.terms'],
            [['dues_from' => $today, 'terms' => 25], 'body.terms'],
            [['dues_from' => $today, 'months' => 0], 'body.months'],
            [['dues_from' => $today, 'months' => 61], 'body.months'],
            [['dues_from' => $today], 'body.terms'],
            [['dues_from' => $today, 'terms' => 1, 'months' => 6], 'body.months'],
            [['dues_from' => $today, 'dues_for_life' => true, 'terms' => 1], 'body.dues_for_life'],
            [['dues_from' => $today, 'dues_for_life' => 'yes'], 'body.dues_for_life'],
            [['dues_from' => $today, 'dues_for_life' => false], 'body.terms'],
        ];
        foreach ($cases as [$body, $field]) {
            $r = $this->post($this->target, $this->officer, $body);
            $this->assertProblem($r, 422, 'validation_failed');
            $this->assertContains($field, array_column($this->json($r)['errors'] ?? [], 'field'), json_encode($body) . ' ' . $r->body);
        }
        $this->assertSame([], $this->duesRows($this->target));
        // One year ahead is the limit (a prepayment); further is a typo.
        $this->assertSame(201, $this->post($this->target, $this->officer, ['dues_from' => $this->dbDate(300), 'terms' => 1])->status);
    }

    public function testMissingKingdomDuesPeriodIs409ForTermsOnly(): void
    {
        $from = $this->dbDate();
        $this->assertProblem($this->post($this->bare, $this->officer, ['dues_from' => $from, 'terms' => 1]), 409, 'conflict');
        $this->assertSame([], $this->duesRows($this->bare), 'never a row dated from an empty period');
        // Dues for life need no kingdom period (coordinator ruling on W-04 concern 4): Terms 0, Months 0, as the website sends.
        $r = $this->post($this->bare, $this->officer, ['dues_from' => $from, 'dues_for_life' => true]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertTrue($this->json($r)['data']['dues_for_life']);
        $this->assertNull($this->json($r)['data']['dues_until']);
        $row = $this->duesRows($this->bare)[0];
        $this->assertSame('1', (string) $row['dues_for_life']);
        $this->assertSame('0', (string) $row['terms']);
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'dues WHERE dues_id = ' . (int) $row['dues_id']);
        // A month count needs no kingdom period.
        $r = $this->post($this->bare, $this->officer, ['dues_from' => $from, 'months' => 6]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame(self::plus($from, '6 months'), $this->json($r)['data']['dues_until']);
    }

    public function testIdempotentReplayWritesOneRow(): void
    {
        $opts = ['headers' => ['Idempotency-Key' => 'w04-replay-' . bin2hex(random_bytes(6))]];
        $body = ['dues_from' => $this->dbDate(), 'terms' => 1];
        $first = $this->post($this->target, $this->officer, $body, $opts);
        $this->assertSame(201, $first->status, (string) $first->body);
        $again = $this->post($this->target, $this->officer, $body, $opts);
        $this->assertSame(201, $again->status);
        $this->assertSame('true', $this->header($again, 'Idempotent-Replayed'));
        $this->assertSame((string) $first->body, (string) $again->body, 'the replay is the stored response, byte for byte');
        $this->assertCount(1, $this->duesRows($this->target));
    }

    public function testActingKeyWritesAsItsOwner(): void
    {
        $key = ['key_type' => 'secret', 'scopes' => ['dues:write'], 'acts_as_owner' => 1, 'owner_mundane_id' => $this->officer];
        $r = $this->call('POST', "/v2/players/{$this->target}/dues", [
            'key' => $key,
            'body' => ['dues_from' => $this->dbDate(), 'terms' => 1],
            'headers' => ['Idempotency-Key' => 'w04-acting-' . bin2hex(random_bytes(4))],
        ]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $duesId = $this->json($r)['data']['dues_id'];
        $this->assertSame((string) $this->officer, (string) $this->duesRow($duesId)['created_by']);
        $audit = array_values(array_filter($this->auditRows($this->lastRequest->requestId), static fn (array $a): bool => $a['event'] === 'request.write'));
        $this->assertCount(1, $audit);
        $this->assertSame((string) $this->officer, (string) $audit[0]['actor_mundane_id']);
        $st = $this->pdo->prepare('SELECT by_whom_id FROM ' . DB_PREFIX . "danger_audit WHERE method_call = 'Player::AddDues' AND entity_id = ? ORDER BY danger_audit_id DESC LIMIT 1");
        $st->execute([$this->target]);
        $this->assertSame((string) $this->officer, (string) $st->fetchColumn(), 'the danger audit names the owner');
    }

    public function testOfficerOfAnotherParkInTheSameKingdomIsRefused(): void
    {
        $park2 = $this->fx->insert('park', ['kingdom_id' => $this->kingdom, 'name' => 'W04p2' . bin2hex(random_bytes(2)), 'abbreviation' => 'W2', 'active' => 'Active']);
        $o2 = $this->fx->player(['kingdom_id' => $this->kingdom, 'park_id' => $park2, 'is_legend' => 0, 'legend_year' => 0]);
        $this->players[] = $o2;
        $this->fx->insert('authorization', ['mundane_id' => $o2, 'park_id' => $park2, 'kingdom_id' => 0, 'event_id' => 0, 'unit_id' => 0, 'role' => 'edit']);
        $this->assertProblem($this->post($this->target, $o2, ['dues_from' => $this->dbDate(), 'terms' => 1]), 403, 'forbidden');
        $dues = $this->seedDues($this->target);
        $before = $this->duesRow($dues);
        $this->assertProblem($this->revoke($this->target, $dues, $o2), 403, 'forbidden');
        $this->assertSame($before, $this->duesRow($dues));
        $this->assertCount(1, $this->duesRows($this->target));
    }

    public function testWeekPeriodAndMonthEndArithmetic(): void
    {
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "configuration SET value = '{\"Type\":\"week\",\"Period\":\"2\"}' WHERE type = 'Kingdom' AND id = {$this->kingdom} AND `key` = 'DuesPeriod'");
        $r = $this->post($this->target, $this->officer, ['dues_from' => '2026-01-31', 'terms' => 3]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame('2026-03-14', $this->json($r)['data']['dues_until'], 'three two-week terms');
        // Month-end overflow, accepted for website parity (strtotime): 2026-01-31 + 1 month is 2026-03-03.
        $r = $this->post($this->target, $this->officer, ['dues_from' => '2026-01-31', 'months' => 1]);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertSame('2026-03-03', $this->json($r)['data']['dues_until']);
    }

    // ---- PUT /players/{player_id}/dues/{dues_id}/revocation ---------------------------------------------------

    public function testRevocationWhileTheRowIsLockedIs503Busy(): void
    {
        $dues = $this->seedDues($this->target);
        $this->assertSame('1', (string) $this->pdo->query("SELECT GET_LOCK('" . \ApiDataDues::revoke_lock_name($dues) . "', 0)")->fetchColumn());
        try {
            $r = $this->revoke($this->target, $dues, $this->officer);
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('" . \ApiDataDues::revoke_lock_name($dues) . "')")->fetchColumn();
        }
        $this->assertProblem($r, 503, 'busy');
        $this->assertSame('5', $this->header($r, 'Retry-After'));
        $this->assertSame('0', (string) $this->duesRow($dues)['revoked']);
        $this->assertSame(200, $this->revoke($this->target, $dues, $this->officer)->status, 'free again once released');
    }

    public function testOfficerRevokesDues(): void
    {
        $dues = $this->seedDues($this->target);
        $r = $this->revoke($this->target, $dues, $this->officer);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerDuesEntry');
        $this->assertNoCanary($r);
        $d = $this->json($r)['data'];
        $this->assertSame($dues, $d['dues_id']);
        $this->assertTrue($d['revoked']);
        $this->assertNotNull($d['revoked_on']);
        $row = $this->duesRow($dues);
        $this->assertSame('1', (string) $row['revoked']);
        $this->assertSame((string) $this->officer, (string) $row['revoked_by']);
    }

    public function testRevokingARevokedRowIs409AndKeepsTheTrail(): void
    {
        $dues = $this->seedDues($this->target);
        $this->assertSame(200, $this->revoke($this->target, $dues, $this->kingdomOfficer)->status);
        $before = $this->duesRow($dues);
        $this->assertProblem($this->revoke($this->target, $dues, $this->officer), 409, 'conflict');
        $this->assertSame($before, $this->duesRow($dues), 'revoked_by is never overwritten');
        $this->assertSame((string) $this->kingdomOfficer, (string) $before['revoked_by']);
    }

    public function testRevocationScopeAndRefusals(): void
    {
        $dues = $this->seedDues($this->target);
        $othersDues = $this->seedDues($this->other);
        $before = $this->duesRow($dues);
        // A dues id of another player under this player's path is 404, even for a caller allowed on both.
        $this->assertSame(404, $this->revoke($this->target, $othersDues, $this->officer)->status);
        $this->assertSame(404, $this->revoke($this->target, 2147000000, $this->officer)->status);
        foreach ([$this->target, $this->stranger, $this->farOfficer] as $actor) {
            $this->assertProblem($this->revoke($this->target, $dues, $actor), 403, 'forbidden');
        }
        $this->assertProblem($this->revoke($this->target, $dues, $this->admin), 403, 'insufficient_scope');
        $this->assertSame($before, $this->duesRow($dues));
        $this->assertSame('0', (string) $this->duesRow($othersDues)['revoked']);

        $legendDues = $this->seedDues($this->legend);
        $this->assertSame(403, $this->revoke($this->legend, $legendDues, $this->officer)->status, 'a Legend is never edited by a park officer');
        $this->assertSame('0', (string) $this->duesRow($legendDues)['revoked']);
    }
}
