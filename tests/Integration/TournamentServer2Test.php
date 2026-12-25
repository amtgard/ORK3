<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Fix round 2, server half (final click-test findings):
 *  A. a withdrawal that finished a bracket is undone by Reopen + Active, in every format;
 *  B. roster Withdraw / Reactivate never touches a bracket disqualification;
 *  C. resets: automatic results downstream cascade, withdrawn fighters' fought results and
 *     void rows refuse with a route, GetMatches carries ResetBlock / ResetAlso;
 *  D. Swiss / round robin returns: reactivated fighters rejoin or get matches, a Swiss with
 *     one fighter left completes, the tiebreaker race loser is told the truth;
 *  E. GetMatches Counts: byes excluded, ironman fights counted;
 *  F. points: negative / thousands input refused, same-cell conflict detected;
 *  G. ironman: stale ring state refused, live ring edit applied or refused;
 *  H. a late entrant gets a real seed at the draw.
 */
final class TournamentServer2Test extends TestCase
{
    private LegendFixture $fixture;
    private int $park = 0;
    private int $kingdom = 0;
    private string $token = '';
    private int $tournament = 0;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        Legend::clearMemo();
        $this->fixture    = LegendFixture::create();
        $this->park       = $this->fixture->firstParkId();
        $this->kingdom    = $this->fixture->kingdomIdForPark($this->park);
        $this->token      = $this->fixture->addSession($this->fixture->addOrkAdmin($this->park));
        $this->tournament = $this->fixture->addTournament($this->kingdom, $this->park, date('Y-m-d H:i:s', strtotime('+2 days')));
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $pdo = $this->fixture->pdo();
            $tid = (int) $this->tournament;
            $pdo->exec('DELETE FROM ' . DB_PREFIX . 'point_score WHERE bracket_id IN (SELECT bracket_id FROM ' . DB_PREFIX . 'bracket WHERE tournament_id = ' . $tid . ')');
            foreach (['match', 'tournament_event', 'tournament_seq', 'bracket'] as $table) {
                $pdo->exec('DELETE FROM ' . DB_PREFIX . $table . ' WHERE tournament_id = ' . $tid);
            }
            $this->fixture->cleanup();
        }
    }

    private function lib(): Tournament
    {
        return new Tournament();
    }

    /** @param array<string, mixed> $req */
    private function call(string $method, array $req): array
    {
        return $this->lib()->$method($req + ['Token' => $this->token, 'TournamentId' => $this->tournament]);
    }

    /** @param array<string, mixed> $req */
    private function ok(string $method, array $req): array
    {
        $r = $this->call($method, $req);
        $this->assertSame(0, (int) $r['Status'], $method . ': ' . json_encode($r));

        return $r;
    }

    private function refused(string $method, array $req, string $needle = ''): array
    {
        $r = $this->call($method, $req);
        $this->assertNotSame(0, (int) $r['Status'], $method . ' should be refused: ' . json_encode($r));
        if ($needle !== '') {
            $this->assertStringContainsString($needle, (string) ($r['Detail'] ?? '') . ' ' . (string) ($r['Error'] ?? ''));
        }

        return $r;
    }

    /**
     * @param array<string, mixed> $extra
     * @return array{0: int, 1: array<int, int>}
     */
    private function bracket(string $method, int $n, array $extra = [], bool $generate = true): array
    {
        $b = (int) $this->ok('AddBracket', $extra + [
            'Style' => 'Single Sword', 'StyleNote' => '', 'Method' => $method, 'Rings' => 1,
            'Participants' => 'individual', 'Seeding' => 'manual', 'DurationMinutes' => 0, 'BestOf' => 1,
        ])['Detail'];
        $p = [];
        for ($i = 1; $i <= $n; $i++) {
            $p[$i] = (int) $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => 'F' . $i, 'MundaneId' => 0])['Detail']['ParticipantId'];
        }
        $this->ok('ReorderSeeds', ['BracketId' => $b, 'Order' => array_values($p)]);
        if ($generate) {
            $this->ok('GenerateMatches', ['BracketId' => $b]);
        }

        return [$b, $p];
    }

    /** @return list<array<string, mixed>> */
    private function matchList(int $bracket): array
    {
        return $this->lib()->GetMatches(['BracketId' => $bracket])['Detail'];
    }

    private function findMatch(int $bracket, string $side, int $round, int $num): ?array
    {
        foreach ($this->matchList($bracket) as $m) {
            if ($m['BracketSide'] === $side && (int) $m['Round'] === $round && (int) $m['Match'] === $num) {
                return $m;
            }
        }

        return null;
    }

    /** The (non-void) match holding both fighters, in any round. */
    private function between(int $bracket, int $a, int $b, string $side = ''): ?array
    {
        foreach ($this->matchList($bracket) as $m) {
            $pair = [(int) $m['Participant1Id'], (int) $m['Participant2Id']];
            if (!$m['Voided'] && in_array($a, $pair, true) && in_array($b, $pair, true) && ($side === '' || $m['BracketSide'] === $side)) {
                return $m;
            }
        }

        return null;
    }

    private function win(array $m, int $winner): void
    {
        $r = $this->call('PostMatchResult', [
            'MatchId' => $m['MatchId'], 'Result' => ((int) $m['Participant1Id'] === $winner) ? '1-wins' : '2-wins',
            'Participant1Id' => $m['Participant1Id'], 'Participant2Id' => $m['Participant2Id'],
        ]);
        $this->assertSame(0, (int) $r['Status'], json_encode($r));
    }

    /** Plays every open two-sided match, the lower participant id winning. */
    private function playOut(int $bracket, ?callable $skip = null): void
    {
        for ($guard = 0; $guard < 500; $guard++) {
            $next = null;
            foreach ($this->matchList($bracket) as $m) {
                if (!$m['Result'] && !$m['Voided'] && $m['Participant1Id'] && $m['Participant2Id'] && !($skip && $skip($m))) {
                    $next = $m;
                    break;
                }
            }
            if ($next === null) {
                return;
            }
            $this->win($next, min((int) $next['Participant1Id'], (int) $next['Participant2Id']));
        }
    }

    private function bracketStatus(int $bracket): string
    {
        return (string) $this->fixture->value('bracket', 'status', 'bracket_id = ' . $bracket);
    }

    private function pstatus(int $pid): string
    {
        return (string) $this->fixture->value('participant', 'status', 'participant_id = ' . $pid);
    }

    private function setStatus(int $bracket, int $pid, string $status, string $mode = ''): array
    {
        return $this->call('UpdateParticipantStatus', ['BracketId' => $bracket, 'ParticipantId' => $pid, 'Status' => $status, 'Mode' => $mode]);
    }

    private function openTwoSided(int $bracket): int
    {
        return count(array_filter($this->matchList($bracket), fn ($m) => !$m['Result'] && !$m['Voided'] && $m['Participant1Id'] && $m['Participant2Id']));
    }

    /** Withdraws $pid (finishing the bracket), then Reopen + Active must restore an open board. */
    private function assertWithdrawalUndoable(int $b, int $pid, bool $finalize = false): void
    {
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $pid, 'Status' => 'withdrawn', 'Mode' => '']);
        $this->assertSame('complete', $this->bracketStatus($b), 'the withdrawal finished the bracket');
        if ($finalize) {
            $this->ok('CompleteBracket', ['BracketId' => $b]);
            $this->assertSame('finalized', $this->bracketStatus($b));
        }
        $locked = $this->setStatus($b, $pid, 'active');
        $this->assertNotSame(0, (int) $locked['Status']);
        $this->assertStringContainsString('Reopen', (string) $locked['Detail'], 'the refusal names the control that exists: Reopen');

        $this->ok('ReopenBracket', ['BracketId' => $b]);
        $this->assertSame('active', $this->bracketStatus($b));
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $pid, 'Status' => 'active', 'Mode' => '']);
        $this->assertSame('active', $this->pstatus($pid));
        $this->assertSame('active', $this->bracketStatus($b));
        $this->assertGreaterThan(0, $this->openTwoSided($b), 'the forfeited match is open to fight again');
        foreach ($this->matchList($b) as $m) {
            $lost = ((int) $m['Participant1Id'] === $pid && $m['Result'] === '2-wins') || ((int) $m['Participant2Id'] === $pid && $m['Result'] === '1-wins');
            if ((int) $m['AutoResolved'] === 1 && $lost) {
                $this->fail('an automatic result against the reactivated fighter survived');
            }
        }
    }

    // ── A. Mistaken withdrawal is always undoable ────────────────────────────

    public function test_single_elim_finalist_withdrawal_is_undone_by_reopen_then_active(): void
    {
        [$b, $p] = $this->bracket('single', 4);
        $this->win($this->findMatch($b, 'winners', 1, 1), $p[1]);
        $this->win($this->findMatch($b, 'winners', 1, 2), $p[2]);
        $this->assertWithdrawalUndoable($b, $p[1]);
        $final = $this->findMatch($b, 'winners', 2, 1);
        $this->assertSame('', (string) $final['Result']);
        $this->win($final, $p[2]);
        $this->assertSame('complete', $this->bracketStatus($b));
    }

    public function test_single_elim_withdrawal_after_finish_bracket_is_undoable(): void
    {
        [$b, $p] = $this->bracket('single', 4);
        $this->win($this->findMatch($b, 'winners', 1, 1), $p[1]);
        $this->win($this->findMatch($b, 'winners', 1, 2), $p[2]);
        $this->assertWithdrawalUndoable($b, $p[2], true);
    }

    public function test_two_and_three_fighter_eliminations_are_undoable(): void
    {
        [$b2, $p2] = $this->bracket('single', 2);
        $this->assertWithdrawalUndoable($b2, $p2[2]);

        [$b3, $p3] = $this->bracket('single', 3);
        $this->playOut($b3, fn ($m) => (int) $m['Round'] === 2);
        $this->assertWithdrawalUndoable($b3, $p3[1]);
    }

    public function test_double_elim_grand_final_withdrawal_is_undoable(): void
    {
        [$b, $p] = $this->bracket('double', 4);
        $this->playOut($b, fn ($m) => $m['BracketSide'] === 'grand-final');
        $gf = $this->findMatch($b, 'grand-final', 1, 1);
        $this->assertNotNull($gf);
        $this->assertWithdrawalUndoable($b, (int) $gf['Participant2Id']);
        $this->assertSame('', (string) $this->findMatch($b, 'grand-final', 1, 1)['Result']);
    }

    public function test_round_robin_two_fighters_and_swiss_withdrawals_are_undoable(): void
    {
        [$rr, $rp] = $this->bracket('round-robin', 2);
        $this->assertWithdrawalUndoable($rr, $rp[2]);

        [$sw, $sp] = $this->bracket('swiss', 4, ['Rings' => 2]);
        $this->playOut($sw, fn ($m) => (int) $m['Round'] === 2 && in_array($sp[1], [(int) $m['Participant1Id'], (int) $m['Participant2Id']], true));
        $this->assertSame('active', $this->bracketStatus($sw));
        $this->assertWithdrawalUndoable($sw, $sp[1]);
    }

    public function test_automatic_result_reset_block_names_reopen_on_a_finished_bracket(): void
    {
        [$b, $p] = $this->bracket('single', 2);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[2], 'Status' => 'withdrawn', 'Mode' => '']);
        $m = $this->findMatch($b, 'winners', 1, 1);
        $this->assertSame(1, (int) $m['AutoResolved']);
        $this->assertStringContainsString('Reopen', (string) $m['ResetBlock']);
        $this->assertStringContainsString('F2', (string) $m['ResetBlock']);
        $this->refused('ResetMatch', ['MatchId' => $m['MatchId']], 'Reopen');
    }

    // ── B. Roster actions never lift a disqualification ──────────────────────

    public function test_roster_withdraw_and_reactivate_leave_a_bracket_dq_alone(): void
    {
        [$b, $p] = $this->bracket('single', 4);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[1], 'Status' => 'disqualified', 'Mode' => '']);
        $semi = $this->findMatch($b, 'winners', 1, 1);
        $this->assertSame(1, (int) $semi['AutoResolved']);
        $num = (int) $this->fixture->value('participant', 'participant_number', 'participant_id = ' . $p[1]);

        $w = $this->ok('UpdateRegistrationStatus', ['ParticipantNumber' => $num, 'Status' => 'withdrawn']);
        $this->assertSame('disqualified', $w['Detail']['Brackets'][0]['Outcome']);
        $this->assertSame('disqualified', $this->pstatus($p[1]));
        $r = $this->ok('UpdateRegistrationStatus', ['ParticipantNumber' => $num, 'Status' => 'active']);
        $this->assertSame('disqualified', $r['Detail']['Brackets'][0]['Outcome']);
        $this->assertSame('disqualified', $this->pstatus($p[1]));
        $this->assertSame(1, (int) $this->findMatch($b, 'winners', 1, 1)['AutoResolved'], 'the DQ forfeit stands');
    }

    // ── C. Reset dead ends ───────────────────────────────────────────────────

    public function test_reset_cascades_through_an_automatic_later_result(): void
    {
        [$b, $p] = $this->bracket('single', 8);
        $qf1 = $this->between($b, $p[1], $p[8]);
        $qf2 = $this->between($b, $p[4], $p[5]);
        $this->win($qf1, $p[1]);
        $this->win($qf2, $p[4]);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[1], 'Status' => 'withdrawn', 'Mode' => '']);
        $semi = $this->between($b, $p[1], $p[4]);
        $this->assertSame(1, (int) $semi['AutoResolved'], 'F4 advanced by walkover');

        $qf2 = $this->between($b, $p[4], $p[5]);
        $this->assertSame('', (string) $qf2['ResetBlock'], 'the walkover after it does not block the reset');
        $this->assertNotSame('', (string) $qf2['ResetAlso']);
        $this->ok('ResetMatch', ['MatchId' => $qf2['MatchId']]);
        $this->win($this->between($b, $p[4], $p[5]), $p[5]);
        $semi = $this->between($b, $p[1], $p[5]);
        $this->assertNotNull($semi);
        $this->assertSame(1, (int) $semi['AutoResolved'], 'the corrected winner gets the walkover');
    }

    public function test_fought_result_of_a_withdrawn_fighter_refuses_reset_with_the_route(): void
    {
        [$rr, $rp] = $this->bracket('round-robin', 4);
        $m = $this->between($rr, $rp[1], $rp[2]);
        $this->win($m, $rp[1]);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $rr, 'ParticipantId' => $rp[1], 'Status' => 'withdrawn', 'Mode' => 'forfeit']);
        $m = $this->between($rr, $rp[1], $rp[2]);
        $this->assertStringContainsString('Active', (string) $m['ResetBlock']);
        $this->refused('ResetMatch', ['MatchId' => $m['MatchId']], 'F1');
        $this->assertSame('1-wins', (string) $this->between($rr, $rp[1], $rp[2])['Result'], 'nothing was reset');

        [$sw, $sp] = $this->bracket('swiss', 4, ['Rings' => 3]);
        $m = $this->between($sw, $sp[1], $sp[3]);
        $this->win($m, $sp[1]);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $sw, 'ParticipantId' => $sp[1], 'Status' => 'withdrawn', 'Mode' => '']);
        $this->refused('ResetMatch', ['MatchId' => $this->between($sw, $sp[1], $sp[3])['MatchId']], 'Active');
    }

    public function test_void_rows_have_nothing_to_reset_and_never_reopen_a_finished_rr(): void
    {
        [$b, $p] = $this->bracket('round-robin', 3);
        $this->playOut($b);
        $this->assertSame('complete', $this->bracketStatus($b));
        $this->ok('ReopenBracket', ['BracketId' => $b]);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[3], 'Status' => 'withdrawn', 'Mode' => 'annul']);
        $this->assertSame('complete', $this->bracketStatus($b));
        $void = $this->between($b, $p[1], $p[3]);
        $this->assertNull($void, 'annulled rows are void');
        foreach ($this->matchList($b) as $m) {
            if ($m['Voided'] && $m['Result']) {
                $this->assertNotSame('', (string) $m['ResetBlock']);
                $this->refused('ResetMatch', ['MatchId' => $m['MatchId']], 'nothing to reset');
            }
        }
        $this->assertSame('complete', $this->bracketStatus($b));
    }

    public function test_reset_label_matches_what_the_server_does_with_tiebreakers(): void
    {
        // Three-way tie: each beats one.
        [$b, $p] = $this->bracket('round-robin', 3);
        $this->win($this->between($b, $p[1], $p[2]), $p[1]);
        $this->win($this->between($b, $p[2], $p[3]), $p[2]);
        $this->win($this->between($b, $p[3], $p[1]), $p[3]);
        $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b]);
        $reg = $this->between($b, $p[1], $p[2], 'winners');
        $this->assertSame('', (string) $reg['ResetBlock']);
        $this->assertStringContainsString('pending tiebreaker', (string) $reg['ResetAlso']);

        $tb = $this->between($b, $p[1], $p[2], 'tiebreaker');
        $this->win($tb, $p[1]);
        $reg = $this->between($b, $p[1], $p[2], 'winners');
        $this->assertStringContainsString('tiebreaker', (string) $reg['ResetBlock']);
        $this->assertStringNotContainsString('pending tiebreaker', (string) $reg['ResetAlso'], 'no promise to remove a played one');
        $this->refused('ResetMatch', ['MatchId' => $reg['MatchId']], 'tiebreaker');
    }

    public function test_reset_block_flags_a_fought_later_match_and_3rd_place(): void
    {
        [$b, $p] = $this->bracket('single', 4);
        $s1 = $this->findMatch($b, 'winners', 1, 1);
        $this->win($s1, $p[1]);
        $this->win($this->findMatch($b, 'winners', 1, 2), $p[2]);
        $this->ok('CreateTiebreakerMatch', ['BracketId' => $b]);
        $this->assertStringContainsString('3rd place', (string) $this->findMatch($b, 'winners', 1, 1)['ResetAlso']);
        $this->win($this->findMatch($b, 'winners', 2, 1), $p[1]);
        $s1 = $this->findMatch($b, 'winners', 1, 1);
        $this->assertNotSame('', (string) $s1['ResetBlock'], 'the final was fought');
        $this->refused('ResetMatch', ['MatchId' => $s1['MatchId']]);
        $this->assertSame('', (string) $this->findMatch($b, 'winners', 2, 1)['ResetBlock']);
    }

    // ── D. Swiss / round robin returns ───────────────────────────────────────

    public function test_swiss_reactivated_fighter_rejoins_the_next_unfought_round(): void
    {
        [$b, $p] = $this->bracket('swiss', 4, ['Rings' => 3]);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[1], 'Status' => 'withdrawn', 'Mode' => '']);
        $this->playOut($b, fn ($m) => (int) $m['Round'] >= 3);
        $r3 = array_filter($this->matchList($b), fn ($m) => (int) $m['Round'] === 3 && ($m['Participant1Id'] || $m['Participant2Id']));
        $this->assertNotEmpty($r3, 'round 3 is paired without F1');
        $res = $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[1], 'Status' => 'active', 'Mode' => '']);
        $this->assertStringContainsString('round 3', (string) ($res['Detail']['Note'] ?? ''));
        $in = [];
        foreach ($this->matchList($b) as $m) {
            if ((int) $m['Round'] === 3 && !$m['Voided']) {
                $in[] = (int) $m['Participant1Id'];
                $in[] = (int) $m['Participant2Id'];
            }
        }
        $this->assertContains($p[1], $in, 'F1 is paired in round 3');
    }

    public function test_swiss_fighter_back_while_the_last_round_is_under_way_meets_someone_in_its_unfought_part(): void
    {
        [$b, $p] = $this->bracket('swiss', 5, ['Rings' => 2]);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[5], 'Status' => 'withdrawn', 'Mode' => '']);
        $this->playOut($b, fn ($m) => (int) $m['Round'] === 2 && in_array($p[1], [(int) $m['Participant1Id'], (int) $m['Participant2Id']], true));
        $res = $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[5], 'Status' => 'active', 'Mode' => '']);
        // The last round still has F1's match unfought: the unfought part is paired again with
        // F5 in (results already recorded stand), and the note says where they are.
        $this->assertStringContainsString('back in round 2', (string) ($res['Detail']['Note'] ?? ''));
        $this->assertSame(1, $this->fixture->count('match', "bracket_id = $b AND round = 2 AND voided = 0 AND (participant_1_id = {$p[5]} OR participant_2_id = {$p[5]})"));
    }

    public function test_swiss_fighter_back_after_every_match_of_the_round_was_fought_sits_it_out(): void
    {
        // F5 is withdrawn before anything is fought; every round is then played out, so the
        // last round (3) is fully fought and the Swiss finishes. Reopen, then Active again:
        // round 3 has nothing left to pair, so F5 sits it out (no points for it) and, as it is
        // the last round, has no more matches. No free bye in a round everyone else fought.
        [$b, $p] = $this->bracket('swiss', 5, ['Rings' => 3]);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[5], 'Status' => 'withdrawn', 'Mode' => '']);
        $this->playOut($b);
        $this->assertSame('complete', $this->bracketStatus($b));
        $pointsBefore = (int) array_column($this->lib()->GetStandings(['BracketId' => $b])['Detail'], 'Points', 'ParticipantId')[$p[5]];
        $this->refused('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[5], 'Status' => 'active', 'Mode' => ''], 'Reopen');

        $this->ok('ReopenBracket', ['BracketId' => $b]);
        $res = $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[5], 'Status' => 'active', 'Mode' => '']);
        $note = (string) ($res['Detail']['Note'] ?? '');
        $this->assertMatchesRegularExpression('/sits out round 3|no more matches/', $note, 'the note says F5 sits the fought round out: ' . $note);
        $this->assertSame(0, $this->fixture->count('match', "bracket_id = $b AND round = 3 AND voided = 0 AND (participant_1_id = {$p[5]} OR participant_2_id = {$p[5]})"), 'no row for F5 in a round everyone else fought');
        $after = array_column($this->lib()->GetStandings(['BracketId' => $b])['Detail'], 'Points', 'ParticipantId');
        $this->assertSame($pointsBefore, (int) $after[$p[5]], 'no points for a round F5 did not fight');
    }

    public function test_round_robin_late_return_gets_matches(): void
    {
        // Odd field: the returning fighter takes every bye.
        [$b, $p] = $this->bracket('round-robin', 4, [], false);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[4], 'Status' => 'withdrawn', 'Mode' => '']);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $res = $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[4], 'Status' => 'active', 'Mode' => '']);
        $this->assertNotSame('', (string) ($res['Detail']['Note'] ?? ''));
        foreach ([1, 2, 3] as $i) {
            $this->assertNotNull($this->between($b, $p[4], $p[$i]), 'F4 meets F' . $i);
        }
        $this->assertCount(6, array_filter($this->matchList($b), fn ($m) => $m['Participant1Id'] && $m['Participant2Id']));

        // Even field: the returning fighter's matches are added.
        [$e, $q] = $this->bracket('round-robin', 3, [], false);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $e, 'ParticipantId' => $q[3], 'Status' => 'withdrawn', 'Mode' => '']);
        $this->ok('GenerateMatches', ['BracketId' => $e]);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $e, 'ParticipantId' => $q[3], 'Status' => 'active', 'Mode' => '']);
        $this->assertNotNull($this->between($e, $q[3], $q[1]));
        $this->assertNotNull($this->between($e, $q[3], $q[2]));
        $this->playOut($e);
        $this->assertSame('complete', $this->bracketStatus($e));
    }

    public function test_elimination_late_return_says_they_are_not_in_the_draw(): void
    {
        [$b, $p] = $this->bracket('single', 5, [], false);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[5], 'Status' => 'withdrawn', 'Mode' => '']);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $res = $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[5], 'Status' => 'active', 'Mode' => '']);
        $this->assertStringContainsString('draw', (string) ($res['Detail']['Note'] ?? ''));
    }

    public function test_two_fighter_swiss_with_one_withdrawn_completes(): void
    {
        [$b, $p] = $this->bracket('swiss', 2, ['Rings' => 2]);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[2], 'Status' => 'withdrawn', 'Mode' => '']);
        $this->assertSame('complete', $this->bracketStatus($b));
        $this->ok('ReopenBracket', ['BracketId' => $b]);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[2], 'Status' => 'active', 'Mode' => '']);
        $this->playOut($b);
        $this->assertSame('complete', $this->bracketStatus($b));
        $this->assertCount(2, array_filter($this->matchList($b), fn ($m) => $m['Participant1Id'] && $m['Participant2Id'] && $m['Result']));
    }

    public function test_tiebreaker_race_loser_is_told_a_tiebreaker_was_started(): void
    {
        [$b, $p] = $this->bracket('round-robin', 3);
        $this->win($this->between($b, $p[1], $p[2]), $p[1]);
        $this->win($this->between($b, $p[2], $p[3]), $p[2]);
        $this->win($this->between($b, $p[3], $p[1]), $p[3]);
        $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b]);
        $r = $this->refused('CreateRoundRobinTiebreaker', ['BracketId' => $b], 'already');
        $this->assertTrue(!empty($r['Stale']));
        $this->refused('DeclineRoundRobinTiebreaker', ['BracketId' => $b], 'tiebreaker');
    }

    // ── E. Match counts ──────────────────────────────────────────────────────

    public function test_counts_exclude_byes_and_include_ironman_fights(): void
    {
        [$rr, ] = $this->bracket('round-robin', 5);
        $this->playOut($rr);
        $rows = $this->matchList($rr);
        $this->assertSame(10, array_sum(array_map(fn ($m) => (int) $m['Counts'], $rows)), '5 fighters: 10 matches, byes excluded');

        [$el, ] = $this->bracket('single', 5);
        $this->assertSame(4, array_sum(array_map(fn ($m) => (int) $m['Counts'], $this->matchList($el))), '5 fighters: 4 matches');

        [$sw, ] = $this->bracket('swiss', 5, ['Rings' => 3]);
        $this->assertSame(6, array_sum(array_map(fn ($m) => (int) $m['Counts'], $this->matchList($sw))), '5 fighters, 3 rounds: 2 per round');

        [$im, $ip] = $this->bracket('ironman', 3);
        $this->ok('RecordIronmanWin', ['BracketId' => $im, 'WinnerId' => $ip[1], 'RingNumber' => 1]);
        $this->ok('RecordIronmanWin', ['BracketId' => $im, 'WinnerId' => $ip[2], 'RingNumber' => 1]);
        $this->assertSame(2, array_sum(array_map(fn ($m) => (int) $m['Counts'], $this->matchList($im))));
    }

    // ── F. Points input and same-cell conflicts ──────────────────────────────

    public function test_points_negative_and_thousands_refused_and_same_cell_conflict_detected(): void
    {
        [$b, $p] = $this->bracket('points', 2, ['PointRounds' => 1, 'PointMode' => 'open', 'PointScale' => '']);
        $sc = fn ($pts, array $x = []) => $this->call('SavePointScore', $x + ['BracketId' => $b, 'ParticipantId' => $p[1], 'Round' => 1, 'Points' => $pts]);
        $neg = $sc('-5');
        $this->assertNotSame(0, (int) $neg['Status']);
        $this->assertStringContainsString('negative', (string) $neg['Detail']);
        $th = $sc('1,234.5');
        $this->assertNotSame(0, (int) $th['Status']);
        $this->assertStringContainsString('thousands', (string) $th['Detail']);

        $this->assertSame(0, (int) $sc('7', ['Previous' => ''])['Status']);
        // Device B still shows the empty cell and types 9.
        $c = $sc('9', ['Previous' => '']);
        $this->assertNotSame(0, (int) $c['Status']);
        $this->assertSame('7.00', $c['Conflict']['Current'] ?? null);
        $this->assertSame('7.00', (string) $this->fixture->value('point_score', 'points', "bracket_id = $b AND participant_id = {$p[1]} AND round = 1"));
        // B chooses theirs knowing the current value.
        $this->assertSame(0, (int) $sc('9', ['Previous' => '7.00'])['Status']);
        // Saving the value already stored is never a conflict.
        $this->assertSame(0, (int) $sc('9', ['Previous' => '3'])['Status']);
        // Older clients (no Previous) still save.
        $this->assertSame(0, (int) $sc('8')['Status']);
    }

    // ── G. Ironman ───────────────────────────────────────────────────────────

    public function test_ironman_stale_ring_state_is_refused(): void
    {
        [$b, $p] = $this->bracket('ironman', 3, ['Rings' => 2]);
        $first = $this->ok('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[1], 'RingNumber' => 1, 'LastFightNum' => 0, 'ActionId' => 'srv2-a1'])['Detail'];
        $n1 = (int) $first['FightNum'];
        // Device B saw the empty ring too and taps the same fight.
        $stale = $this->refused('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[1], 'RingNumber' => 1, 'LastFightNum' => 0, 'ActionId' => 'srv2-b1'], 'Another scorer');
        $this->assertTrue(!empty($stale['Stale']));
        // A retry of A's request (same ActionId) is the same fight, not a refusal.
        $dup = $this->ok('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[1], 'RingNumber' => 1, 'LastFightNum' => 0, 'ActionId' => 'srv2-a1'])['Detail'];
        $this->assertSame(1, (int) $dup['Duplicate']);
        // Fast sequential scoring with the right ring state, and another ring, both work.
        $this->ok('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[1], 'RingNumber' => 1, 'LastFightNum' => $n1, 'ActionId' => 'srv2-a2']);
        $this->ok('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[2], 'RingNumber' => 2, 'LastFightNum' => 0, 'ActionId' => 'srv2-c1']);
        $this->assertCount(3, $this->matchList($b), 'three fights, none twice');
    }

    public function test_ironman_rings_change_while_live(): void
    {
        [$b, $p] = $this->bracket('ironman', 4, ['Rings' => 2]);
        $this->ok('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[1], 'RingNumber' => 2]);
        $edit = fn (int $rings) => $this->call('UpdateBracket', [
            'BracketId' => $b, 'Style' => 'Single Sword', 'StyleNote' => '', 'Method' => 'ironman', 'Rings' => $rings,
            'Participants' => 'individual', 'Seeding' => 'manual', 'DurationMinutes' => 0, 'BestOf' => 1,
        ]);
        $this->assertSame(0, (int) $edit(3)['Status']);
        $this->assertSame(3, (int) $this->fixture->value('bracket', 'rings', 'bracket_id = ' . $b));
        $down = $edit(1);
        $this->assertNotSame(0, (int) $down['Status']);
        $this->assertStringContainsString('Ring 2', (string) ($down['Detail'] ?? '') . ' ' . (string) ($down['Error'] ?? ''));
        $this->assertSame(0, (int) $edit(2)['Status']);
        $this->assertSame(2, (int) $this->fixture->value('bracket', 'rings', 'bracket_id = ' . $b));
    }

    // ── H. Late entrant seed ─────────────────────────────────────────────────

    public function test_late_entrant_gets_the_next_seed_at_the_draw(): void
    {
        [$b, $p] = $this->bracket('single', 4, [], false);
        $late = (int) $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => 'F5', 'MundaneId' => 0])['Detail']['ParticipantId'];
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->assertSame(5, (int) $this->fixture->value('participant', 'seed', 'participant_id = ' . $late));
    }
}
