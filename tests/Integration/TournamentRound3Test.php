<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Fix round 3, server half (acceptance click test of 4b2d51226):
 *  2. a tiebreaker only makes active fighters fight; a withdrawn fighter in the tie forfeits,
 *     and the only active one wins outright; an older unplayable tiebreaker is repaired;
 *     automatic tiebreaker cards never demand a Reset they do not have;
 *  4. Finish on a round robin / Swiss tied for first keeps the joint-winners / tiebreaker
 *     choice; an all-void round robin can be finished;
 *  5. a refused reactivation names the matches to reset;
 *  6. ironman: a tap from a screen that missed an undo + re-record is refused, and a retry
 *     of a fight that was undone since says so;
 *  7. points: 3 decimals and over 999.99 get a message.
 */
final class TournamentRound3Test extends TestCase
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

    /** @param array<string, mixed> $req */
    private function call(string $method, array $req): array
    {
        return (new Tournament())->$method($req + ['Token' => $this->token, 'TournamentId' => $this->tournament]);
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

    /** @return array{0: int, 1: array<int, int>} */
    private function bracket(string $method, int $n, array $extra = []): array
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
        $this->ok('GenerateMatches', ['BracketId' => $b]);

        return [$b, $p];
    }

    /** @return list<array<string, mixed>> */
    private function matchList(int $bracket): array
    {
        return (new Tournament())->GetMatches(['BracketId' => $bracket])['Detail'];
    }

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

    private function win(array $m, int $winner): array
    {
        return $this->ok('PostMatchResult', [
            'MatchId' => $m['MatchId'], 'Result' => ((int) $m['Participant1Id'] === $winner) ? '1-wins' : '2-wins',
            'Participant1Id' => $m['Participant1Id'], 'Participant2Id' => $m['Participant2Id'],
        ]);
    }

    private function bracketStatus(int $bracket): string
    {
        return (string) $this->fixture->value('bracket', 'status', 'bracket_id = ' . $bracket);
    }

    private function setStatus(int $b, int $pid, string $status, string $mode = ''): array
    {
        return $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $pid, 'Status' => $status, 'Mode' => $mode]);
    }

    /** Open two-sided matches that hold a withdrawn / disqualified fighter: unplayable. */
    private function unplayable(int $bracket): array
    {
        $out = [];
        $st = [];
        foreach ((new Tournament())->GetStandings(['BracketId' => $bracket])['Detail'] as $s) {
            $st[(int) $s['ParticipantId']] = (string) $s['Status'];
        }
        foreach ($this->matchList($bracket) as $m) {
            if (!$m['Result'] && !$m['Voided'] && $m['Participant1Id'] && $m['Participant2Id']
                && (($st[(int) $m['Participant1Id']] ?? 'active') !== 'active' || ($st[(int) $m['Participant2Id']] ?? 'active') !== 'active')) {
                $out[] = $m['MatchId'];
            }
        }

        return $out;
    }

    /** @return list<int> participant ids at rank 1 */
    private function firsts(int $bracket): array
    {
        $o = [];
        foreach ((new Tournament())->GetStandings(['BracketId' => $bracket])['Detail'] as $s) {
            if ((int) $s['Rank'] === 1 && !empty($s['Placed'])) {
                $o[] = (int) $s['ParticipantId'];
            }
        }
        sort($o);

        return $o;
    }

    private function openCount(int $bracket): int
    {
        return count(array_filter($this->matchList($bracket), fn ($m) => !$m['Result'] && !$m['Voided'] && $m['Participant1Id'] && $m['Participant2Id']));
    }

    // ── 2. Tiebreaker with withdrawn fighters ────────────────────────────────

    public function test_round_robin_tiebreaker_with_one_active_tied_fighter_wins_outright(): void
    {
        // Click path D2: F1>F4, F2>F3, F1>F3, F4>F2; F1 withdrawn (forfeit); F3>F4.
        [$b, $p] = $this->bracket('round-robin', 4);
        $this->win($this->between($b, $p[1], $p[4]), $p[1]);
        $this->win($this->between($b, $p[2], $p[3]), $p[2]);
        $this->win($this->between($b, $p[1], $p[3]), $p[1]);
        $this->win($this->between($b, $p[4], $p[2]), $p[4]);
        $this->setStatus($b, $p[1], 'withdrawn', 'forfeit');
        $this->win($this->between($b, $p[3], $p[4]), $p[3]);
        $this->assertSame('complete', $this->bracketStatus($b));
        $this->assertSame([min($p[1], $p[2]), max($p[1], $p[2])], $this->firsts($b), 'F1 and F2 tied');

        $r = $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b]);
        $this->assertSame('F2', $r['Detail']['Outright']);
        $this->assertStringContainsString('F2 wins first place outright', (string) $r['Detail']['Note']);
        $this->assertSame([], $this->unplayable($b), 'no match a withdrawn fighter would have to fight');
        $this->assertSame('complete', $this->bracketStatus($b), 'nothing left to fight');
        $this->assertSame([$p[2]], $this->firsts($b), 'F2 wins outright');
        // The automatic tiebreaker card does not make fought results demand a Reset it lacks.
        $reg = $this->between($b, $p[2], $p[3], 'winners');
        $this->assertStringNotContainsString('Reset the tiebreaker first', (string) $reg['ResetBlock']);
    }

    public function test_tiebreaker_pairs_only_active_fighters_and_a_later_withdrawal_forfeits(): void
    {
        [$b, $p] = $this->bracket('round-robin', 3);
        $this->win($this->between($b, $p[1], $p[2]), $p[1]);
        $this->win($this->between($b, $p[2], $p[3]), $p[2]);
        $this->win($this->between($b, $p[3], $p[1]), $p[3]);
        $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b]);
        $this->assertSame(3, $this->openCount($b));
        // F3 withdraws after the tiebreaker was drawn: their tiebreaker matches are forfeits.
        $this->setStatus($b, $p[3], 'withdrawn', 'forfeit');
        $this->assertSame([], $this->unplayable($b));
        $this->assertSame(1, $this->openCount($b), 'F1 v F2 is left to fight');
        // A regular result between active fighters can still be reset; it says it removes the tiebreaker.
        $reg = $this->between($b, $p[1], $p[2], 'winners');
        $this->assertSame('', (string) $reg['ResetBlock']);
        $this->assertStringContainsString('tiebreaker', (string) $reg['ResetAlso']);
        $this->win($this->between($b, $p[1], $p[2], 'tiebreaker'), $p[2]);
        $this->assertSame('complete', $this->bracketStatus($b));
        $this->assertSame([$p[2]], $this->firsts($b));
    }

    public function test_tied_swiss_finish_offers_the_choice_and_the_tiebreaker_skips_the_withdrawn(): void
    {
        [$b, $p] = $this->bracket('swiss', 2, ['Rings' => 2]);
        $r1 = array_values(array_filter($this->matchList($b), fn ($m) => (int) $m['Round'] === 1 && $m['Participant1Id'] && $m['Participant2Id']))[0];
        $this->win($r1, $p[1]);
        $r2 = array_values(array_filter($this->matchList($b), fn ($m) => (int) $m['Round'] === 2 && $m['Participant1Id'] && $m['Participant2Id']))[0];
        $this->win($r2, $p[2]);
        $this->assertSame('complete', $this->bracketStatus($b));
        $this->assertCount(2, $this->firsts($b), 'tied on every Swiss tiebreak');

        $this->ok('ReopenBracket', ['BracketId' => $b]);
        $this->setStatus($b, $p[2], 'withdrawn');
        // Finish on the tied bracket: the choice, not a silent finalize (D3).
        $fin = $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->assertSame('complete', $this->bracketStatus($b));
        $this->assertSame(['F1', 'F2'], $fin['Detail']['Tied']);
        $tb = $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b]);
        $this->assertSame('F1', $tb['Detail']['Outright']);
        $this->assertSame([], $this->unplayable($b));
        $this->assertSame([$p[1]], $this->firsts($b));
        $this->assertSame('complete', $this->bracketStatus($b));
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->assertSame('finalized', $this->bracketStatus($b));
    }

    public function test_an_older_unplayable_tiebreaker_is_settled_when_a_result_is_tapped(): void
    {
        [$b, $p] = $this->bracket('round-robin', 3);
        $this->win($this->between($b, $p[1], $p[2]), $p[1]);
        $this->win($this->between($b, $p[2], $p[3]), $p[2]);
        $this->win($this->between($b, $p[3], $p[1]), $p[3]);
        $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b]);
        // State left by the old code: a withdrawn fighter's tiebreaker match still open.
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "participant SET status = 'withdrawn', withdraw_mode = 'forfeit' WHERE participant_id = " . $p[3]);
        $this->assertNotSame([], $this->unplayable($b));
        $m = $this->between($b, $p[1], $p[3], 'tiebreaker');
        $r = $this->win($m, $p[3]);
        $this->assertStringContainsString('F1 wins this match automatically', (string) $r['Detail']['Settled']);
        $this->assertSame([], $this->unplayable($b));
        $this->assertSame(1, $this->openCount($b), 'F1 v F2 tiebreaker left');
    }

    // ── 4. Finish ─────────────────────────────────────────────────────────────

    public function test_finish_on_a_reopened_tied_round_robin_keeps_the_choice(): void
    {
        [$b, $p] = $this->bracket('round-robin', 3);
        $this->win($this->between($b, $p[1], $p[2]), $p[1]);
        $this->win($this->between($b, $p[2], $p[3]), $p[2]);
        $this->win($this->between($b, $p[3], $p[1]), $p[3]);
        $this->ok('ReopenBracket', ['BracketId' => $b]);
        $fin = $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->assertSame('complete', $this->bracketStatus($b), 'not finalized behind the organizer');
        $this->assertCount(3, $fin['Detail']['Tied']);
        $this->ok('DeclineRoundRobinTiebreaker', ['BracketId' => $b]);
        $this->assertSame('finalized', $this->bracketStatus($b));

        // No tie: Finish finalizes as before.
        [$c, $q] = $this->bracket('round-robin', 2);
        $this->win($this->between($c, $q[1], $q[2]), $q[1]);
        $this->ok('ReopenBracket', ['BracketId' => $c]);
        $this->ok('CompleteBracket', ['BracketId' => $c]);
        $this->assertSame('finalized', $this->bracketStatus($c));
    }

    public function test_an_all_void_round_robin_can_be_finished_after_reopen(): void
    {
        [$b, $p] = $this->bracket('round-robin', 4);
        $this->setStatus($b, $p[1], 'withdrawn', 'annul');
        $this->setStatus($b, $p[2], 'withdrawn', 'annul');
        $this->setStatus($b, $p[3], 'withdrawn', 'annul');
        $this->assertSame('complete', $this->bracketStatus($b));
        $this->ok('ReopenBracket', ['BracketId' => $b]);
        $this->assertSame(0, $this->openCount($b));
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->assertSame('finalized', $this->bracketStatus($b));
    }

    // ── 5. Refusals name what to act on ──────────────────────────────────────

    public function test_refused_reactivation_names_the_match_to_reset(): void
    {
        [$b, $p] = $this->bracket('single', 4);
        $this->setStatus($b, $p[4], 'withdrawn');           // F1 wins F1 v F4 by walkover
        $semi2 = array_values(array_filter($this->matchList($b), fn ($m) => (int) $m['Round'] === 1 && !$m['Result']))[0];
        $this->win($semi2, (int) $semi2['Participant1Id']);
        $final = array_values(array_filter($this->matchList($b), fn ($m) => (int) $m['Round'] === 2 && $m['BracketSide'] === 'winners'))[0];
        $this->win($final, $p[1]);
        $this->ok('ReopenBracket', ['BracketId' => $b]);
        $r = $this->refused('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[4], 'Status' => 'active', 'Mode' => '']);
        $msg = (string) $r['Detail'];
        $this->assertStringContainsString('F1 v F2', $msg, $msg);
        $this->assertStringContainsString('F4', $msg);
    }

    // ── 6. Ironman retries ───────────────────────────────────────────────────

    public function test_ironman_tap_after_undo_and_rerecord_is_refused_and_an_undone_retry_says_so(): void
    {
        [$b, $p] = $this->bracket('ironman', 3);
        $a = $this->ok('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[1], 'RingNumber' => 1, 'LastFightNum' => 0, 'LastFightId' => 0, 'ActionId' => 'r3-a1'])['Detail'];
        $n1 = (int) $a['FightNum'];
        $id1 = (int) $a['FightId'];
        $this->assertGreaterThan(0, $id1);
        // Device B (offline) saw fight #n1 (id1). A undoes it and records again: same number.
        $this->ok('UndoIronmanFight', ['BracketId' => $b, 'RingNumber' => 1, 'FightNum' => $n1]);
        $again = $this->ok('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[2], 'RingNumber' => 1, 'LastFightNum' => 0, 'LastFightId' => 0, 'ActionId' => 'r3-a2'])['Detail'];
        $this->assertSame($n1, (int) $again['FightNum'], 'the fight number repeats');
        $stale = $this->refused('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[3], 'RingNumber' => 1, 'LastFightNum' => $n1, 'LastFightId' => $id1, 'ActionId' => 'r3-b1'], 'Another scorer');
        $this->assertTrue(!empty($stale['Stale']));

        // A's reply to r3-a2 was lost; meanwhile it was undone; A retries the same ActionId.
        $this->ok('UndoIronmanFight', ['BracketId' => $b, 'RingNumber' => 1]);
        $retry = $this->refused('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[2], 'RingNumber' => 1, 'LastFightNum' => 0, 'LastFightId' => 0, 'ActionId' => 'r3-a2'], 'undone');
        $this->assertTrue(!empty($retry['Stale']));
        $this->assertCount(0, $this->matchList($b), 'nothing recorded again');
    }

    // ── 7. Points messages ───────────────────────────────────────────────────

    public function test_points_three_decimals_and_over_the_limit_get_a_message(): void
    {
        [$b, $p] = $this->bracket('points', 2, ['PointRounds' => 1, 'PointMode' => 'open', 'PointScale' => '']);
        $sc = fn ($pts) => $this->call('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $p[1], 'Round' => 1, 'Points' => $pts, 'Previous' => '']);
        $this->assertStringContainsString('2 decimal places', (string) $sc('1.234')['Detail']);
        $this->assertStringContainsString('999.99', (string) $sc('1000')['Detail']);
    }
}
