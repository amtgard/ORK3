<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Results integrity (readiness assessment 2026-12-05):
 *  S1   a fighter the standings leave unplaced has no place in their profile history;
 *  RR1  correcting a tiebreaker result removes the unplayed tiebreaker rounds after it;
 *  RR2  a status change that alters the tie a fought tiebreaker settled is refused (with the
 *       way forward), and is allowed once the tiebreaker is reset;
 *  PT2  a score saved while the last round is being removed is refused, not hidden;
 *  L1   simultaneous team adds never report success for a row that is not there;
 *  TD3a copying a team bracket keeps every team and its roster;
 *  TD2  Pools to Brackets leaves out a fighter withdrawn on the roster; the next one moves up.
 */
final class TournamentResultsIntegrityTest extends TestCase
{
    private LegendFixture $fixture;
    private int $park = 0;
    private int $kingdom = 0;
    private string $token = '';
    private int $tournament = 0;
    /** @var list<int> extra tournaments made by a test */
    private array $extraTournaments = [];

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
            foreach (array_merge([$this->tournament], $this->extraTournaments) as $tid) {
                $tid = (int) $tid;
                $pdo->exec('DELETE FROM ' . DB_PREFIX . 'point_score WHERE bracket_id IN (SELECT bracket_id FROM ' . DB_PREFIX . 'bracket WHERE tournament_id = ' . $tid . ')');
                $pdo->exec('DELETE ptm FROM ' . DB_PREFIX . 'participant_team_members ptm JOIN ' . DB_PREFIX . 'participant_teams pt ON pt.team_id = ptm.team_id WHERE pt.tournament_id = ' . $tid);
                $pdo->exec('DELETE FROM ' . DB_PREFIX . 'participant_team_members WHERE tournament_id = ' . $tid);
                foreach (['participant_teams', 'match', 'tournament_event', 'tournament_seq', 'bracket'] as $table) {
                    $pdo->exec('DELETE FROM ' . DB_PREFIX . $table . ' WHERE tournament_id = ' . $tid);
                }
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

    private function refused(string $method, array $req): array
    {
        $r = $this->call($method, $req);
        $this->assertNotSame(0, (int) $r['Status'], $method . ' should be refused: ' . json_encode($r));

        return $r;
    }

    private static function text(array $r): string
    {
        return (is_string($r['Detail'] ?? null) ? $r['Detail'] : '') . ' ' . (string) ($r['Error'] ?? '');
    }

    private function addBracket(string $method, string $participants = 'individual', array $extra = []): int
    {
        return (int) $this->ok('AddBracket', $extra + [
            'Style' => 'Single Sword', 'StyleNote' => '', 'Method' => $method, 'Rings' => 1,
            'Participants' => $participants, 'Seeding' => 'manual', 'DurationMinutes' => 0, 'BestOf' => 1,
        ])['Detail'];
    }

    /** @return array<string, int> alias => participant id */
    private function fighters(int $bracket, array $aliases, array $mundanes = []): array
    {
        $p = [];
        foreach ($aliases as $i => $alias) {
            $p[$alias] = (int) $this->ok('AddParticipant', ['BracketId' => $bracket, 'Alias' => $alias, 'MundaneId' => $mundanes[$i] ?? 0])['Detail']['ParticipantId'];
        }
        $this->ok('ReorderSeeds', ['BracketId' => $bracket, 'Order' => array_values($p)]);

        return $p;
    }

    /** @return list<array<string, mixed>> */
    private function matchList(int $bracket): array
    {
        return (new Tournament())->GetMatches(['BracketId' => $bracket])['Detail'];
    }

    private function open(int $bracket, int $a, int $b, string $side): ?array
    {
        foreach ($this->matchList($bracket) as $m) {
            $pair = [(int) $m['Participant1Id'], (int) $m['Participant2Id']];
            if ($m['BracketSide'] === $side && (string) $m['Result'] === '' && !(int) $m['Voided'] && in_array($a, $pair, true) && in_array($b, $pair, true)) {
                return $m;
            }
        }

        return null;
    }

    private function beat(int $bracket, int $winner, int $loser, string $side = 'winners'): void
    {
        $m = $this->open($bracket, $winner, $loser, $side);
        $this->assertNotNull($m, "no open $side match $winner v $loser");
        $this->ok('PostMatchResult', [
            'MatchId' => $m['MatchId'], 'Result' => ((int) $m['Participant1Id'] === $winner) ? '1-wins' : '2-wins',
            'Participant1Id' => $m['Participant1Id'], 'Participant2Id' => $m['Participant2Id'],
        ]);
    }

    /** Records 1-wins on every open two-fighter match until none is left. */
    private function playOut(int $bracket): void
    {
        for ($guard = 0; $guard < 64; $guard++) {
            $next = null;
            foreach ($this->matchList($bracket) as $m) {
                if ((string) $m['Result'] === '' && !(int) $m['Voided'] && (int) $m['Participant1Id'] > 0 && (int) $m['Participant2Id'] > 0) {
                    $next = $m;
                    break;
                }
            }
            if ($next === null) {
                return;
            }
            $this->ok('PostMatchResult', [
                'MatchId' => $next['MatchId'], 'Result' => '1-wins',
                'Participant1Id' => $next['Participant1Id'], 'Participant2Id' => $next['Participant2Id'],
            ]);
        }
    }

    /** @return array<int, array<string, mixed>> participant id => standings row */
    private function standings(int $bracket): array
    {
        $out = [];
        foreach ((new Tournament())->GetStandings(['BracketId' => $bracket])['Detail'] as $row) {
            $out[(int) $row['ParticipantId']] = $row;
        }

        return $out;
    }

    private function pendingTiebreakers(int $bracket): int
    {
        return $this->fixture->count('match', "bracket_id = $bracket AND bracket_side = 'tiebreaker' AND voided = 0 AND (result IS NULL OR result = '')");
    }

    private function bracketStatus(int $bracket): string
    {
        return (string) $this->fixture->value('bracket', 'status', 'bracket_id = ' . $bracket);
    }

    // ── S1 ───────────────────────────────────────────────────────────────────

    public function testProfileHistoryGivesNoPlaceToAFighterTheStandingsLeaveUnplaced(): void
    {
        $mid = $this->fixture->addPlayer($this->park, 'tn-s1')['mundane_id'];
        $b = $this->addBracket('single');
        $p = $this->fighters($b, ['A', 'B', 'C', 'D'], [0, 0, 0, $mid]);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p['D'], 'Status' => 'disqualified']);
        $this->playOut($b);
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->assertFalse($this->standings($b)[$p['D']]['Placed'], 'standings leave the disqualified fighter unplaced');

        $row = null;
        foreach ((new Tournament())->GetPlayerHistory(['MundaneId' => $mid])['Detail'] as $h) {
            if ((int) $h['ParticipantId'] === $p['D']) {
                $row = $h;
            }
        }
        $this->assertNotNull($row, 'the bracket is in the profile history');
        $this->assertNull($row['Placement'], 'no "4 of 4" for an unplaced fighter');
    }

    // ── RR1 ──────────────────────────────────────────────────────────────────

    public function testCorrectingATiebreakerResultRemovesTheUnplayedLaterTiebreakerRound(): void
    {
        $b = $this->addBracket('round-robin');
        ['A' => $a, 'B' => $bb, 'C' => $c] = $this->fighters($b, ['A', 'B', 'C']);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->beat($b, $a, $bb);
        $this->beat($b, $bb, $c);
        $this->beat($b, $c, $a);
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b]);
        $this->beat($b, $a, $bb, 'tiebreaker');
        $this->beat($b, $bb, $c, 'tiebreaker');
        $this->beat($b, $c, $a, 'tiebreaker');
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b]);
        $this->assertSame(3, $this->pendingTiebreakers($b));

        // The first tiebreaker's C beat A was a mis-tap: reset it and record A.
        $first = null;
        foreach ($this->matchList($b) as $m) {
            $pair = [(int) $m['Participant1Id'], (int) $m['Participant2Id']];
            if ($m['BracketSide'] === 'tiebreaker' && (string) $m['Result'] !== '' && in_array($a, $pair, true) && in_array($c, $pair, true)) {
                $first = $m;
            }
        }
        $this->assertNotNull($first);
        $this->assertSame('', (string) $first['ResetBlock']);
        $this->assertStringContainsString('later tiebreaker', (string) $first['ResetAlso'], 'the Reset button says what else goes');
        $this->ok('ResetMatch', ['MatchId' => $first['MatchId']]);
        $this->assertSame(0, $this->fixture->count('match', "bracket_id = $b AND bracket_side = 'tiebreaker' AND round + 0 > 4"), 'the second tiebreaker round was built on the old result: removed');
        $this->assertSame(1, $this->pendingTiebreakers($b), 'only the corrected match is left to record');
        $this->beat($b, $a, $c, 'tiebreaker');

        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->assertSame('finalized', $this->bracketStatus($b));
        $st = $this->standings($b);
        $this->assertSame(1, (int) $st[$a]['Rank'], 'A beat both in the tiebreaker: champion');
        $this->assertSame(2, (int) $st[$bb]['Rank']);
    }

    public function testATiebreakerResultWithAFoughtLaterRoundIsResetLatestFirst(): void
    {
        $b = $this->addBracket('round-robin');
        ['A' => $a, 'B' => $bb, 'C' => $c] = $this->fighters($b, ['A', 'B', 'C']);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->beat($b, $a, $bb);
        $this->beat($b, $bb, $c);
        $this->beat($b, $c, $a);
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b]);
        $this->beat($b, $a, $bb, 'tiebreaker');
        $this->beat($b, $bb, $c, 'tiebreaker');
        $this->beat($b, $c, $a, 'tiebreaker');
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b]);
        $this->beat($b, $a, $bb, 'tiebreaker');

        // Round 4 is the first tiebreaker round (3 regular rounds with a bye each), round 5 the
        // second, where A beat B. Every first-round result is blocked until that is reset.
        $checked = 0;
        foreach ($this->matchList($b) as $m) {
            if ($m['BracketSide'] === 'tiebreaker' && (string) $m['Result'] !== '' && (int) $m['Round'] === 4) {
                $this->assertNotSame('', (string) $m['ResetBlock'], 'a later fought tiebreaker round blocks the reset');
                $r = $this->refused('ResetMatch', ['MatchId' => $m['MatchId']]);
                $this->assertSame((string) $m['ResetBlock'], (string) $r['Detail'], 'button and server agree');
                $checked++;
            }
        }
        $this->assertSame(3, $checked);
        $this->assertSame(2, $this->pendingTiebreakers($b), 'nothing removed by a refused reset');
    }

    // ── RR2 ──────────────────────────────────────────────────────────────────

    public function testAStatusChangeThatAltersTheTieAFoughtTiebreakerSettledIsRefusedUntilItIsReset(): void
    {
        $b = $this->addBracket('round-robin');
        ['A' => $a, 'B' => $bb, 'C' => $c, 'D' => $d] = $this->fighters($b, ['A', 'B', 'C', 'D']);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->beat($b, $a, $bb);
        $this->beat($b, $bb, $c);
        $this->beat($b, $c, $a);
        $this->beat($b, $d, $c);
        $this->beat($b, $a, $d);
        $this->beat($b, $bb, $d);
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b]);
        $this->beat($b, $a, $bb, 'tiebreaker');
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->assertSame('finalized', $this->bracketStatus($b));

        $this->ok('ReopenBracket', ['BracketId' => $b]);
        // Annulling D leaves A, B and C level on 3: the A v B tiebreaker no longer settles it.
        $r = $this->refused('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $d, 'Status' => 'disqualified', 'Mode' => 'annul']);
        $this->assertStringContainsString('Reset', self::text($r), 'the refusal names the way forward');
        $this->assertStringContainsString('tiebreaker', self::text($r));
        $this->assertSame('active', (string) $this->fixture->value('participant', 'status', 'participant_id = ' . $d), 'nothing changed');

        // The way forward: reset the tiebreaker result, then the status change goes through and
        // the new three-way tie is put to the organizer.
        $tb = null;
        foreach ($this->matchList($b) as $m) {
            if ($m['BracketSide'] === 'tiebreaker' && (string) $m['Result'] !== '') {
                $tb = $m;
            }
        }
        $this->assertNotNull($tb);
        $this->ok('ResetMatch', ['MatchId' => $tb['MatchId']]);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $d, 'Status' => 'disqualified', 'Mode' => 'annul']);
        $this->assertSame(0, $this->pendingTiebreakers($b), 'the stale A v B tiebreaker is gone');
        $done = $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->assertCount(3, $done['Detail']['Tied'] ?? [], 'A, B and C are tied for first: ' . json_encode($done));
        $this->assertSame('complete', $this->bracketStatus($b));
    }

    public function testAStatusChangeThatLeavesTheSettledTieAloneIsAllowed(): void
    {
        $b = $this->addBracket('round-robin');
        ['A' => $a, 'B' => $bb, 'C' => $c, 'D' => $d] = $this->fighters($b, ['A', 'B', 'C', 'D']);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        // A and B beat C and D; C beat D; A v B tied.
        $this->beat($b, $a, $c);
        $this->beat($b, $a, $d);
        $this->beat($b, $bb, $c);
        $this->beat($b, $bb, $d);
        $this->beat($b, $c, $d);
        $m = $this->open($b, $a, $bb, 'winners');
        $this->ok('PostMatchResult', ['MatchId' => $m['MatchId'], 'Result' => 'tie', 'Participant1Id' => $m['Participant1Id'], 'Participant2Id' => $m['Participant2Id']]);
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b]);
        $this->beat($b, $a, $bb, 'tiebreaker');
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->ok('ReopenBracket', ['BracketId' => $b]);
        // Disqualifying D (forfeit: results kept) does not change the A/B tie.
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $d, 'Status' => 'disqualified', 'Mode' => 'forfeit']);
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->assertSame('finalized', $this->bracketStatus($b));
        $this->assertSame(1, (int) $this->standings($b)[$a]['Rank']);
    }

    public function testALateReturnAfterAFoughtTiebreakerIsRefusedUntilItIsReset(): void
    {
        $b = $this->addBracket('round-robin');
        ['A' => $a, 'B' => $bb, 'C' => $c, 'D' => $d] = $this->fighters($b, ['A', 'B', 'C', 'D']);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $d, 'Status' => 'withdrawn']);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->beat($b, $a, $c);
        $this->beat($b, $bb, $c);
        $m = $this->open($b, $a, $bb, 'winners');
        $this->ok('PostMatchResult', ['MatchId' => $m['MatchId'], 'Result' => 'tie', 'Participant1Id' => $m['Participant1Id'], 'Participant2Id' => $m['Participant2Id']]);
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b]);
        $this->beat($b, $a, $bb, 'tiebreaker');
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->ok('ReopenBracket', ['BracketId' => $b]);

        // D joins late: their new matches change the table the tiebreaker settled.
        $r = $this->refused('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $d, 'Status' => 'active']);
        $this->assertStringContainsString('Reset the tiebreaker', self::text($r));
        $this->assertSame(0, $this->fixture->count('match', "bracket_id = $b AND (participant_1_id = $d OR participant_2_id = $d)"), 'no matches were added');

        $tb = null;
        foreach ($this->matchList($b) as $x) {
            if ($x['BracketSide'] === 'tiebreaker' && (string) $x['Result'] !== '') {
                $tb = $x;
            }
        }
        $this->ok('ResetMatch', ['MatchId' => $tb['MatchId']]);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $d, 'Status' => 'active']);
        $this->assertSame(0, $this->fixture->count('match', "bracket_id = $b AND bracket_side = 'tiebreaker'"), 'the tiebreaker waits for the new table');
        $this->assertSame(3, $this->fixture->count('match', "bracket_id = $b AND (participant_1_id = $d OR participant_2_id = $d) AND participant_1_id > 0 AND participant_2_id > 0"));
        $this->assertSame('active', $this->bracketStatus($b));
    }

    // ── PT2 ──────────────────────────────────────────────────────────────────

    public function testAScoreSavedWhileItsRoundIsRemovedIsRefusedNotHidden(): void
    {
        $b = $this->addBracket('points', 'individual', ['PointRounds' => 3, 'PointMode' => 'open', 'PointScale' => '']);
        ['A' => $a, 'B' => $bb] = $this->fighters($b, ['A', 'B']);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->ok('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $a, 'Round' => 1, 'Points' => 4]);

        // Another reeve's "Remove round" holds the tournament lock and has already taken round 3
        // off when this save reaches the database.
        $child = $this->background(sprintf(
            '$p = new PDO("mysql:host=%s;port=%d;dbname=%s", "%s", "%s"); $p->beginTransaction();'
            . ' $p->query("SELECT tournament_id FROM %stournament WHERE tournament_id = %d FOR UPDATE")->fetchAll();'
            . ' $p->exec("UPDATE %sbracket SET point_rounds = 2 WHERE bracket_id = %d"); echo "locked\n"; usleep(1500000); $p->commit();',
            DB_HOSTNAME,
            DB_PORT,
            DB_DATABASE,
            DB_USERNAME,
            DB_PASSWORD,
            DB_PREFIX,
            $this->tournament,
            DB_PREFIX,
            $b
        ));
        $this->assertSame("locked\n", fgets($child['out']));
        $r = $this->call('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $bb, 'Round' => 3, 'Points' => 7, 'Previous' => '']);
        $this->finish($child);
        $this->assertNotSame(0, (int) $r['Status'], 'the save is refused: ' . json_encode($r));
        $this->assertSame(0, $this->fixture->count('point_score', "bracket_id = $b AND round = 3 AND points IS NOT NULL"), 'nothing hidden in a removed round');
    }

    public function testShrinkingRoundsIsRecheckedUnderTheLock(): void
    {
        $b = $this->addBracket('points', 'individual', ['PointRounds' => 3, 'PointMode' => 'open', 'PointScale' => '']);
        ['A' => $a] = $this->fighters($b, ['A', 'B']);
        $this->ok('GenerateMatches', ['BracketId' => $b]);

        // A score lands in round 3 while the edit to 2 rounds waits for the lock.
        $child = $this->background(sprintf(
            '$p = new PDO("mysql:host=%s;port=%d;dbname=%s", "%s", "%s"); $p->beginTransaction();'
            . ' $p->query("SELECT tournament_id FROM %stournament WHERE tournament_id = %d FOR UPDATE")->fetchAll();'
            . ' $p->exec("INSERT INTO %spoint_score (bracket_id, participant_id, round, points, scored_at) VALUES (%d, %d, 3, 5.00, NOW())"); echo "locked\n"; usleep(1500000); $p->commit();',
            DB_HOSTNAME,
            DB_PORT,
            DB_DATABASE,
            DB_USERNAME,
            DB_PASSWORD,
            DB_PREFIX,
            $this->tournament,
            DB_PREFIX,
            $b,
            $a
        ));
        $this->assertSame("locked\n", fgets($child['out']));
        $r = $this->call('UpdateBracket', ['BracketId' => $b, 'PointRounds' => 2]);
        $this->finish($child);
        $this->assertNotSame(0, (int) $r['Status'], 'the shrink is refused: ' . json_encode($r));
        $this->assertSame(3, (int) $this->fixture->value('bracket', 'point_rounds', 'bracket_id = ' . $b));
    }

    // ── L1 ───────────────────────────────────────────────────────────────────

    public function testSimultaneousTeamAddsNeverReportSuccessForAMissingRow(): void
    {
        $t2 = $this->fixture->addTournament($this->kingdom, $this->park, date('Y-m-d H:i:s', strtotime('+2 days')));
        $this->extraTournaments[] = $t2;
        $b1 = $this->addBracket('single', 'team');
        $b2 = (int) (new Tournament())->AddBracket([
            'Token' => $this->token, 'TournamentId' => $t2, 'Style' => 'Single Sword', 'StyleNote' => '', 'Method' => 'single',
            'Rings' => 1, 'Participants' => 'team', 'Seeding' => 'manual', 'DurationMinutes' => 0, 'BestOf' => 1,
        ])['Detail'];

        $script = tempnam(sys_get_temp_dir(), 'tnl1');
        file_put_contents($script, '<?php
register_shutdown_function(function () { $e = error_get_last(); if ($e) { fwrite(STDERR, json_encode($e)); } });
require ' . var_export(ORK3_ROOT . '/tests/bootstrap.php', true) . ';
[, $token, $tid, $bid, $at, $mid, $name] = $argv;
while (microtime(true) < (float) $at) { usleep(200); }
$r = (new Tournament())->AddParticipant(["Token" => $token, "TournamentId" => (int) $tid, "BracketId" => (int) $bid, "Alias" => $name,
    "UnitId" => 0, "ParkId" => 0, "KingdomId" => 0, "MundaneId" => 0, "Members" => [["MundaneId" => (int) $mid]]]);
echo json_encode(["ok" => (int) ($r["Status"] ?? 1) === 0, "pid" => (int) ($r["Detail"]["ParticipantId"] ?? 0)]), "\n";
');
        $lost = [];
        $saved = 0;
        try {
            for ($i = 0; $i < 6; $i++) {
                $m1 = $this->fixture->addPlayer($this->park, "tn-l1a$i")['mundane_id'];
                $m2 = $this->fixture->addPlayer($this->park, "tn-l1b$i")['mundane_id'];
                $at = sprintf('%.4f', microtime(true) + 1.2);
                $kids = [];
                foreach ([[$this->tournament, $b1, $m1, "A$i"], [$t2, $b2, $m2, "B$i"]] as [$tid, $bid, $mid, $name]) {
                    $kids[] = $this->background(null, [$script, $this->token, (string) $tid, (string) $bid, $at, (string) $mid, $name]);
                }
                foreach ($kids as $k) {
                    $line = (string) fgets($k['out']);
                    $this->finish($k, $line);
                    $res = json_decode($line, true);
                    if (!is_array($res)) {
                        $this->fail('child failed: ' . $line);
                    }
                    if ($res['ok']) {
                        if ($this->fixture->count('participant', 'participant_id = ' . (int) $res['pid']) === 1) {
                            $saved++;
                        } else {
                            $lost[] = $res['pid'];
                        }
                    }
                }
            }
        } finally {
            @unlink($script);
        }
        $this->assertSame([], $lost, 'every add reported as saved is saved');
        $this->assertGreaterThan(0, $saved);
        // No orphans: every team row and team member row belongs to a live participant.
        foreach ([$this->tournament, $t2] as $tid) {
            $this->assertSame(0, $this->fixture->count('participant_teams', "tournament_id = $tid AND participant_id NOT IN (SELECT participant_id FROM " . DB_PREFIX . "participant)"));
            $this->assertSame(0, $this->fixture->count('participant_team_members', "tournament_id = $tid AND team_id NOT IN (SELECT team_id FROM " . DB_PREFIX . "participant_teams)"));
        }
    }

    // ── TD3a ─────────────────────────────────────────────────────────────────

    public function testCopyingATeamBracketKeepsEveryTeamAndRoster(): void
    {
        $b = $this->addBracket('single', 'team');
        for ($i = 1; $i <= 3; $i++) {
            $m1 = $this->fixture->addPlayer($this->park, "tn-cp{$i}a")['mundane_id'];
            $m2 = $this->fixture->addPlayer($this->park, "tn-cp{$i}b")['mundane_id'];
            $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => "Team $i", 'MundaneId' => 0, 'Members' => [['MundaneId' => $m1], ['MundaneId' => $m2]]]);
        }
        $copy = (int) $this->ok('AddBracket', ['CopyOfId' => $b])['Detail'];
        $this->assertSame(3, $this->fixture->count('participant', "bracket_id = $copy"));
        $this->assertSame(3, $this->fixture->count('participant_teams', "bracket_id = $copy"), 'every team record is copied');
        $this->assertSame(6, $this->fixture->count('participant_team_members', "team_id IN (SELECT team_id FROM " . DB_PREFIX . "participant_teams WHERE bracket_id = $copy)"), 'with its roster');
        $src = $this->fixture->pdo()->query('SELECT team_number FROM ' . DB_PREFIX . "participant_teams WHERE bracket_id = $b ORDER BY team_number")->fetchAll(PDO::FETCH_COLUMN);
        $dst = $this->fixture->pdo()->query('SELECT team_number FROM ' . DB_PREFIX . "participant_teams WHERE bracket_id = $copy ORDER BY team_number")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame($src, $dst, 'the copy keeps the tournament team numbers');
    }

    public function testPoolsToBracketsCarriesEveryTeamAndRoster(): void
    {
        $b = $this->addBracket('round-robin', 'team');
        for ($i = 1; $i <= 3; $i++) {
            $m1 = $this->fixture->addPlayer($this->park, "tn-pt{$i}a")['mundane_id'];
            $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => "Team $i", 'MundaneId' => 0, 'Members' => [['MundaneId' => $m1]]]);
        }
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->playOut($b);
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        if ($this->bracketStatus($b) !== 'finalized') {
            $this->ok('DeclineRoundRobinTiebreaker', ['BracketId' => $b]);
        }
        $new = (int) $this->ok('PoolsToBracket', ['BracketId' => $b, 'Method' => 'single', 'TopX' => 3, 'SeedMethod' => 'standing'])['Detail'];
        $this->assertSame(3, $this->fixture->count('participant_teams', "bracket_id = $new"), 'every promoted team keeps its record');
        $this->assertSame(3, $this->fixture->count('participant_team_members', "team_id IN (SELECT team_id FROM " . DB_PREFIX . "participant_teams WHERE bracket_id = $new)"));
    }

    // ── TD2 ──────────────────────────────────────────────────────────────────

    public function testPoolsToBracketsLeavesOutAFighterWithdrawnOnTheRoster(): void
    {
        $b = $this->addBracket('round-robin');
        ['A' => $a, 'B' => $bb, 'C' => $c, 'D' => $d] = $this->fighters($b, ['A', 'B', 'C', 'D']);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->beat($b, $a, $bb);
        $this->beat($b, $a, $c);
        $this->beat($b, $a, $d);
        $this->beat($b, $bb, $c);
        $this->beat($b, $bb, $d);
        $this->beat($b, $c, $d);
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $num = (int) $this->fixture->value('participant', 'participant_number', 'participant_id = ' . $bb);
        $this->ok('UpdateRegistrationStatus', ['ParticipantNumber' => $num, 'Status' => 'withdrawn']);

        $r = $this->ok('PoolsToBracket', ['BracketId' => $b, 'Method' => 'single', 'TopX' => 2, 'SeedMethod' => 'standing']);
        $new = (int) $r['Detail'];
        $aliases = $this->fixture->pdo()->query('SELECT alias FROM ' . DB_PREFIX . "participant WHERE bracket_id = $new ORDER BY seed")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['A', 'C'], $aliases, 'B withdrew from the event: C moves up');
        $this->assertSame([['ParticipantId' => $bb, 'Name' => 'B', 'Reason' => 'withdrawn']], $r['LeftOut']);
    }

    // ── L1 audit: every write moved into the checked transaction still works ──────

    public function testRosterAndSetupWritesStillSaveInTheCheckedTransaction(): void
    {
        $p1 = $this->fixture->addPlayer($this->park, 'tn-w1')['mundane_id'];
        $p2 = $this->fixture->addPlayer($this->park, 'tn-w2')['mundane_id'];
        $p3 = $this->fixture->addPlayer($this->park, 'tn-w3')['mundane_id'];
        $reeve = $this->fixture->addPlayer($this->park, 'tn-w4')['mundane_id'];

        $this->ok('UpdateTournament', ['Name' => 'Integrity Open', 'Description' => 'd', 'Url' => '', 'When' => date('Y-m-d H:i:s', strtotime('+3 days')),
            'ParkId' => $this->park, 'KingdomId' => $this->kingdom]);
        $this->assertSame('Integrity Open', (string) $this->fixture->value('tournament', 'name', 'tournament_id = ' . $this->tournament));

        // Individual roster -> bracket and back.
        $ind = $this->addBracket('single');
        $n1 = (int) $this->ok('RegisterParticipant', ['MundaneId' => $p1, 'Alias' => ''])['Detail']['ParticipantNumber'];
        $n2 = (int) $this->ok('RegisterParticipant', ['MundaneId' => 0, 'Alias' => 'Walk In'])['Detail']['ParticipantNumber'];
        $as = $this->ok('AssignToBracket', ['BracketId' => $ind, 'ParticipantNumbers' => [$n1, $n2]]);
        $this->assertCount(2, $as['Detail']['Assigned']);
        $this->assertSame(1, $this->fixture->count('participant_mundane', "bracket_id = $ind AND mundane_id = $p1"));
        $this->ok('UnassignFromBracket', ['BracketId' => $ind, 'ParticipantNumbers' => [$n2]]);
        $this->assertSame(1, $this->fixture->count('participant', "bracket_id = $ind"));
        $pid = (int) $as['Detail']['Assigned'][0]['ParticipantId'];
        $this->ok('UpdateAlias', ['BracketId' => $ind, 'ParticipantId' => $pid, 'Alias' => 'Renamed']);
        $this->assertSame(2, $this->fixture->count('participant', "tournament_id = {$this->tournament} AND participant_number = $n1 AND alias = 'Renamed'"));
        $this->ok('RemoveParticipant', ['ParticipantId' => $pid]);
        $this->assertSame(0, $this->fixture->count('participant', "bracket_id = $ind"));
        $this->ok('RemoveRegistrant', ['ParticipantNumber' => $n2]);
        $this->assertSame(0, $this->fixture->count('participant', "tournament_id = {$this->tournament} AND participant_number = $n2"));

        // Teams: register, edit, assign, unassign, remove; one player one team still refused.
        $tb = $this->addBracket('single', 'team');
        $t = $this->ok('RegisterTeam', ['Name' => 'Blue', 'Members' => [['MundaneId' => $p2]]])['Detail'];
        $this->refused('RegisterTeam', ['Name' => 'Red', 'Members' => [['MundaneId' => $p2]]]);
        $this->assertSame(0, $this->fixture->count('participant_teams', "tournament_id = {$this->tournament} AND name = 'Red'"), 'a refused team leaves nothing behind');
        $this->ok('UpdateTeam', ['TeamNumber' => $t['TeamNumber'], 'Name' => 'Blue Two', 'Members' => [['MundaneId' => $p2], ['MundaneId' => $p3]]]);
        $at = $this->ok('AssignTeamToBracket', ['BracketId' => $tb, 'TeamNumbers' => [$t['TeamNumber']]]);
        $this->assertCount(1, $at['Detail']['Assigned']);
        $this->assertSame(2, $this->fixture->count('participant_team_members', 'team_id = ' . (int) $at['Detail']['Assigned'][0]['TeamId']));
        $this->ok('UnassignTeamFromBracket', ['BracketId' => $tb, 'TeamNumbers' => [$t['TeamNumber']]]);
        $this->assertSame(0, $this->fixture->count('participant_teams', "bracket_id = $tb"));
        $this->ok('RemoveRegisteredTeam', ['TeamNumber' => $t['TeamNumber']]);
        $this->assertSame(0, $this->fixture->count('participant_teams', "tournament_id = {$this->tournament}"));

        // Quick bracket placement.
        $qb = (int) $this->ok('CreateQuickBracket', ['Method' => 'single', 'DrawSize' => 4])['Detail'];
        $this->ok('QuickPlace', ['BracketId' => $qb, 'Seed' => 1, 'MundaneId' => 0, 'Alias' => 'Quick One']);
        $this->refused('QuickPlace', ['BracketId' => $qb, 'Seed' => 1, 'MundaneId' => 0, 'Alias' => 'Quick Two']);
        $this->assertSame(1, $this->fixture->count('participant', "bracket_id = $qb"));

        // Reeves.
        $this->ok('AddReeve', ['MundaneId' => $reeve, 'Role' => 'bracket_runner']);
        $this->assertSame(1, $this->fixture->count('tournament_reeve', "tournament_id = {$this->tournament} AND mundane_id = $reeve"));
        $this->ok('RemoveReeve', ['MundaneId' => $reeve]);
        $this->assertSame(0, $this->fixture->count('tournament_reeve', "tournament_id = {$this->tournament}"));

        // Delete a whole tournament.
        $gone = $this->fixture->addTournament($this->kingdom, $this->park, date('Y-m-d H:i:s', strtotime('+2 days')));
        $this->extraTournaments[] = $gone;
        $gb = (int) (new Tournament())->AddBracket(['Token' => $this->token, 'TournamentId' => $gone, 'Style' => 'Single Sword', 'StyleNote' => '',
            'Method' => 'single', 'Rings' => 1, 'Participants' => 'individual', 'Seeding' => 'manual', 'DurationMinutes' => 0, 'BestOf' => 1])['Detail'];
        (new Tournament())->AddParticipant(['Token' => $this->token, 'TournamentId' => $gone, 'BracketId' => $gb, 'Alias' => 'X', 'MundaneId' => 0]);
        $d = (new Tournament())->DeleteTournament(['Token' => $this->token, 'TournamentId' => $gone]);
        $this->assertSame(0, (int) $d['Status'], json_encode($d));
        $this->assertSame(0, $this->fixture->count('tournament', 'tournament_id = ' . $gone));
        $this->assertSame(0, $this->fixture->count('participant', 'tournament_id = ' . $gone));
        $this->assertSame(0, $this->fixture->count('bracket', 'tournament_id = ' . $gone));
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /**
     * Starts `php -r $code` (or `php $args...`) in the background.
     * @return array{proc: resource, out: resource}
     */
    private function background(?string $code, array $args = []): array
    {
        $cmd = $code !== null ? [PHP_BINARY, '-r', $code] : array_merge([PHP_BINARY, '-d', 'display_errors=stderr'], $args);
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc);

        return ['proc' => $proc, 'out' => $pipes[1], 'err' => $pipes[2]];
    }

    private function finish(array $child, string $seen = ''): void
    {
        $out = stream_get_contents($child['out']);
        $err = stream_get_contents($child['err']);
        $code = proc_close($child['proc']);
        $this->assertSame(0, $code, 'background process failed: ' . $seen . $out . $err);
    }
}
