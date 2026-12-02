<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Support/PlayerModerationWriteFixture.php';

/**
 * W-02.3: POST /players/{id}/merges and /players/{id}/moves. Counts and reads are scoped to fixture ids.
 */
final class PlayerModerationTransfersWriteTest extends ApiTestCase
{
    private PlayerModerationWriteFixture $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = new PlayerModerationWriteFixture($this->pdo);
    }

    protected function tearDown(): void
    {
        if (isset($this->w)) {
            $this->w->cleanup();
            unset($this->w);
        }
        parent::tearDown();
    }

    private function key(): array
    {
        return ['key_type' => 'secret', 'scopes' => ['players:write']];
    }

    private function adminKey(bool $adminWrite = true): array
    {
        return ['key_type' => $adminWrite ? 'secret' : 'publishable', 'scopes' => $adminWrite ? ['players:write', 'admin:write'] : ['players:write'], 'owner_mundane_id' => $this->w->admin];
    }

    private function merge(int $to, int $from, ?int $actor, ?array $key = null, ?string $idem = null): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', "/v2/players/$to/merges", [
            'key' => $key ?? $this->key(),
            'body' => ['from_player_id' => $from],
            'headers' => ['Idempotency-Key' => $idem ?? 'w02-merge-' . bin2hex(random_bytes(6))],
        ] + ($actor !== null ? ['actor' => $actor] : []));
    }

    private function move(int $player, int $park, ?int $actor, ?array $key = null): \Ork\Api\Kernel\Response
    {
        return $this->call('POST', "/v2/players/$player/moves", ['key' => $key ?? $this->key(), 'body' => ['park_id' => $park]] + ($actor !== null ? ['actor' => $actor] : []));
    }

    private function exists(int $player): bool
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ?');
        $st->execute([$player]);
        return (int) $st->fetchColumn() === 1;
    }

    private function grantsOf(int $player): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'authorization WHERE mundane_id = ?');
        $st->execute([$player]);
        return (int) $st->fetchColumn();
    }

    // -- boundary ------------------------------------------------------------------------------------------------

    public function testMoveBoundaries(): void
    {
        $this->assertBoundary('movePlayer', ['player_id' => $this->w->target], ['park_id' => $this->w->parkA2]);
    }

    /** assertBoundary sends no Idempotency-Key, which this route requires before its policy runs: the cases by hand. */
    public function testMergeBoundaries(): void
    {
        $dup = $this->w->player($this->w->kA, $this->w->parkA);
        $path = '/v2/players/' . $this->w->target . '/merges';
        $idem = ['Idempotency-Key' => 'w02-boundary-' . bin2hex(random_bytes(4))];
        $body = ['from_player_id' => $dup];
        $this->assertProblem($this->call('POST', $path, ['body' => $body, 'headers' => $idem]), 401, 'key_required');
        $this->assertProblem($this->call('POST', $path, ['body' => $body, 'headers' => $idem, 'key' => ['key_type' => 'secret', 'scopes' => ['players:read']]]), 403, 'insufficient_scope');
        $this->assertProblem($this->call('POST', $path, ['body' => $body, 'headers' => $idem, 'key' => $this->key()]), 401, 'actor_required');
        $this->assertProblem($this->call('POST', $path, ['body' => $body, 'headers' => $idem, 'key' => $this->key(), 'query' => ['key' => 'ork_sk_in_the_url']]), 400, 'credentials_in_query');
        $r = $this->call('POST', $path, ['body' => $body + ['zz_not_a_property' => 1], 'headers' => $idem, 'key' => $this->key(), 'actor' => $this->w->parkEdit]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertContains('body.zz_not_a_property', array_column($this->json($r)['errors'], 'field'));
        $this->assertProblem($this->call('POST', $path, ['body' => $body, 'key' => $this->key(), 'actor' => $this->w->parkEdit]), 400, 'idempotency_key_required');
        $this->assertTrue($this->exists($dup), 'no merge through any boundary case');
    }

    // -- merge ---------------------------------------------------------------------------------------------------

    public function testParkOfficerMergesADuplicateOfTheirPark(): void
    {
        $dup = $this->w->player($this->w->kA, $this->w->parkA);
        $this->w->fx->insert('mundane_note', ['mundane_id' => $dup, 'note' => 'W02 merge note', 'description' => '', 'given_by' => '', 'date' => '2026-01-01', 'date_complete' => '2026-01-01']);
        $idem = 'w02-merge-' . bin2hex(random_bytes(6));
        $r = $this->merge($this->w->target, $dup, $this->w->parkEdit, null, $idem);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['player_id' => $this->w->target, 'merged_player_id' => $dup], $this->json($r)['data']);
        $this->assertMatchesSchema($r, 'PlayerMergeOutcome');
        $this->assertFalse($this->exists($dup));
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . "mundane_note WHERE mundane_id = ? AND note = 'W02 merge note'");
        $st->execute([$this->w->target]);
        $this->assertSame(1, (int) $st->fetchColumn(), 'the duplicate\'s records moved to the survivor');
        $audit = $this->w->dangerAudit('Player', $dup, 'Player::MergePlayer');
        $this->assertCount(1, $audit);
        $this->assertSame($this->w->parkEdit, (int) $audit[0]['by_whom_id']);

        // a retry with the same key: the policy runs before a replay, and the duplicate is gone, so 404 and no second merge
        $again = $this->merge($this->w->target, $dup, $this->w->parkEdit, null, $idem);
        $this->assertProblem($again, 404, 'not_found');
        $this->assertCount(1, $this->w->dangerAudit('Player', $dup, 'Player::MergePlayer'), 'merged once');
    }

    public function testASourceHoldingGrantsIsRefusedUnlessTheActorIsAnAdmin(): void
    {
        $dup = $this->w->player($this->w->kA, $this->w->parkA);
        $this->w->grant($dup, ['kingdom_id' => $this->w->kA], 'create');
        $r = $this->merge($this->w->target, $dup, $this->w->parkEdit);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertStringContainsString('authorization grants', (string) $this->json($r)['detail']);
        $this->assertTrue($this->exists($dup));
        $this->assertSame(0, $this->grantsOf($this->w->target), 'no grant moved');

        // an admin without admin:write is no admin on a write (U-P3-2): the policy refuses before the grant check
        $this->assertProblem($this->merge($this->w->target, $dup, $this->w->admin, $this->adminKey(false)), 403, 'insufficient_scope');
        $this->assertTrue($this->exists($dup));

        $r = $this->merge($this->w->target, $dup, $this->w->admin, $this->adminKey());
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertFalse($this->exists($dup));
        $this->assertSame(1, $this->grantsOf($this->w->target), 'the grant moved to the survivor');
    }

    public function testASourceHoldingAnOfficerSeatIsRefused(): void
    {
        // cross-kingdom GMR: homed in kingdom A, seated as kingdom B's GMR, with no ork_authorization row at all
        $gmr = $this->w->player($this->w->kA, $this->w->parkA);
        $seat = $this->w->fx->insert('officer', ['kingdom_id' => $this->w->kB, 'park_id' => 0, 'mundane_id' => $gmr, 'role' => 'GMR', 'system' => 0, 'authorization_id' => 0]);
        $r = $this->merge($this->w->target, $gmr, $this->w->parkEdit);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertStringContainsString('officer seat', (string) $this->json($r)['detail']);
        $this->assertTrue($this->exists($gmr));
        $holder = fn (): int => (int) $this->pdo->query('SELECT mundane_id FROM ' . DB_PREFIX . 'officer WHERE officer_id = ' . (int) $seat)->fetchColumn();
        $this->assertSame($gmr, $holder(), 'the seat did not move');

        $r = $this->merge($this->w->target, $gmr, $this->w->admin, $this->adminKey());
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame($this->w->target, $holder(), 'an admin may merge it; the seat moves to the survivor');
    }

    public function testASourceOwningAnEventIsRefused(): void
    {
        $owner = $this->w->player($this->w->kA, $this->w->parkA);
        $event = $this->w->fx->insert('event', ['kingdom_id' => $this->w->kB, 'park_id' => $this->w->parkB, 'mundane_id' => $owner, 'unit_id' => 0, 'name' => 'W02 merge guard event']);
        $r = $this->merge($this->w->target, $owner, $this->w->parkEdit);
        $this->assertProblem($r, 409, 'conflict');
        $this->assertStringContainsString('event ownership', (string) $this->json($r)['detail']);
        $this->assertTrue($this->exists($owner));
        $this->assertFalse((bool) \Ork3::$Lib->authorization->HasAuthority($this->w->target, AUTH_EVENT, $event, AUTH_EDIT), 'the survivor gained nothing');

        $r = $this->merge($this->w->target, $owner, $this->w->admin, $this->adminKey());
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame($this->w->target, (int) $this->pdo->query('SELECT mundane_id FROM ' . DB_PREFIX . 'event WHERE event_id = ' . (int) $event)->fetchColumn());
    }

    public function testMergeMovesTheDuplicatesRecords(): void
    {
        $dup = $this->w->player($this->w->kA, $this->w->parkA);
        $class = (int) $this->pdo->query('SELECT class_id FROM ' . DB_PREFIX . 'class WHERE active = 1 ORDER BY class_id LIMIT 1')->fetchColumn();
        $award = $this->w->fx->insert('awards', ['mundane_id' => $dup, 'date' => '2025-05-05', 'custom_name' => 'W02 merge award', 'entered_at' => '2025-05-05 10:00:00']);
        $att = $this->w->fx->insert('attendance', ['mundane_id' => $dup, 'class_id' => $class, 'date' => '2024-03-03', 'park_id' => $this->w->parkA, 'kingdom_id' => $this->w->kA, 'credits' => 1, 'entered_at' => '2024-03-03 10:00:00']);
        $dues = $this->w->fx->insert('dues', ['mundane_id' => $dup, 'kingdom_id' => $this->w->kA, 'park_id' => $this->w->parkA, 'terms' => 1]);
        $this->w->fx->insert('class_reconciliation', ['mundane_id' => $dup, 'class_id' => $class, 'reconciled' => 7]);
        $unit = $this->w->fx->insert('unit', ['name' => 'W02 merge unit', 'description' => '', 'history' => '', 'url' => '']);
        $member = $this->w->fx->insert('unit_mundane', ['unit_id' => $unit, 'mundane_id' => $dup, 'title' => '']);

        $r = $this->merge($this->w->target, $dup, $this->w->parkEdit);
        $this->assertSame(200, $r->status, (string) $r->body);
        $owner = fn (string $table, string $pk, int $id): int => (int) $this->pdo->query('SELECT mundane_id FROM ' . DB_PREFIX . $table . ' WHERE ' . $pk . ' = ' . $id)->fetchColumn();
        $this->assertSame($this->w->target, $owner('awards', 'awards_id', $award));
        $this->assertSame($this->w->target, $owner('attendance', 'attendance_id', $att));
        $this->assertSame($this->w->target, $owner('dues', 'dues_id', $dues));
        $this->assertSame($this->w->target, $owner('unit_mundane', 'unit_mundane_id', $member));
        $st = $this->pdo->prepare('SELECT reconciled FROM ' . DB_PREFIX . 'class_reconciliation WHERE mundane_id = ? AND class_id = ?');
        $st->execute([$this->w->target, $class]);
        $this->assertSame(7, (int) $st->fetchColumn(), 'reconciled credits move to the survivor');
    }

    public function testAnAdminWhoAlsoOfficersBothSidesStillNeedsAdminWriteForGrants(): void
    {
        // a park officer who is also an ORK admin, on a publishable key: the policy passes on the park grant, but the
        // admin exemption of the grant check is masked (U-P3-2), so the merge is refused with 409
        $both = $this->w->player($this->w->kA, $this->w->parkA);
        $this->w->grant($both, ['park_id' => $this->w->parkA], 'edit');
        $this->w->grant($both, [], 'admin');
        $dup = $this->w->player($this->w->kA, $this->w->parkA);
        $this->w->grant($dup, ['park_id' => $this->w->parkA], 'edit');
        $pub = ['key_type' => 'publishable', 'scopes' => ['players:write'], 'owner_mundane_id' => $both];
        $this->assertProblem($this->merge($this->w->target, $dup, $both, $pub), 409, 'conflict');
        $this->assertTrue($this->exists($dup));
    }

    public function testMergeRefusals(): void
    {
        $dupA = $this->w->player($this->w->kA, $this->w->parkA);
        $dupB = $this->w->player($this->w->kB, $this->w->parkB);
        // not an officer of both players
        $this->assertProblem($this->merge($this->w->target, $dupB, $this->w->kingdomEdit), 403, 'forbidden');
        $this->assertProblem($this->merge($this->w->target, $dupA, $this->w->foreign), 403, 'forbidden');
        $this->assertProblem($this->merge($this->w->target, $dupA, $this->w->stranger), 403, 'forbidden');
        // officer of both, but the domain wants an admin across kingdoms
        $both = $this->w->player($this->w->kA, $this->w->parkA);
        $this->w->grant($both, ['kingdom_id' => $this->w->kA], 'create');
        $this->w->grant($both, ['kingdom_id' => $this->w->kB], 'create');
        $this->assertProblem($this->merge($this->w->target, $dupB, $both), 403, 'forbidden');
        $this->assertTrue($this->exists($dupA));
        $this->assertTrue($this->exists($dupB));
        // a Legend and a non-Legend never merge
        $legend = $this->w->player($this->w->kA, $this->w->parkA, ['is_legend' => 1]);
        $this->assertProblem($this->merge($this->w->target, $legend, $this->w->parkEdit), 403, 'forbidden');
        $this->assertTrue($this->exists($legend));
    }

    public function testMergeInputRules(): void
    {
        $r = $this->merge($this->w->target, $this->w->target, $this->w->parkEdit);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.from_player_id'], array_column($this->json($r)['errors'], 'field'));
        // a source that does not exist (or no longer does) is unknown to the policy: 404
        $this->assertProblem($this->merge($this->w->target, 2147000000, $this->w->parkEdit), 404, 'not_found');
        $this->assertProblem($this->merge(2147000000, $this->w->stranger, $this->w->parkEdit), 404, 'not_found');
        $this->assertTrue($this->exists($this->w->stranger));
    }

    // -- move ----------------------------------------------------------------------------------------------------

    public function testAnOfficerOfBothParksMovesThePlayerAndTheWaiverClears(): void
    {
        $mover = $this->w->player($this->w->kA, $this->w->parkA);
        $this->w->grant($mover, ['kingdom_id' => $this->w->kA], 'create');
        $this->w->fx->updatePlayer($this->w->target, ['waivered' => 1, 'park_member_since' => '2020-01-01']);
        $r = $this->move($this->w->target, $this->w->parkA2, $mover);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'PlayerMoveOutcome');
        $this->assertSame(['player_id' => $this->w->target, 'park_id' => $this->w->parkA2, 'kingdom_id' => $this->w->kA, 'waivered' => false], $this->json($r)['data']);
        $this->assertSame($this->w->parkA2, (int) $this->w->column($this->w->target, 'park_id'));
        $this->assertSame(0, (int) $this->w->column($this->w->target, 'waivered'), 'RT-26: a move clears the waiver');
        $this->assertSame(date('Y-m-d'), (string) $this->w->column($this->w->target, 'park_member_since'));
        $this->assertNotEmpty($this->w->dangerAudit('Player', $this->w->target, 'Player::MovePlayer'));
    }

    public function testMoveAcrossKingdomsByAnAdmin(): void
    {
        $r = $this->move($this->w->target, $this->w->parkB, $this->w->admin, $this->adminKey());
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame(['player_id' => $this->w->target, 'park_id' => $this->w->parkB, 'kingdom_id' => $this->w->kB, 'waivered' => false], $this->json($r)['data']);
        $this->assertSame($this->w->kB, (int) $this->w->column($this->w->target, 'kingdom_id'));
    }

    public function testAnOfficerOfOnlyTheSourceParkMovesThePlayer(): void
    {
        // park create over the current park only: enough, as on the website (MovePlayer, 2026-10-04)
        $r = $this->move($this->w->target, $this->w->parkA2, $this->w->parkCreate);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame($this->w->parkA2, (int) $this->w->column($this->w->target, 'park_id'));
    }

    public function testAnOfficerOfOnlyTheDestinationParkMovesThePlayer(): void
    {
        // park create over the destination only: enough too (a receiving park pulls a player in)
        $r = $this->move($this->w->target, $this->w->parkA2, $this->w->park2Create);
        $this->assertSame(200, $r->status, (string) $r->body);
        $this->assertSame($this->w->parkA2, (int) $this->w->column($this->w->target, 'park_id'));
    }

    public function testMoveRefusals(): void
    {
        // no create authority over either end: the source is a player fact, so the refusal is 404 (P3-21)
        foreach ([$this->w->parkEdit, $this->w->kingdomEdit, $this->w->stranger, $this->w->foreign] as $actor) {
            $this->assertProblem($this->move($this->w->target, $this->w->parkA2, $actor), 404, 'not_found');
        }
        $this->assertSame($this->w->parkA, (int) $this->w->column($this->w->target, 'park_id'), 'never moved');
        $this->assertProblem($this->move($this->w->target, $this->w->parkB, $this->w->admin, $this->adminKey(false)), 403, 'insufficient_scope');
        $this->assertSame($this->w->parkA, (int) $this->w->column($this->w->target, 'park_id'));
    }

    public function testAnOutsiderCannotMoveAPlayerWhoseAuthorityTheyDoNotCover(): void
    {
        // wave 3A review I-2: kingdom B's officer (park create over the destination) pulling kingdom A's Monarch into
        // kingdom B would change the Monarch's kingdom and make the outsider their officer
        $monarch = $this->w->player($this->w->kA, $this->w->parkA);
        $this->w->grant($monarch, ['kingdom_id' => $this->w->kA], 'create');
        $this->w->fx->insert('officer', ['kingdom_id' => $this->w->kA, 'park_id' => 0, 'mundane_id' => $monarch, 'role' => 'Monarch', 'system' => 0, 'authorization_id' => 0]);
        $this->w->fx->updatePlayer($monarch, ['waivered' => 1]);
        $this->assertProblem($this->move($monarch, $this->w->parkB, $this->w->foreign), 403, 'forbidden');
        $this->assertSame($this->w->parkA, (int) $this->w->column($monarch, 'park_id'), 'nothing changed');
        $this->assertSame($this->w->kA, (int) $this->w->column($monarch, 'kingdom_id'));
        $this->assertSame(1, (int) $this->w->column($monarch, 'waivered'));
        $this->assertSame([], $this->w->dangerAudit('Player', $monarch, 'Player::MovePlayer'));
        // someone who covers the Monarch's authority may move them
        $this->assertSame(200, $this->move($monarch, $this->w->parkB, $this->w->admin, $this->adminKey())->status);
    }

    public function testAnOfficerOfTheDestinationInAnotherKingdomPullsThePlayerIn(): void
    {
        $r = $this->move($this->w->target, $this->w->parkB, $this->w->foreign);
        $this->assertSame(200, $r->status, (string) $r->body);
        // the tier is judged against the home the request started with (Context memoises the player scope), where this
        // officer has no authority: `waivered` is left out, the conservative side
        $this->assertSame(['player_id' => $this->w->target, 'park_id' => $this->w->parkB, 'kingdom_id' => $this->w->kB], $this->json($r)['data']);
        $this->assertSame(0, (int) $this->w->column($this->w->target, 'waivered'));
    }

    public function testMoveInputRules(): void
    {
        $mover = $this->w->player($this->w->kA, $this->w->parkA);
        $this->w->grant($mover, ['kingdom_id' => $this->w->kA], 'create');
        $this->w->fx->updatePlayer($this->w->target, ['waivered' => 1]);
        $r = $this->move($this->w->target, $this->w->parkA, $mover);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertSame(['body.park_id'], array_column($this->json($r)['errors'], 'field'));
        $this->assertSame(1, (int) $this->w->column($this->w->target, 'waivered'), 'a no-op move does not clear the waiver');
        $this->assertProblem($this->move($this->w->target, 2147000000, $mover), 404, 'not_found');
        $this->assertProblem($this->move(2147000000, $this->w->parkA2, $mover), 404, 'not_found');
        $this->assertProblem($this->call('POST', '/v2/players/' . $this->w->target . '/moves', ['key' => $this->key(), 'actor' => $mover, 'body' => ['park_id' => 0]]), 422, 'validation_failed');

        $legend = $this->w->player($this->w->kA, $this->w->parkA, ['is_legend' => 1]);
        $this->assertProblem($this->move($legend, $this->w->parkA2, $mover), 403, 'forbidden');
        $this->assertSame($this->w->parkA, (int) $this->w->column($legend, 'park_id'));
    }
}
