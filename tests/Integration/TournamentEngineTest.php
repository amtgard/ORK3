<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Recording safety and elimination rules of the tournament engine:
 *  - concurrent saves are serialized, checked and retried (no "saved" fight that is not stored);
 *  - a result posted against a changed or half-empty match is refused as stale;
 *  - correcting a semifinal / Grand Final 1 removes the 3rd place / reset match it made;
 *  - withdraw / reactivate forfeits or restores only what the fighter forfeited;
 *  - no-shows are left out of the draw; withdrawal keeps the place earned;
 *  - double elimination: byes cascade, no losers-round-2 rematch in a new draw;
 *  - finished brackets refuse status changes and scoring edits.
 */
final class TournamentEngineTest extends TestCase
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

    /**
     * A bracket with $n fighters F1..Fn seeded in that order.
     * @return array{0: int, 1: array<int, int>} [bracket id, seed => participant id]
     */
    private function bracket(string $method, int $n, bool $generate = true): array
    {
        $b = (int) $this->ok('AddBracket', [
            'Style' => 'Single Sword', 'StyleNote' => '', 'Method' => $method, 'Rings' => 3,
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

    private function win(array $m, int $winner): array
    {
        return $this->call('PostMatchResult', [
            'MatchId' => $m['MatchId'], 'Result' => ((int) $m['Participant1Id'] === $winner) ? '1-wins' : '2-wins',
            'Participant1Id' => $m['Participant1Id'], 'Participant2Id' => $m['Participant2Id'],
        ]);
    }

    /** Records every playable match, the lower participant id winning, until none is left. */
    private function playOut(int $bracket, ?callable $skip = null): void
    {
        for ($guard = 0; $guard < 200; $guard++) {
            $next = null;
            foreach ($this->matchList($bracket) as $m) {
                if ($m['Result'] || $m['Voided'] || !$m['Participant1Id'] || !$m['Participant2Id'] || ($skip && $skip($m))) {
                    continue;
                }
                $next = $m;
                break;
            }
            if ($next === null) {
                return;
            }
            $r = $this->win($next, min((int) $next['Participant1Id'], (int) $next['Participant2Id']));
            $this->assertSame(0, (int) $r['Status'], json_encode($r));
        }
    }

    private function bracketStatus(int $bracket): string
    {
        return (string) $this->fixture->value('bracket', 'status', 'bracket_id = ' . $bracket);
    }

    /** @return array<int, array{rank: int, placed: bool}> participant id => rank/placed */
    private function places(int $bracket): array
    {
        $out = [];
        foreach ($this->lib()->GetStandings(['BracketId' => $bracket])['Detail'] as $row) {
            $out[(int) $row['ParticipantId']] = ['rank' => (int) $row['Rank'], 'placed' => (bool) $row['Placed']];
        }

        return $out;
    }

    private function setStatus(int $bracket, int $pid, string $status): array
    {
        return $this->call('UpdateParticipantStatus', ['BracketId' => $bracket, 'ParticipantId' => $pid, 'Status' => $status, 'Mode' => '']);
    }

    public function test_result_against_a_changed_or_half_empty_match_is_refused_as_stale(): void
    {
        [$b, $p] = $this->bracket('single', 4);
        $this->assertSame(0, (int) $this->win($this->findMatch($b, 'winners', 1, 1), $p[1])['Status']);
        $this->assertSame(0, (int) $this->win($this->findMatch($b, 'winners', 1, 2), $p[2])['Status']);
        $seen = $this->findMatch($b, 'winners', 2, 1); // the final as device B drew it: F1 v F2

        // Device A corrects semifinal 2 (F3 won it).
        $this->ok('ResetMatch', ['MatchId' => $this->findMatch($b, 'winners', 1, 2)['MatchId']]);
        $half = $this->call('PostMatchResult', ['MatchId' => $seen['MatchId'], 'Result' => '1-wins']);
        $this->assertNotSame(0, (int) $half['Status'], 'a final with an empty side cannot be decided');
        $this->assertTrue(!empty($half['Stale']));
        $this->assertSame(0, (int) $this->win($this->findMatch($b, 'winners', 1, 2), $p[3])['Status']);

        $stale = $this->win($seen, $p[2]);
        $this->assertNotSame(0, (int) $stale['Status'], 'F2 is no longer in the final');
        $this->assertTrue(!empty($stale['Stale']));
        $this->assertSame('', (string) $this->findMatch($b, 'winners', 2, 1)['Result']);
    }

    public function test_semifinal_correction_removes_or_protects_the_third_place_match(): void
    {
        [$b, $p] = $this->bracket('single', 4);
        $this->win($this->findMatch($b, 'winners', 1, 1), $p[1]);
        $this->win($this->findMatch($b, 'winners', 1, 2), $p[2]);
        $this->ok('CreateTiebreakerMatch', ['BracketId' => $b]);
        $this->assertNotSame(0, (int) $this->call('CreateTiebreakerMatch', ['BracketId' => $b])['Status'], 'only one 3rd place match');

        $this->ok('ResetMatch', ['MatchId' => $this->findMatch($b, 'winners', 1, 1)['MatchId']]);
        $this->assertNull($this->findMatch($b, 'tiebreaker-3rd', 2, 1), 'the stale 3rd place pairing is removed');

        $this->win($this->findMatch($b, 'winners', 1, 1), $p[4]);
        $this->ok('CreateTiebreakerMatch', ['BracketId' => $b]);
        $third = $this->findMatch($b, 'tiebreaker-3rd', 2, 1);
        $this->assertEqualsCanonicalizing([$p[1], $p[3]], [(int) $third['Participant1Id'], (int) $third['Participant2Id']]);
        $this->win($third, $p[3]);
        $refused = $this->call('ResetMatch', ['MatchId' => $this->findMatch($b, 'winners', 1, 1)['MatchId']]);
        $this->assertNotSame(0, (int) $refused['Status'], 'a played 3rd place match must be reset first');
    }

    public function test_reactivation_undoes_only_what_the_fighter_forfeited(): void
    {
        [$b, $p] = $this->bracket('single', 3); // F1 has the bye
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[1], 'Status' => 'withdrawn', 'Mode' => '']);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[1], 'Status' => 'active', 'Mode' => '']);
        $again = $this->setStatus($b, $p[1], 'active');
        $this->assertTrue(!empty($again['Detail']['Unchanged']), 'Active on an active fighter changes nothing');
        $this->assertSame('1-wins', (string) $this->findMatch($b, 'winners', 1, 1)['Result'], 'the bye stays');

        $this->win($this->findMatch($b, 'winners', 1, 2), $p[2]);
        $final = $this->findMatch($b, 'winners', 2, 1);
        $this->assertSame([$p[1], $p[2]], [(int) $final['Participant1Id'], (int) $final['Participant2Id']]);
        $this->assertSame('active', $this->bracketStatus($b), 'the final is still to be fought');

        // Withdraw the finalist: the opponent wins by walkover and the bracket completes.
        $this->setStatus($b, $p[1], 'withdrawn');
        $this->assertSame('complete', $this->bracketStatus($b));
        $places = $this->places($b);
        $this->assertSame(1, $places[$p[2]]['rank']);
        $this->assertSame(2, $places[$p[1]]['rank'], 'a finalist who withdraws keeps 2nd');
        $this->assertNotSame(0, (int) $this->setStatus($b, $p[1], 'disqualified')['Status'], 'finished brackets are locked');
        $auto = $this->call('ResetMatch', ['MatchId' => $final['MatchId']]);
        $this->assertNotSame(0, (int) $auto['Status'], 'an automatic walkover is undone by reactivating, not reset');
    }

    public function test_no_show_is_left_out_of_the_draw_and_unplaced(): void
    {
        [$b, $p] = $this->bracket('single', 4, false);
        $this->setStatus($b, $p[4], 'withdrawn');
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        foreach ($this->matchList($b) as $m) {
            $this->assertNotContains($p[4], [(int) $m['Participant1Id'], (int) $m['Participant2Id']]);
        }
        $this->playOut($b);
        $this->assertSame('complete', $this->bracketStatus($b));
        $this->assertFalse($this->places($b)[$p[4]]['placed']);

        [$b2, $q] = $this->bracket('single', 2, false);
        $this->setStatus($b2, $q[2], 'withdrawn');
        $this->assertNotSame(0, (int) $this->call('GenerateMatches', ['BracketId' => $b2])['Status'], 'one active fighter cannot be drawn');
    }

    public function test_double_elimination_grand_final_correction_removes_the_reset_match(): void
    {
        [$b, $p] = $this->bracket('double', 4);
        $this->playOut($b, fn ($m) => $m['BracketSide'] === 'grand-final');
        $gf = $this->findMatch($b, 'grand-final', 1, 1);
        $this->win($gf, (int) $gf['Participant2Id']);
        $this->assertNotNull($this->findMatch($b, 'grand-final', 2, 1));
        $this->ok('ResetMatch', ['MatchId' => $gf['MatchId']]);
        $this->assertNull($this->findMatch($b, 'grand-final', 2, 1), 'the unplayed reset match goes with the corrected Grand Final');
        $this->win($this->findMatch($b, 'grand-final', 1, 1), (int) $gf['Participant1Id']);
        $this->assertSame('complete', $this->bracketStatus($b));
        $this->assertSame(1, $this->places($b)[(int) $gf['Participant1Id']]['rank']);
    }

    public function test_double_elimination_byes_cascade_and_round_two_has_no_rematch(): void
    {
        [$b, $p] = $this->bracket('double', 6);
        $this->playOut($b, fn ($m) => $m['BracketSide'] === 'winners' && (int) $m['Round'] === 3);
        $lb3 = $this->findMatch($b, 'losers', 3, 1);
        $this->assertNotSame('', (string) $lb3['Result'], 'the losers bracket played through its byes');
        $this->playOut($b);
        $this->assertSame('complete', $this->bracketStatus($b));

        [$b8] = $this->bracket('double', 8);
        $this->playOut($b8, fn ($m) => !($m['BracketSide'] === 'winners' && (int) $m['Round'] <= 2) && !($m['BracketSide'] === 'losers' && (int) $m['Round'] === 1));
        $met = [];
        foreach ($this->matchList($b8) as $m) {
            if ($m['Result']) {
                $met[min($m['Participant1Id'], $m['Participant2Id']) . '-' . max($m['Participant1Id'], $m['Participant2Id'])] = true;
            }
        }
        foreach ($this->matchList($b8) as $m) {
            if ($m['BracketSide'] === 'losers' && (int) $m['Round'] === 2) {
                $this->assertArrayNotHasKey(min($m['Participant1Id'], $m['Participant2Id']) . '-' . max($m['Participant1Id'], $m['Participant2Id']), $met, 'losers round 2 replays a round-1 match');
            }
        }
    }

    public function test_two_withdrawn_fighters_meeting_void_the_match_and_play_continues(): void
    {
        [$b, $p] = $this->bracket('double', 4);
        $this->setStatus($b, $p[4], 'withdrawn');
        $this->setStatus($b, $p[3], 'withdrawn');
        $this->assertSame(1, (int) $this->findMatch($b, 'losers', 1, 1)['Voided']);
        $this->playOut($b);
        $this->assertSame('complete', $this->bracketStatus($b));
        $places = $this->places($b);
        $this->assertSame(1, $places[$p[1]]['rank']);
        $this->assertSame(2, $places[$p[2]]['rank']);
    }

    public function test_roster_withdraw_runs_the_bracket_logic_and_skips_finished_brackets(): void
    {
        [$running, $p] = $this->bracket('single', 4);
        [$done, $q]    = $this->bracket('single', 2);
        $this->win($this->findMatch($done, 'winners', 1, 1), $q[1]);
        $this->assertSame('complete', $this->bracketStatus($done));
        // Put F3 of the running bracket into the finished one under the same player number.
        $num = (int) $this->fixture->value('participant', 'participant_number', 'participant_id = ' . $p[3]);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'participant SET participant_number = ' . $num . ' WHERE participant_id = ' . $q[1]);

        $r = $this->ok('UpdateRegistrationStatus', ['ParticipantNumber' => $num, 'Status' => 'withdrawn']);
        $outcomes = array_column($r['Detail']['Brackets'], 'Outcome', 'BracketId');
        $this->assertSame('changed', $outcomes[$running]);
        $this->assertSame('finished', $outcomes[$done]);
        $this->assertSame('1-wins', (string) $this->findMatch($running, 'winners', 1, 2)['Result'], 'F2 wins by walkover');
        $this->assertSame('active', (string) $this->fixture->value('participant', 'status', 'participant_id = ' . $q[1]), 'the finished bracket keeps its champion');
    }

    public function test_finalized_points_scoring_is_locked_until_reopened(): void
    {
        $b = (int) $this->ok('AddBracket', [
            'Style' => 'Single Sword', 'StyleNote' => '', 'Method' => 'points', 'Rings' => 1, 'Participants' => 'individual',
            'Seeding' => 'manual', 'DurationMinutes' => 0, 'BestOf' => 1, 'PointRounds' => 3, 'PointMode' => 'open', 'PointScale' => '',
        ])['Detail'];
        $pid = (int) $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => 'P1', 'MundaneId' => 0])['Detail']['ParticipantId'];
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->ok('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $pid, 'Round' => 1, 'Points' => '9']);
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $edit = ['BracketId' => $b, 'PointRounds' => 1, 'PointMode' => 'open', 'PointScale' => ''];
        $this->assertNotSame(0, (int) $this->call('UpdateBracket', $edit)['Status']);
        $this->ok('ReopenBracket', ['BracketId' => $b]);
        $this->assertSame('active', $this->bracketStatus($b));
    }

    public function test_simultaneous_ironman_wins_are_all_stored(): void
    {
        [$b, $p] = $this->bracket('ironman', 5);
        $worker = tempnam(sys_get_temp_dir(), 'tnw') . '.php';
        file_put_contents($worker, '<?php
require ' . var_export(ORK3_ROOT . '/tests/bootstrap.php', true) . ';
[$_, $tok, $tid, $bid, $ring, $n, $pids, $at] = $argv;
$pids = explode(",", $pids); $ok = 0;
while (microtime(true) < (float)$at) { usleep(200); }
for ($i = 0; $i < (int)$n; $i++) {
    $r = (new Tournament())->RecordIronmanWin(["Token" => $tok, "TournamentId" => (int)$tid, "BracketId" => (int)$bid,
        "WinnerId" => (int)$pids[$i % count($pids)], "RingNumber" => (int)$ring]);
    if ((int)$r["Status"] === 0) { $ok++; }
}
echo $ok;
');
        $at    = microtime(true) + 1.5;
        $procs = [];
        $outs  = [];
        foreach ([1, 2, 3, 1, 2, 3] as $ring) {
            $cmd = [PHP_BINARY, $worker, $this->token, (string) $this->tournament, (string) $b, (string) $ring, '30', implode(',', $p), (string) $at];
            $procs[] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $outs[]  = $pipes;
        }
        $reported = 0;
        foreach ($procs as $i => $proc) {
            $reported += (int) trim((string) stream_get_contents($outs[$i][1]));
            proc_close($proc);
        }
        $stored = (int) $this->fixture->count('match', 'bracket_id = ' . $b);
        $this->assertGreaterThan(0, $reported);
        $this->assertSame($reported, $stored, 'every fight reported saved is stored');
        $distinct = (int) $this->fixture->pdo()->query('SELECT COUNT(DISTINCT `order`) FROM ' . DB_PREFIX . 'match WHERE bracket_id = ' . $b)->fetchColumn();
        $this->assertSame($stored, $distinct, 'fight numbers are unique');
    }
}
