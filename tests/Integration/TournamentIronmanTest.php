<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Ironman (readiness assessment 2026-12-05):
 *  IM1    "Change winner" fixes a past fight in its place in the log, so the streaks replay in
 *         the order the fights happened (Undo + re-tap appended it at the end: wrong champion);
 *  IM-F6  turning the time limit off and on again never revives an old clock run.
 * Owner rules (Task 2c): a current streak ends when another fighter beats the holder in that
 * ring, and on withdrawal; the best streak is never reduced. No losses are recorded, counted
 * or ranked: standings are total wins, then best streak, and fighters still level share the
 * place. A withdrawn holder leaves the ring; set back to Active they join the line again and
 * do not get the ring back.
 */
final class TournamentIronmanTest extends TestCase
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

    /** @return array{0: int, 1: array<string, int>} bracket, alias => participant id */
    private function ironman(array $aliases, array $extra = []): array
    {
        $b = (int) $this->ok('AddBracket', $extra + [
            'Style' => 'Single Sword', 'StyleNote' => '', 'Method' => 'ironman', 'Rings' => 1,
            'Participants' => 'individual', 'Seeding' => 'manual', 'DurationMinutes' => 0, 'BestOf' => 1,
        ])['Detail'];
        $p = [];
        foreach ($aliases as $a) {
            $p[$a] = (int) $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => $a, 'MundaneId' => 0])['Detail']['ParticipantId'];
        }
        $this->ok('ReorderSeeds', ['BracketId' => $b, 'Order' => array_values($p)]);
        $this->ok('GenerateMatches', ['BracketId' => $b]);

        return [$b, $p];
    }

    /** @return list<array<string, mixed>> recorded fights, in order */
    private function fights(int $b): array
    {
        $m = array_values(array_filter((new Tournament())->GetMatches(['BracketId' => $b])['Detail'], fn ($x) => (string) $x['Result'] !== ''));
        usort($m, fn ($x, $y) => [(int) $x['Order'], (int) $x['MatchId']] <=> [(int) $y['Order'], (int) $y['MatchId']]);

        return $m;
    }

    /** A win as the screen sends it: with the ring's latest fight as the scorer saw it. */
    private function win(int $b, int $ring, int $winner, array $extra = []): array
    {
        $last = [0, 0];
        foreach ($this->fights($b) as $m) {
            if ((int) $m['RingNumber'] === $ring) {
                $last = [(int) $m['Order'], (int) $m['MatchId']];
            }
        }

        return $this->call('RecordIronmanWin', $extra + ['BracketId' => $b, 'WinnerId' => $winner, 'RingNumber' => $ring,
            'LastFightNum' => $last[0], 'LastFightId' => $last[1]]);
    }

    private function mustWin(int $b, int $ring, int $winner, array $extra = []): array
    {
        $r = $this->win($b, $ring, $winner, $extra);
        $this->assertSame(0, (int) $r['Status'], 'win: ' . json_encode($r));

        return $r['Detail'];
    }

    /** @return array<int, array<string, mixed>> participant id => standings row */
    private function standings(int $b): array
    {
        $out = [];
        foreach ((new Tournament())->GetStandings(['BracketId' => $b])['Detail'] as $row) {
            $out[(int) $row['ParticipantId']] = $row;
        }

        return $out;
    }

    /** @return array<string, string> alias => "rank/wins/best/current" */
    private function table(int $b, array $p): array
    {
        $s = $this->standings($b);
        $out = [];
        foreach ($p as $alias => $pid) {
            $r = $s[$pid];
            $out[$alias] = $r['Rank'] . '/' . $r['Wins'] . '/' . $r['MaxStreak'] . '/' . $r['CurrentStreak'];
        }

        return $out;
    }

    /** Stored (incremental) wins/streaks, as RecordIronmanWin keeps them. */
    private function stored(int $b): array
    {
        $out = [];
        $st = $this->fixture->pdo()->query('SELECT participant_id, im_wins, im_current_streak, im_max_streak FROM ' . DB_PREFIX . 'participant WHERE bracket_id = ' . $b);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['participant_id']] = [(int) $r['im_wins'], (int) $r['im_current_streak'], (int) $r['im_max_streak']];
        }
        ksort($out);

        return $out;
    }

    private function fightOrder(int $b, int $ring, int $nth): array
    {
        $onRing = array_values(array_filter($this->fights($b), fn ($m) => (int) $m['RingNumber'] === $ring));

        return $onRing[$nth - 1];
    }

    // ── IM1: change the winner of a past fight in place ─────────────────────

    /** The assessment's case (v_im2.php): ring 1 A, A, then C beats A but D is tapped; A wins on ring 2. */
    private function playIm1(bool $misTap): array
    {
        [$b, $p] = $this->ironman(['A', 'B', 'C', 'D', 'E'], ['Rings' => 2]);
        $this->mustWin($b, 1, $p['A']);
        $this->mustWin($b, 1, $p['A']);
        $this->mustWin($b, 1, $misTap ? $p['D'] : $p['C']);
        $this->mustWin($b, 2, $p['A']);
        if ($misTap) {
            $f = $this->fightOrder($b, 1, 3);
            $this->ok('CorrectIronmanFight', ['BracketId' => $b, 'MatchId' => (int) $f['MatchId'], 'WinnerId' => $p['C'], 'SeenWinnerId' => $p['D']]);
        }
        $this->mustWin($b, 2, $p['E']);
        $this->mustWin($b, 2, $p['E']);
        $this->mustWin($b, 2, $p['B']);
        $this->mustWin($b, 2, $p['E']);

        return [$b, $p];
    }

    public function testChangeWinnerKeepsTheFightInPlaceSoTheChampionIsRight(): void
    {
        [$bt, $pt] = $this->playIm1(false);
        [$bf, $pf] = $this->playIm1(true);
        $this->assertSame($this->table($bt, $pt), $this->table($bf, $pf), 'corrected log ranks exactly like the true one');
        $s = $this->standings($bf);
        $this->assertSame(1, (int) $s[$pf['E']]['Rank'], 'E is champion');
        $this->assertSame(2, (int) $s[$pf['A']]['MaxStreak'], 'A never had a streak of 3');
        // The corrected fight kept its number and place; the replayed stored stats agree.
        $orders = array_map(fn ($m) => (int) $m['Order'], $this->fights($bf));
        $this->assertSame(range(1, 8), $orders);
        $third = $this->fightOrder($bf, 1, 3);
        $this->assertSame($pf['C'], (int) $third['Participant1Id']);
        $this->assertSame(0, (int) $third['Participant2Id'], 'no loser is recorded');
        $this->assertSame(3, (int) $third['Order']);
        $stored = $this->stored($bf);
        foreach ($this->standings($bf) as $pid => $r) {
            $this->assertSame([(int) $r['Wins'], (int) $r['CurrentStreak'], (int) $r['MaxStreak']], $stored[$pid]);
        }
    }

    public function testChangeWinnerSwapsAMixedUpPairAndRefusesWhatCannotHaveHappened(): void
    {
        [$b, $p] = $this->ironman(['A', 'B', 'C', 'D'], ['Rings' => 2]);
        $this->mustWin($b, 1, $p['A']);
        $this->mustWin($b, 1, $p['B']);           // B takes ring 1 from A
        $this->mustWin($b, 2, $p['C']);
        $second = $this->fightOrder($b, 1, 2);

        // Stale screen: it showed a different winner for that fight.
        $st = $this->refused('CorrectIronmanFight', ['BracketId' => $b, 'MatchId' => (int) $second['MatchId'], 'WinnerId' => $p['A'], 'SeenWinnerId' => $p['D']]);
        $this->assertTrue(!empty($st['Stale']));
        // C winning ring 1's fight 2 would have C holding ring 1 while winning fight 3 on ring 2.
        $this->refused('CorrectIronmanFight', ['BracketId' => $b, 'MatchId' => (int) $second['MatchId'], 'WinnerId' => $p['C'], 'SeenWinnerId' => $p['B']], 'ring 1');
        // Self-correction to the same winner changes nothing.
        $this->refused('CorrectIronmanFight', ['BracketId' => $b, 'MatchId' => (int) $second['MatchId'], 'WinnerId' => $p['B'], 'SeenWinnerId' => $p['B']], 'already');

        // The scorer pressed the wrong one of the two: A actually kept the ring.
        $d = $this->ok('CorrectIronmanFight', ['BracketId' => $b, 'MatchId' => (int) $second['MatchId'], 'WinnerId' => $p['A'], 'SeenWinnerId' => $p['B'], 'ActionId' => 'fix-1'])['Detail'];
        $this->assertSame(2, (int) $d['FightNum']);
        $second = $this->fightOrder($b, 1, 2);
        $this->assertSame([$p['A'], 0], [(int) $second['Participant1Id'], (int) $second['Participant2Id']], 'A won it; no loser is recorded');
        $this->assertSame(2, (int) $this->standings($b)[$p['A']]['CurrentStreak']);
        // A retry of the same correction does nothing more.
        $again = $this->ok('CorrectIronmanFight', ['BracketId' => $b, 'MatchId' => (int) $second['MatchId'], 'WinnerId' => $p['A'], 'SeenWinnerId' => $p['B'], 'ActionId' => 'fix-1'])['Detail'];
        $this->assertSame(1, (int) $again['Duplicate']);

        // Finished: locked until reopened.
        $this->ok('IronmanTimer', ['BracketId' => $b, 'Op' => 'end']);
        $this->refused('CorrectIronmanFight', ['BracketId' => $b, 'MatchId' => (int) $second['MatchId'], 'WinnerId' => $p['B'], 'SeenWinnerId' => $p['A']], 'finalized');
    }

    public function testOnlyThoseWhoRunTheBracketCanChangeAWinner(): void
    {
        [$b, $p] = $this->ironman(['A', 'B', 'C']);
        $this->mustWin($b, 1, $p['A']);
        $f = $this->fightOrder($b, 1, 1);
        $player = $this->fixture->addPlayer($this->park, 'imfix');
        $tok = $this->fixture->addSession((int) $player['mundane_id']);
        $r = (new Tournament())->CorrectIronmanFight(['Token' => $tok, 'TournamentId' => $this->tournament, 'BracketId' => $b,
            'MatchId' => (int) $f['MatchId'], 'WinnerId' => $p['B']]);
        $this->assertNotSame(0, (int) $r['Status']);
        $this->assertSame($p['A'], (int) $this->fightOrder($b, 1, 1)['Participant1Id'], 'nothing changed');
    }

    // ── No losses: the beaten fighter is never recorded ──────────────────────

    public function testNoLoserIsRecordedWhateverTheScreenSends(): void
    {
        [$b, $p] = $this->ironman(['A', 'B', 'C']);
        $this->mustWin($b, 1, $p['A'], ['LoserId' => $p['B']]);   // an older screen naming a loser
        $this->mustWin($b, 1, $p['A']);                          // defence
        $this->mustWin($b, 1, $p['B'], ['LoserId' => $p['C']]);   // takeover
        $this->mustWin($b, 1, $p['C']);                          // takeover
        $losers = array_map(fn ($m) => (int) $m['Participant2Id'], $this->fights($b));
        $this->assertSame([0, 0, 0, 0], $losers);
        foreach ($this->standings($b) as $row) {
            $this->assertSame(0, (int) $row['Losses'], 'ironman has no losses');
        }
    }

    public function testIronmanWinsCountInReportsAndLossesNever(): void
    {
        $b = (int) $this->ok('AddBracket', ['Style' => 'Single Sword', 'StyleNote' => '', 'Method' => 'ironman', 'Rings' => 1,
            'Participants' => 'individual', 'Seeding' => 'manual', 'DurationMinutes' => 0, 'BestOf' => 1])['Detail'];
        $low  = $this->fixture->addPlayer($this->park, 'imlow')['mundane_id'];
        $high = $this->fixture->addPlayer($this->park, 'imhigh')['mundane_id'];
        $pl = (int) $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => '', 'MundaneId' => $low])['Detail']['ParticipantId'];
        $ph = (int) $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => '', 'MundaneId' => $high])['Detail']['ParticipantId'];
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "participant SET warrior_level = 1 WHERE participant_id = $pl");
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "participant SET warrior_level = 8 WHERE participant_id = $ph");
        $this->mustWin($b, 1, $ph);
        $this->mustWin($b, 1, $pl, ['LoserId' => $ph]);           // the low-level fighter beats the high one
        // A fight recorded with a loser by an older version stays out of losses too.
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "match SET participant_2_id = $ph WHERE bracket_id = $b AND participant_1_id = $pl");
        $day = date('Y-m-d', strtotime('+2 days'));
        $f = array_column((new TournamentReport())->GetFighterLeaderboard(['ParkId' => $this->park, 'DateFrom' => $day, 'DateTo' => $day, 'Nonce' => uniqid('', true)])['Fighters'], null, 'MundaneId');
        $this->assertSame(0, (int) $f[$low]['UpsetWins'], 'an ironman fight is no upset');
        $this->assertSame(0, (int) $f[$high]['Losses'], 'ironman losses are not counted');
        $this->assertSame(1, (int) $f[$low]['Wins'], 'ironman wins count');
        $this->assertSame(1, (int) $f[$high]['Wins']);
    }

    // ── Ranking: total wins, then best streak; nothing else ─────────────────

    public function testStandingsRankByWinsThenBestStreakAndShareTheRest(): void
    {
        [$b, $p] = $this->ironman(['A', 'B', 'C', 'D']);
        // C: one win. Then A and B trade the ring: two wins each, best streak 1; B holds it
        // at the end (current streak 1, A's 0). D: none yet.
        $this->mustWin($b, 1, $p['C']);
        $this->mustWin($b, 1, $p['A']);
        $this->mustWin($b, 1, $p['B']);
        $this->mustWin($b, 1, $p['A']);
        $this->mustWin($b, 1, $p['B']);
        $s = $this->standings($b);
        $this->assertSame(1, (int) $s[$p['B']]['CurrentStreak']);
        $this->assertSame(1, (int) $s[$p['A']]['Rank']);
        $this->assertSame(1, (int) $s[$p['B']]['Rank'], 'a current streak does not split a tie');
        $this->assertSame(3, (int) $s[$p['C']]['Rank']);
        $this->assertSame(4, (int) $s[$p['D']]['Rank']);
        // Level on wins: the longer best streak ranks higher.
        $this->mustWin($b, 1, $p['D']);
        $this->mustWin($b, 1, $p['D']);   // D: 2 wins, best streak 2
        $s = $this->standings($b);
        $this->assertSame([1, 2, 2, 4], [(int) $s[$p['D']]['Rank'], (int) $s[$p['A']]['Rank'], (int) $s[$p['B']]['Rank'], (int) $s[$p['C']]['Rank']]);
    }

    // ── Withdrawal: the ring opens, the current streak ends, the best stays ──

    public function testAWithdrawnHolderLeavesTheRingAndTheirStreakEndsButNotTheBest(): void
    {
        [$b, $p] = $this->ironman(['A', 'B', 'C', 'D'], ['Rings' => 2]);
        $this->mustWin($b, 1, $p['A']);
        $this->mustWin($b, 1, $p['A']);
        $this->mustWin($b, 2, $p['B']);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p['A'], 'Status' => 'withdrawn']);
        $s = $this->standings($b);
        $this->assertSame([2, 2, 0], [(int) $s[$p['A']]['Wins'], (int) $s[$p['A']]['MaxStreak'], (int) $s[$p['A']]['CurrentStreak']], 'withdrawal ends the current streak, keeps the best');
        // Someone new takes the empty ring: nobody is dethroned.
        $d = $this->mustWin($b, 1, $p['C']);
        $this->assertSame(0, (int) $d['DethronedId']);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p['A'], 'Status' => 'active']);
        // Back in line: A can win on ring 2 (they hold nothing).
        $this->mustWin($b, 2, $p['A']);
        $s = $this->standings($b);
        $this->assertSame([3, 2, 1], [(int) $s[$p['A']]['Wins'], (int) $s[$p['A']]['MaxStreak'], (int) $s[$p['A']]['CurrentStreak']]);
        $this->assertSame(1, (int) $s[$p['C']]['CurrentStreak']);
        $this->assertSame(0, (int) $s[$p['B']]['CurrentStreak'], 'beaten by A');
        $this->assertSame(1, (int) $s[$p['B']]['MaxStreak']);
        // The incremental stats match the replay.
        $stored = $this->stored($b);
        foreach ($s as $pid => $r) {
            $this->assertSame([(int) $r['Wins'], (int) $r['CurrentStreak'], (int) $r['MaxStreak']], $stored[$pid]);
        }
        // An undo replays the withdrawal the same way (C's ring-1 win goes; A stays off ring 1).
        $c = $this->fightOrder($b, 1, 3);
        $this->ok('UndoIronmanFight', ['BracketId' => $b, 'RingNumber' => 1, 'FightNum' => (int) $c['Order']]);
        $this->mustWin($b, 1, $p['D']);
        $this->assertSame(1, (int) $this->standings($b)[$p['A']]['CurrentStreak'], 'A, now on ring 2, is not dethroned by ring 1');
    }

    public function testUndoAfterAHolderWithdrewLeavesTheRingOpen(): void
    {
        [$b, $p] = $this->ironman(['A', 'B', 'C', 'D'], ['Rings' => 2]);
        $this->mustWin($b, 1, $p['A']);
        $this->mustWin($b, 1, $p['A']);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p['A'], 'Status' => 'withdrawn']);
        // The fight the withdrawal was placed after is taken back: A still left the ring.
        $this->ok('UndoIronmanFight', ['BracketId' => $b, 'RingNumber' => 1, 'FightNum' => (int) $this->fightOrder($b, 1, 2)['Order']]);
        $s = $this->standings($b);
        $this->assertSame([1, 1, 0], [(int) $s[$p['A']]['Wins'], (int) $s[$p['A']]['MaxStreak'], (int) $s[$p['A']]['CurrentStreak']]);
        $d = $this->mustWin($b, 1, $p['B']);
        $this->assertSame(0, (int) $d['DethronedId'], 'the ring was open');
        $this->assertSame(0, (int) $this->fightOrder($b, 1, 2)['Participant2Id']);
    }

    public function testAReturnedFighterNeverGetsTheRingBack(): void
    {
        [$b, $p] = $this->ironman(['A', 'B', 'C'], ['Rings' => 2]);
        $this->mustWin($b, 1, $p['A']);
        $this->mustWin($b, 1, $p['A']);
        // A mistaken withdrawal, taken back at once: A still rejoins the line.
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p['A'], 'Status' => 'withdrawn']);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p['A'], 'Status' => 'active']);
        $s = $this->standings($b);
        $this->assertSame([2, 2, 0], [(int) $s[$p['A']]['Wins'], (int) $s[$p['A']]['MaxStreak'], (int) $s[$p['A']]['CurrentStreak']]);
        // A holds no ring: free to win on ring 2, and a win on ring 1 dethrones nobody.
        $this->mustWin($b, 2, $p['A']);
        $d = $this->mustWin($b, 1, $p['B']);
        $this->assertSame(0, (int) $d['DethronedId']);
        // Also after an undo of the fight before the withdrawal.
        [$b2, $p2] = $this->ironman(['A', 'B', 'C'], ['Rings' => 2]);
        $this->mustWin($b2, 1, $p2['A']);
        $this->mustWin($b2, 1, $p2['A']);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b2, 'ParticipantId' => $p2['A'], 'Status' => 'withdrawn']);
        $this->ok('UndoIronmanFight', ['BracketId' => $b2, 'RingNumber' => 1, 'FightNum' => (int) $this->fightOrder($b2, 1, 2)['Order']]);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b2, 'ParticipantId' => $p2['A'], 'Status' => 'active']);
        $this->mustWin($b2, 2, $p2['A']);
        $this->assertSame(1, (int) $this->standings($b2)[$p2['A']]['CurrentStreak']);
    }

    public function testChangeWinnerNamingAWithdrawnFighterLeavesTheRingOpen(): void
    {
        [$b, $p] = $this->ironman(['A', 'B', 'C', 'D'], ['Rings' => 2]);
        $this->mustWin($b, 1, $p['A']);
        $this->mustWin($b, 1, $p['B']);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p['B'], 'Status' => 'withdrawn']);
        $c = (int) $this->mustWin($b, 1, $p['C'])['FightId'];
        // B really won that fight: the win counts, the ring stays open. The log still has B's
        // withdrawal before it, so it is a new streak of 1 (the withdrawal ended the first).
        $this->ok('CorrectIronmanFight', ['BracketId' => $b, 'MatchId' => $c, 'WinnerId' => $p['B'], 'SeenWinnerId' => $p['C']]);
        $s = $this->standings($b);
        $this->assertSame([2, 1, 0], [(int) $s[$p['B']]['Wins'], (int) $s[$p['B']]['MaxStreak'], (int) $s[$p['B']]['CurrentStreak']]);
        $this->assertSame(0, (int) $s[$p['C']]['Wins']);
        $brk = array_values(array_filter((new Tournament())->GetBrackets(['TournamentId' => $this->tournament])['Detail'], fn ($x) => (int) $x['BracketId'] === $b))[0];
        $this->assertNotEmpty($brk['IronmanStatusLog']);
        $d = $this->mustWin($b, 1, $p['D']);
        $this->assertSame(0, (int) $d['DethronedId'], 'nobody held ring 1');
        // C, who no longer won anything, can fight anywhere.
        $this->mustWin($b, 2, $p['C']);
    }

    public function testAFighterWithdrawnBeforeTheStartNeverHoldsARing(): void
    {
        $b = (int) $this->ok('AddBracket', ['Style' => 'Single Sword', 'StyleNote' => '', 'Method' => 'ironman', 'Rings' => 2,
            'Participants' => 'individual', 'Seeding' => 'manual', 'DurationMinutes' => 0, 'BestOf' => 1])['Detail'];
        $p = [];
        foreach (['A', 'B', 'C', 'D'] as $a) {
            $p[$a] = (int) $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => $a, 'MundaneId' => 0])['Detail']['ParticipantId'];
        }
        // Withdrawn while the bracket is in setup: no place in the fight log.
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p['D'], 'Status' => 'withdrawn']);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $m = (int) $this->mustWin($b, 1, $p['A'])['FightId'];
        $this->ok('CorrectIronmanFight', ['BracketId' => $b, 'MatchId' => $m, 'WinnerId' => $p['D'], 'SeenWinnerId' => $p['A']]);
        $s = $this->standings($b);
        $this->assertSame([1, 1, 0], [(int) $s[$p['D']]['Wins'], (int) $s[$p['D']]['MaxStreak'], (int) $s[$p['D']]['CurrentStreak']]);
        $d = $this->mustWin($b, 1, $p['B']);
        $this->assertSame(0, (int) $d['DethronedId'], 'D, withdrawn, held no ring');
        // Back Active now: still no ring, and a fight before their return stays theirs without one.
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p['D'], 'Status' => 'active']);
        $this->mustWin($b, 2, $p['D']);
        $s = $this->standings($b);
        $this->assertSame([2, 1, 1], [(int) $s[$p['D']]['Wins'], (int) $s[$p['D']]['MaxStreak'], (int) $s[$p['D']]['CurrentStreak']]);
        $brk = array_values(array_filter((new Tournament())->GetBrackets(['TournamentId' => $this->tournament])['Detail'], fn ($x) => (int) $x['BracketId'] === $b))[0];
        $log = $brk['IronmanStatusLog'];
        $this->assertCount(1, $log, 'only the return is logged: the client reads "out before it" the same way');
        $this->assertSame([$p['D'], 0], [(int) $log[0]['ParticipantId'], (int) $log[0]['Out']]);
    }

    public function testAFighterWithdrawnBeforeAnEraseNeverHoldsARing(): void
    {
        [$b, $p] = $this->ironman(['A', 'B', 'C', 'D'], ['Rings' => 2]);
        $this->mustWin($b, 1, $p['A']);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p['C'], 'Status' => 'withdrawn']);
        $this->ok('ClearBracketMatches', ['BracketId' => $b]);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $m = (int) $this->mustWin($b, 2, $p['B'])['FightId'];
        $this->ok('CorrectIronmanFight', ['BracketId' => $b, 'MatchId' => $m, 'WinnerId' => $p['C'], 'SeenWinnerId' => $p['B']]);
        $d = $this->mustWin($b, 2, $p['A']);
        $this->assertSame(0, (int) $d['DethronedId'], 'C, withdrawn before the Erase, held no ring');
        $this->assertSame(0, (int) $this->standings($b)[$p['C']]['CurrentStreak']);
    }

    public function testAnEraseForgetsWhoLeftARing(): void
    {
        [$b, $p] = $this->ironman(['A', 'B', 'C'], ['Rings' => 2]);
        $this->mustWin($b, 1, $p['A']);
        $this->mustWin($b, 1, $p['A']);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p['A'], 'Status' => 'withdrawn']);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p['B'], 'Status' => 'withdrawn']);
        $this->ok('ClearBracketMatches', ['BracketId' => $b]);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p['A'], 'Status' => 'active']);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p['B'], 'Status' => 'active']);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->mustWin($b, 1, $p['A']);
        $this->mustWin($b, 1, $p['A']);
        $this->mustWin($b, 1, $p['A']);
        $this->assertNotSame(0, (int) $this->win($b, 2, $p['A'])['Status'], 'A holds ring 1 (no old status change applies)');
        $this->assertSame(3, (int) $this->standings($b)[$p['A']]['CurrentStreak']);
    }

    public function testARetriedChangeWinnerNeverSwallowsANewerChange(): void
    {
        [$b, $p] = $this->ironman(['A', 'B', 'C']);
        $m = (int) $this->mustWin($b, 1, $p['A'])['FightId'];
        $this->ok('CorrectIronmanFight', ['BracketId' => $b, 'MatchId' => $m, 'WinnerId' => $p['B'], 'SeenWinnerId' => $p['A'], 'ActionId' => 'fdK']);
        $this->ok('CorrectIronmanFight', ['BracketId' => $b, 'MatchId' => $m, 'WinnerId' => $p['A'], 'SeenWinnerId' => $p['B'], 'ActionId' => 'fdK2']);
        // The first id again, but the fight shows A now: this is a new change, not a retry.
        $r = $this->ok('CorrectIronmanFight', ['BracketId' => $b, 'MatchId' => $m, 'WinnerId' => $p['B'], 'SeenWinnerId' => $p['A'], 'ActionId' => 'fdK'])['Detail'];
        $this->assertEmpty($r['Duplicate'] ?? 0);
        $this->assertSame($p['B'], (int) $this->fightOrder($b, 1, 1)['Participant1Id']);
        // A genuine retry (the change it made still stands) is a duplicate.
        $this->ok('CorrectIronmanFight', ['BracketId' => $b, 'MatchId' => $m, 'WinnerId' => $p['C'], 'SeenWinnerId' => $p['B'], 'ActionId' => 'fdK3']);
        $again = $this->ok('CorrectIronmanFight', ['BracketId' => $b, 'MatchId' => $m, 'WinnerId' => $p['C'], 'SeenWinnerId' => $p['B'], 'ActionId' => 'fdK3'])['Detail'];
        $this->assertSame(1, (int) ($again['Duplicate'] ?? 0));
    }

    // ── IM-F6: the time limit edited off and on ─────────────────────────────

    public function testTimeLimitOffAndOnNeverRevivesAnOldClock(): void
    {
        [$b, $p] = $this->ironman(['A', 'B', 'C'], ['DurationMinutes' => 1]);
        $timer = fn () => array_values(array_filter((new Tournament())->GetBrackets(['TournamentId' => $this->tournament])['Detail'], fn ($x) => (int) $x['BracketId'] === $b))[0]['Timer'];
        $this->ok('IronmanTimer', ['BracketId' => $b, 'Op' => 'start']);
        $this->mustWin($b, 1, $p['A']);
        // The run is older than the limit.
        $this->fixture->pdo()->exec("UPDATE " . DB_PREFIX . "tournament_event SET payload = JSON_SET(payload, '$.since', " . (time() - 65) . ") WHERE bracket_id = $b AND type = 'ironman_timer'");
        $this->ok('UpdateBracket', ['BracketId' => $b, 'DurationMinutes' => 0]);
        $this->ok('UpdateBracket', ['BracketId' => $b, 'DurationMinutes' => 1]);
        $t = $timer();
        $this->assertSame('idle', $t['State']);
        $this->assertFalse($t['Expired']);
        $this->refused('IronmanTimer', ['BracketId' => $b, 'Op' => 'expire']);
        $this->assertSame('active', (string) $this->fixture->value('bracket', 'status', 'bracket_id = ' . $b));
    }

    public function testTimeLimitChangedWhileRunningKeepsTheRunAndRefusesAPastLimit(): void
    {
        [$b] = $this->ironman(['A', 'B'], ['DurationMinutes' => 10]);
        $timer = fn () => array_values(array_filter((new Tournament())->GetBrackets(['TournamentId' => $this->tournament])['Detail'], fn ($x) => (int) $x['BracketId'] === $b))[0]['Timer'];
        $this->ok('IronmanTimer', ['BracketId' => $b, 'Op' => 'start']);
        $this->fixture->pdo()->exec("UPDATE " . DB_PREFIX . "tournament_event SET payload = JSON_SET(payload, '$.since', " . (time() - 180) . ") WHERE bracket_id = $b AND type = 'ironman_timer'");
        $this->refused('UpdateBracket', ['BracketId' => $b, 'DurationMinutes' => 2], 'already run');
        $this->ok('UpdateBracket', ['BracketId' => $b, 'DurationMinutes' => 20]);
        $t = $timer();
        $this->assertSame('running', $t['State']);
        $this->assertSame(1200, $t['DurationSeconds']);
        $this->assertGreaterThanOrEqual(179, $t['ElapsedSeconds']);
    }
}
