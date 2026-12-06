<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Format rules beyond elimination:
 *  - Swiss: seeded round 1 halves, score-group pairing, byes, rounds 10+, redraw after a
 *    correction, Buchholz / Sonneborn-Berger / head-to-head / fought wins, tie for first;
 *  - round robin: corrections, joint winners, tiebreaker lifecycle;
 *  - pools to bracket: finished pool, active placed fighters only;
 *  - ironman: undo, duplicate retries, shared clock (pause never finalizes), guards;
 *  - points: who is placed, decimal comma, DQ lock, rounds.
 */
final class TournamentFormatsTest extends TestCase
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
        $this->assertNotSame(0, (int) $r['Status'], $method . ' should be refused');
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

    /** @return list<array<string, mixed>> two-sided rows of one round */
    private function roundRows(int $bracket, int $round, string $side = 'winners'): array
    {
        return array_values(array_filter($this->matchList($bracket), fn ($m) => (int) $m['Round'] === $round
            && $m['BracketSide'] === $side && !$m['Voided'] && $m['Participant1Id'] && $m['Participant2Id']));
    }

    private function pairOf(array $m): array
    {
        $x = [(int) $m['Participant1Id'], (int) $m['Participant2Id']];
        sort($x);

        return $x;
    }

    private function findPair(int $bracket, int $round, int $a, int $b): ?array
    {
        $want = [min($a, $b), max($a, $b)];
        foreach ($this->roundRows($bracket, $round) as $m) {
            if ($this->pairOf($m) === $want) {
                return $m;
            }
        }

        return null;
    }

    private function post(array $m, string $result): array
    {
        return $this->call('PostMatchResult', [
            'MatchId' => $m['MatchId'], 'Result' => $result,
            'Participant1Id' => $m['Participant1Id'], 'Participant2Id' => $m['Participant2Id'],
        ]);
    }

    private function win(array $m, int $winner): void
    {
        $r = $this->post($m, ((int) $m['Participant1Id'] === $winner) ? '1-wins' : '2-wins');
        $this->assertSame(0, (int) $r['Status'], json_encode($r));
    }

    /** Plays every open two-sided match, the lower participant id winning. */
    private function playOut(int $bracket): void
    {
        for ($guard = 0; $guard < 500; $guard++) {
            $next = null;
            foreach ($this->matchList($bracket) as $m) {
                if (!$m['Result'] && !$m['Voided'] && $m['Participant1Id'] && $m['Participant2Id']) {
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

    /** @return array<int, array<string, mixed>> participant id => standings row */
    private function standings(int $bracket): array
    {
        $out = [];
        foreach ($this->lib()->GetStandings(['BracketId' => $bracket])['Detail'] as $row) {
            $out[(int) $row['ParticipantId']] = $row;
        }

        return $out;
    }

    // ── Swiss ───────────────────────────────────────────────────────────────

    public function test_swiss_seeded_round_one_pairs_top_half_against_bottom_half(): void
    {
        [$b, $p] = $this->bracket('swiss', 8, ['Rings' => 3]);
        $pairs = array_map(fn ($m) => $this->pairOf($m), $this->roundRows($b, 1));
        sort($pairs);
        $this->assertSame([[$p[1], $p[5]], [$p[2], $p[6]], [$p[3], $p[7]], [$p[4], $p[8]]], $pairs);

        [$b5, $q] = $this->bracket('swiss', 5, ['Rings' => 3]);
        $pairs = array_map(fn ($m) => $this->pairOf($m), $this->roundRows($b5, 1));
        sort($pairs);
        $this->assertSame([[$q[1], $q[3]], [$q[2], $q[4]]], $pairs);
        $byes = array_values(array_filter($this->matchList($b5), fn ($m) => (int) $m['Round'] === 1 && !$m['Participant2Id']));
        $this->assertSame($q[5], (int) $byes[0]['Participant1Id'], 'the lowest seed takes the round 1 bye');
    }

    public function test_swiss_ten_rounds_are_all_paired_and_byes_are_never_repeated_early(): void
    {
        [$b, $p] = $this->bracket('swiss', 11, ['Rings' => 10]);
        $this->playOut($b);
        $this->assertSame('complete', $this->bracketStatus($b));
        $this->assertCount(5, $this->roundRows($b, 10), 'round 10 is paired');
        $byes = [];
        foreach ($this->matchList($b) as $m) {
            if ($m['Participant1Id'] && !$m['Participant2Id'] && !$m['Voided']) {
                $this->assertSame('1-wins', (string) $m['Result']);
                $byes[] = (int) $m['Participant1Id'];
            }
        }
        $this->assertCount(10, $byes);
        $this->assertCount(10, array_unique($byes), 'nobody gets a second bye while someone has none');
    }

    public function test_swiss_later_rounds_pair_score_groups_without_rematches(): void
    {
        [$b, $p] = $this->bracket('swiss', 8, ['Rings' => 3]);
        $this->playOut($b); // lower id wins: F1..F4 win round 1
        $r2 = array_map(fn ($m) => $this->pairOf($m), $this->roundRows($b, 2));
        sort($r2);
        // Winners meet winners, top half v bottom half inside the group (Dutch order).
        $this->assertSame([[$p[1], $p[3]], [$p[2], $p[4]], [$p[5], $p[7]], [$p[6], $p[8]]], $r2);
        $met = [];
        foreach ($this->matchList($b) as $m) {
            if ($m['Participant1Id'] && $m['Participant2Id']) {
                $k = implode('-', $this->pairOf($m));
                $this->assertArrayNotHasKey($k, $met, 'no rematch in 3 rounds of 8');
                $met[$k] = true;
                $this->assertSame(0, (int) $m['Rematch']);
            }
        }
    }

    public function test_swiss_correction_redraws_unfought_later_rounds(): void
    {
        [$b, $p] = $this->bracket('swiss', 4, ['Rings' => 3]);
        $this->win($this->findPair($b, 1, $p[1], $p[3]), $p[1]);
        $this->win($this->findPair($b, 1, $p[2], $p[4]), $p[2]);
        $this->assertNotNull($this->findPair($b, 2, $p[1], $p[2]), 'the two winners meet');

        $reset = $this->ok('ResetMatch', ['MatchId' => $this->findPair($b, 1, $p[1], $p[3])['MatchId']]);
        $this->assertSame([2], $reset['Detail']['RedrawnRounds']);
        $this->assertCount(0, $this->roundRows($b, 2), 'round 2 waits for the corrected result');
        $this->win($this->findPair($b, 1, $p[1], $p[3]), $p[3]);
        $this->assertNotNull($this->findPair($b, 2, $p[2], $p[3]), 'the new winners meet');

        $this->win($this->findPair($b, 2, $p[2], $p[3]), $p[2]);
        $refused = $this->refused('ResetMatch', ['MatchId' => $this->findPair($b, 1, $p[1], $p[3])['MatchId']], 'Round 2 already has results');
        $this->assertNotSame(0, (int) $refused['Status']);
    }

    public function test_swiss_reactivation_redraws_the_unfought_next_round(): void
    {
        [$b, $p] = $this->bracket('swiss', 4, ['Rings' => 3]);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[1], 'Status' => 'withdrawn', 'Mode' => '']);
        $this->win($this->findPair($b, 1, $p[2], $p[4]), $p[2]);
        $this->assertNotEmpty($this->roundRows($b, 2), 'round 2 paired without the withdrawn fighter');
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[1], 'Status' => 'active', 'Mode' => '']);
        $this->assertCount(0, $this->roundRows($b, 2), 'round 2 goes back to awaiting pairing');
        $this->win($this->findPair($b, 1, $p[1], $p[3]), $p[1]);
        $in = [];
        foreach ($this->roundRows($b, 2) as $m) {
            $in = array_merge($in, $this->pairOf($m));
        }
        sort($in);
        $this->assertSame([$p[1], $p[2], $p[3], $p[4]], $in, 'the returning fighter is paired in round 2');
        $this->assertSame('active', $this->bracketStatus($b));
    }

    public function test_swiss_standings_carry_buchholz_and_sonneborn_berger(): void
    {
        [$b, $p] = $this->bracket('swiss', 4, ['Rings' => 2]);
        $this->win($this->findPair($b, 1, $p[1], $p[3]), $p[1]);
        $this->win($this->findPair($b, 1, $p[2], $p[4]), $p[2]);
        $this->win($this->findPair($b, 2, $p[1], $p[2]), $p[1]);
        $this->win($this->findPair($b, 2, $p[3], $p[4]), $p[4]);
        $this->assertSame('complete', $this->bracketStatus($b));
        $s = $this->standings($b);
        $this->assertSame(6, $s[$p[1]]['Points']);
        $this->assertSame(9, $s[$p[2]]['Buchholz']);
        $this->assertSame(3, $s[$p[4]]['Buchholz']);
        $this->assertEquals(3, $s[$p[2]]['SonnebornBerger']);
        $this->assertSame(1, $s[$p[2]]['FoughtWins']);
        $ranks = array_map(fn ($r) => $r['Rank'], [$s[$p[1]], $s[$p[2]], $s[$p[4]], $s[$p[3]]]);
        $this->assertSame([1, 2, 3, 4], $ranks, 'F2 and F4 are level on points; Buchholz splits them');
    }

    public function test_swiss_tie_for_first_offers_joint_winners_and_a_working_tiebreaker(): void
    {
        [$b, $p] = $this->bracket('swiss', 2, ['Rings' => 1]);
        $this->assertSame(0, (int) $this->post($this->roundRows($b, 1)[0], 'tie')['Status']);
        $this->assertSame('complete', $this->bracketStatus($b));
        $s = $this->standings($b);
        $this->assertSame(1, $s[$p[1]]['Rank']);
        $this->assertSame(1, $s[$p[2]]['Rank'], 'still level after every tiebreak: shared place');
        $this->ok('DeclineRoundRobinTiebreaker', ['BracketId' => $b]);
        $this->assertSame('finalized', $this->bracketStatus($b));

        [$b2, $q] = $this->bracket('swiss', 2, ['Rings' => 1]);
        $this->post($this->roundRows($b2, 1)[0], 'tie');
        $tb = $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b2]);
        $this->assertSame(1, $tb['Detail']['MatchesCreated']);
        $this->assertSame('active', $this->bracketStatus($b2));
        $this->win($this->roundRows($b2, 2, 'tiebreaker')[0], $q[2]);
        $this->assertSame('complete', $this->bracketStatus($b2));
        $s = $this->standings($b2);
        $this->assertSame(1, $s[$q[2]]['Rank']);
        $this->assertSame(2, $s[$q[1]]['Rank']);
        $this->assertSame(1, $s[$q[2]]['Ties'], 'the tiebreaker does not change the record');
        $this->refused('DeclineRoundRobinTiebreaker', ['BracketId' => $b2], 'Nobody is tied');
    }

    // ── Round robin ─────────────────────────────────────────────────────────

    public function test_round_robin_any_result_can_be_corrected(): void
    {
        [$b, $p] = $this->bracket('round-robin', 4);
        $this->playOut($b);
        $this->assertSame('complete', $this->bracketStatus($b));
        $first = $this->roundRows($b, 1)[0];
        $this->ok('ResetMatch', ['MatchId' => $first['MatchId']]);
        $this->assertSame('active', $this->bracketStatus($b));
        $loser = max((int) $first['Participant1Id'], (int) $first['Participant2Id']);
        $this->win($this->roundRows($b, 1)[0], $loser);
        $this->assertSame('complete', $this->bracketStatus($b));
    }

    private function cycle(): array
    {
        [$b, $p] = $this->bracket('round-robin', 3);
        $beats = [$p[1] => $p[2], $p[2] => $p[3], $p[3] => $p[1]];
        foreach ($this->matchList($b) as $m) {
            if ($m['Participant1Id'] && $m['Participant2Id']) {
                $a = (int) $m['Participant1Id'];
                $this->win($m, ($beats[$a] ?? 0) === (int) $m['Participant2Id'] ? $a : (int) $m['Participant2Id']);
            }
        }

        return [$b, $p];
    }

    public function test_round_robin_tiebreaker_lifecycle(): void
    {
        [$b, $p] = $this->cycle();
        $this->assertSame('complete', $this->bracketStatus($b));
        $this->ok('DeclineRoundRobinTiebreaker', ['BracketId' => $b]);
        $this->assertSame(1, (int) $this->fixture->value('bracket', 'tiebreaker_declined', 'bracket_id = ' . $b));
        $any = $this->roundRows($b, 1)[0];
        $this->ok('ResetMatch', ['MatchId' => $any['MatchId']]);
        $this->assertSame(0, (int) $this->fixture->value('bracket', 'tiebreaker_declined', 'bracket_id = ' . $b), 'a correction reopens the tie question');
        $this->win($this->roundRows($b, 1)[0], (int) $any[$any['Result'] === '1-wins' ? 'Participant1Id' : 'Participant2Id']);
        $this->assertSame('complete', $this->bracketStatus($b));

        // Tiebreaker created, then a regular result corrected: the pending tiebreaker goes.
        $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b]);
        $tbRound = (int) $this->fixture->pdo()->query('SELECT MAX(round + 0) FROM ' . DB_PREFIX . "match WHERE bracket_id = $b AND bracket_side = 'tiebreaker'")->fetchColumn();
        $this->assertCount(3, $this->roundRows($b, $tbRound, 'tiebreaker'));
        $this->ok('ResetMatch', ['MatchId' => $this->roundRows($b, 1)[0]['MatchId']]);
        $this->assertCount(0, $this->roundRows($b, $tbRound, 'tiebreaker'), 'the unfought tiebreaker is removed');

        // Played tiebreaker: orders the tied, never changes the record.
        $this->playOut($b);
        if ($this->call('CreateRoundRobinTiebreaker', ['BracketId' => $b])['Status'] === 0) {
            $this->playOut($b);
        }
        foreach ($this->standings($b) as $row) {
            $this->assertSame(2, $row['Wins'] + $row['Losses'], 'tiebreaker matches stay out of W/L');
        }
    }

    public function test_round_robin_decline_needs_a_finished_tied_bracket(): void
    {
        [$b, $p] = $this->bracket('round-robin', 3);
        $this->refused('DeclineRoundRobinTiebreaker', ['BracketId' => $b], 'Finish every match');
        $this->refused('CreateRoundRobinTiebreaker', ['BracketId' => $b], 'Finish every match');
        $this->playOut($b); // F1 beats everyone: no tie
        $this->refused('DeclineRoundRobinTiebreaker', ['BracketId' => $b], 'Nobody is tied');
        $this->refused('CreateRoundRobinTiebreaker', ['BracketId' => $b], 'No first-place tie');
    }

    // ── Pools to bracket ────────────────────────────────────────────────────

    public function test_pools_to_bracket_needs_a_finished_pool_and_promotes_active_fighters_only(): void
    {
        [$b, $p] = $this->bracket('ironman', 5);
        foreach ([1, 1, 2, 3, 4, 5, 5] as $w) {
            $this->ok('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[$w], 'RingNumber' => 1]);
        }
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[5], 'Status' => 'disqualified', 'Mode' => '']);
        $this->refused('PoolsToBracket', ['BracketId' => $b, 'Method' => 'single', 'TopX' => 5, 'SeedMethod' => 'standing'], 'Finish the pool');
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $r = $this->ok('PoolsToBracket', ['BracketId' => $b, 'Method' => 'single', 'TopX' => 5, 'SeedMethod' => 'standing']);
        $new = (int) $r['Detail'];
        $this->assertSame([$p[5]], array_column($r['LeftOut'], 'ParticipantId'));
        $rows = $this->lib()->GetParticipants(['BracketId' => $new, 'TournamentId' => $this->tournament])['Detail'];
        $this->assertCount(4, $rows);
        foreach ($rows as $row) {
            $this->assertSame('active', (string) $row['Status']);
            $this->assertNotSame('F5', (string) $row['Alias']);
        }
    }

    // ── Ironman ─────────────────────────────────────────────────────────────

    public function test_ironman_undo_takes_back_the_latest_fight_of_one_ring(): void
    {
        [$b, $p] = $this->bracket('ironman', 4, ['Rings' => 2]);
        $this->ok('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[1], 'RingNumber' => 1]);
        $this->ok('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[1], 'RingNumber' => 1]);
        $last = $this->ok('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[2], 'RingNumber' => 1])['Detail'];
        $this->ok('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[3], 'RingNumber' => 2]);

        $stale = $this->refused('UndoIronmanFight', ['BracketId' => $b, 'RingNumber' => 1, 'FightNum' => 1]);
        $this->assertTrue(!empty($stale['Stale']));
        $u = $this->ok('UndoIronmanFight', ['BracketId' => $b, 'RingNumber' => 1, 'FightNum' => $last['FightNum'], 'ActionId' => 'undo-1'])['Detail'];
        $this->assertSame($p[2], $u['WinnerId']);
        $this->assertSame($p[1], $u['KingId'], 'the previous holder holds the ring again');
        $again = $this->ok('UndoIronmanFight', ['BracketId' => $b, 'RingNumber' => 1, 'ActionId' => 'undo-1'])['Detail'];
        $this->assertSame(1, $again['Duplicate'], 'a retried undo takes back nothing more');
        $s = $this->standings($b);
        $this->assertSame(2, $s[$p[1]]['Wins']);
        $this->assertSame(2, $s[$p[1]]['CurrentStreak'], 'streak replayed');
        $this->assertSame(0, $s[$p[2]]['Wins']);
        $this->assertSame(1, $s[$p[3]]['Wins'], 'ring 2 untouched');
    }

    public function test_ironman_retry_with_the_same_action_id_records_one_fight(): void
    {
        [$b, $p] = $this->bracket('ironman', 3);
        $a = $this->ok('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[1], 'RingNumber' => 1, 'ActionId' => 'fight-x'])['Detail'];
        $r = $this->ok('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[1], 'RingNumber' => 1, 'ActionId' => 'fight-x'])['Detail'];
        $this->assertSame(1, $r['Duplicate']);
        $this->assertSame($a['FightNum'], $r['FightNum']);
        $this->assertSame(1, $this->standings($b)[$p[1]]['Wins']);
    }

    public function test_ironman_guards_rings_self_loss_and_other_ring_holder(): void
    {
        $this->refused('AddBracket', ['Style' => 'Single Sword', 'StyleNote' => '', 'Method' => 'ironman', 'Rings' => 12,
            'Participants' => 'individual', 'Seeding' => 'manual', 'DurationMinutes' => 0, 'BestOf' => 1], 'at most 8 rings');
        [$b, $p] = $this->bracket('ironman', 3, ['Rings' => 2]);
        // No loser is recorded in an ironman: a LoserId from an older screen is ignored.
        $this->ok('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[1], 'LoserId' => $p[1], 'RingNumber' => 1]);
        $this->ok('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[1], 'RingNumber' => 1]);
        $this->refused('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[1], 'RingNumber' => 2], 'holding ring 1');
    }

    public function test_ironman_clock_is_shared_and_a_pause_never_finalizes(): void
    {
        [$b, $p] = $this->bracket('ironman', 3, ['DurationMinutes' => 1]);
        $timer = fn () => array_values(array_filter($this->lib()->GetBrackets(['TournamentId' => $this->tournament])['Detail'], fn ($x) => (int) $x['BracketId'] === $b))[0]['Timer'];
        $this->assertSame('idle', $timer()['State']);
        $this->assertSame(60, $timer()['DurationSeconds']);

        $this->ok('IronmanTimer', ['BracketId' => $b, 'Op' => 'start']);
        $this->assertSame('running', $timer()['State'], 'every device reads the same clock');
        $this->ok('IronmanTimer', ['BracketId' => $b, 'Op' => 'start']); // a second device: no change
        $this->ok('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[1], 'RingNumber' => 1]);
        $this->ok('IronmanTimer', ['BracketId' => $b, 'Op' => 'pause']);
        $this->refused('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[2], 'RingNumber' => 1], 'paused');

        // Long after the time limit, a paused clock has still not run out.
        $pdo = $this->fixture->pdo();
        $pdo->exec("UPDATE " . DB_PREFIX . "tournament_event SET payload = JSON_SET(payload, '$.elapsed', 30) WHERE bracket_id = $b AND type = 'ironman_timer'");
        $this->refused('IronmanTimer', ['BracketId' => $b, 'Op' => 'expire'], 'paused');
        $this->assertSame('active', $this->bracketStatus($b));
        $this->assertSame(30, $timer()['RemainingSeconds']);

        $this->ok('IronmanTimer', ['BracketId' => $b, 'Op' => 'resume']);
        $this->refused('IronmanTimer', ['BracketId' => $b, 'Op' => 'expire'], 'not up');
        $this->ok('IronmanTimer', ['BracketId' => $b, 'Op' => 'addtime', 'Seconds' => 60]);
        $this->assertSame(120, $timer()['DurationSeconds']);

        // Time runs out while running: any device's expire finalizes, once.
        $pdo->exec("UPDATE " . DB_PREFIX . "tournament_event SET payload = JSON_SET(payload, '$.since', " . (time() - 500) . ") WHERE bracket_id = $b AND type = 'ironman_timer' AND JSON_VALUE(payload, '$.state') = 'running'");
        $this->assertTrue($timer()['Expired']);
        $e = $this->ok('IronmanTimer', ['BracketId' => $b, 'Op' => 'expire'])['Detail'];
        $this->assertTrue($e['Finalized']);
        $this->assertSame('finalized', $this->bracketStatus($b));
        $this->ok('IronmanTimer', ['BracketId' => $b, 'Op' => 'expire']);
        $this->refused('IronmanTimer', ['BracketId' => $b, 'Op' => 'addtime', 'Seconds' => 60], 'Reopen');
        $this->refused('ClearBracketMatches', ['BracketId' => $b], 'finalized');
    }

    public function test_ironman_without_time_limit_finishes(): void
    {
        [$b, $p] = $this->bracket('ironman', 3);
        $this->ok('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[2], 'RingNumber' => 1]);
        $this->refused('IronmanTimer', ['BracketId' => $b, 'Op' => 'start'], 'no time limit');
        $this->assertTrue($this->ok('IronmanTimer', ['BracketId' => $b, 'Op' => 'end'])['Detail']['Finalized']);
        $this->assertSame('finalized', $this->bracketStatus($b));
        $s = $this->standings($b);
        $this->assertTrue($s[$p[1]]['Placed'], 'a winless fighter still places (owner rule)');
        $this->assertSame(0, $s[$p[2]]['Byes']);
    }

    // ── Points ──────────────────────────────────────────────────────────────

    /** @return array{0: int, 1: array<int, int>} */
    private function pointsBracket(int $n, int $rounds = 1): array
    {
        return $this->bracket('points', $n, ['PointRounds' => $rounds, 'PointMode' => 'open', 'PointScale' => '']);
    }

    private function score(int $b, int $pid, int $round, $points): array
    {
        return $this->call('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $pid, 'Round' => $round, 'Points' => $points]);
    }

    public function test_points_placement_dq_unscored_and_withdrawn(): void
    {
        [$b, $p] = $this->pointsBracket(5);
        $this->assertSame(0, (int) $this->score($b, $p[1], 1, '10')['Status']);
        $this->assertSame(0, (int) $this->score($b, $p[2], 1, '5')['Status']);
        $this->assertSame(0, (int) $this->score($b, $p[3], 1, '100')['Status']);
        $this->assertSame(0, (int) $this->score($b, $p[5], 1, '7,5')['Status'], 'a decimal comma is a point');
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[3], 'Status' => 'disqualified', 'Mode' => '']);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[5], 'Status' => 'withdrawn', 'Mode' => '']);
        $this->refused('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $p[3], 'Round' => 1, 'Points' => '1'], 'disqualified');

        $ps = [];
        foreach ($this->lib()->GetPointStandings(['BracketId' => $b])['Detail'] as $row) {
            $ps[(int) $row['ParticipantId']] = $row;
        }
        $this->assertSame('7.50', $ps[$p[5]]['Total']);
        $this->assertSame(1, $ps[$p[1]]['Place']);
        $this->assertSame(2, $ps[$p[5]]['Place'], 'a withdrawal keeps the score placement');
        $this->assertSame(3, $ps[$p[2]]['Place']);
        $this->assertNull($ps[$p[3]]['Place'], 'disqualified: unplaced');
        $this->assertNull($ps[$p[4]]['Place'], 'never scored: unplaced');
        $s = $this->standings($b);
        $this->assertFalse($s[$p[3]]['Placed']);
        $this->assertFalse($s[$p[4]]['Placed']);
        $this->assertTrue($s[$p[5]]['Placed']);
        $this->assertSame(2, $s[$p[5]]['Rank']);
    }

    public function test_points_rounds_and_scoring_locks(): void
    {
        [$b, $p] = $this->pointsBracket(2, 3);
        $this->score($b, $p[1], 1, '4');
        $r = $this->ok('RemovePointsRound', ['BracketId' => $b])['Detail'];
        $this->assertSame(2, $r['PointRounds']);
        $this->score($b, $p[2], 2, '.5');
        $this->refused('RemovePointsRound', ['BracketId' => $b], 'Round 2 has scores');
        $base = ['BracketId' => $b, 'Style' => 'Single Sword', 'Method' => 'points'];
        $this->refused('UpdateBracket', $base + ['PointRounds' => 1, 'PointMode' => 'open'], 'Round 2 has scores');
        $this->refused('UpdateBracket', $base + ['PointRounds' => 2, 'PointMode' => 'fixed', 'PointScale' => '1,2,3'], 'locked');
        $this->ok('UpdateBracket', $base + ['StyleNote' => 'Archery']);
        $this->assertSame(2, (int) $this->fixture->value('bracket', 'point_rounds', 'bracket_id = ' . $b));
        $this->assertSame('0.50', $this->lib()->GetPointStandings(['BracketId' => $b])['Detail'][1]['Total']);
    }
}
