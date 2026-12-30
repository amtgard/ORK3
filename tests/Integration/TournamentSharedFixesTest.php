<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/TournamentHarness.php';

use PHPUnit\Framework\TestCase;

/**
 * Points and shared-layer fixes:
 *  - a lone "." is not a score;
 *  - a withdrawn fighter's scores are locked (kept, not changed);
 *  - a late entrant joins a running Points bracket with empty scores;
 *  - a late entrant joins a running Swiss from the next unpaired round, byes stay fair;
 *  - setup changes advance the realtime change feed;
 *  - a duplicate add says the fighter is already in the bracket;
 *  - a full Quick draw takes one more fighter;
 *  - only scope editors may delete a tournament (organizer reeves may not);
 *  - an alias-only entrant can be linked to an ORK player;
 *  - renaming to a name another entrant uses is refused;
 *  - team adds keep the team name on the bracket team row; a repeat team add names the bracket.
 */
final class TournamentSharedFixesTest extends TestCase
{
    use TournamentHarness;

    private int $admin = 0;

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
        $this->admin      = $this->fixture->addOrkAdmin($this->park);
        $this->token      = $this->fixture->addSession($this->admin);
        $this->tournament = $this->fixture->addTournament($this->kingdom, $this->park, date('Y-m-d H:i:s', strtotime('+2 days')));
    }

    /** @param array<string, mixed> $req */
    private function call(string $method, array $req, ?string $token = null): array
    {
        return (new Tournament())->$method($req + ['Token' => $token ?? $this->token, 'TournamentId' => $this->tournament]);
    }

    private function add(int $bracket, string $alias, int $mundane = 0): array
    {
        return $this->call('AddParticipant', ['BracketId' => $bracket, 'Alias' => $alias, 'MundaneId' => $mundane]);
    }

    /** @return array<string, int> alias => participant id, seeded in the order given */
    private function fighters(int $bracket, array $aliases): array
    {
        $p = [];
        foreach ($aliases as $alias) {
            $r = $this->add($bracket, $alias);
            $this->assertSame(0, (int) $r['Status'], json_encode($r));
            $p[$alias] = (int) $r['Detail']['ParticipantId'];
        }
        $this->ok('ReorderSeeds', ['BracketId' => $bracket, 'Order' => array_values($p)]);

        return $p;
    }

    /** Live (not voided) winners-side rows of one round. @return list<array<string, mixed>> */
    private function round(int $bracket, int $round): array
    {
        return array_values(array_filter($this->matchList($bracket), fn ($m) => $m['BracketSide'] === 'winners'
            && (int) $m['Round'] === $round && !(int) $m['Voided'] && ((int) $m['Participant1Id'] > 0 || (int) $m['Participant2Id'] > 0)));
    }

    private function win(array $m): void
    {
        $this->ok('PostMatchResult', [
            'MatchId' => $m['MatchId'], 'Result' => '1-wins', 'Bouts' => '[]',
            'Participant1Id' => $m['Participant1Id'], 'Participant2Id' => $m['Participant2Id'],
        ]);
    }

    /** Fights every open two-sided match of a round (fighter 1 wins). */
    private function finishRound(int $bracket, int $round): void
    {
        foreach ($this->round($bracket, $round) as $m) {
            if ((int) $m['Participant1Id'] > 0 && (int) $m['Participant2Id'] > 0 && (string) $m['Result'] === '') {
                $this->win($m);
            }
        }
    }

    private function seq(): int
    {
        return (int) $this->fixture->value('tournament_seq', 'last_seq', 'tournament_id = ' . $this->tournament);
    }

    private function inRound(int $bracket, int $round, int $pid): ?array
    {
        foreach ($this->round($bracket, $round) as $m) {
            if ((int) $m['Participant1Id'] === $pid || (int) $m['Participant2Id'] === $pid) {
                return $m;
            }
        }

        return null;
    }

    // ---- Points ----------------------------------------------------------

    private function pointsBracket(string $mode = 'open'): array
    {
        $b = $this->addBracket('points', ['PointRounds' => 3, 'PointMode' => $mode, 'PointScale' => $mode === 'fixed' ? '5,3,1,0' : '']);
        $p = $this->fighters($b, ['Ann', 'Ben', 'Cat']);
        $this->ok('GenerateMatches', ['BracketId' => $b]);

        return [$b, $p];
    }

    public function testALoneDotIsNotAScore(): void
    {
        [$b, $p] = $this->pointsBracket();
        foreach (['.', ' . ', ','] as $typed) {
            $r = $this->refused('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $p['Ann'], 'Round' => 1, 'Points' => $typed]);
            $this->assertStringContainsString('Enter a number', self::text($r));
        }
        $this->assertSame(0, $this->fixture->count('point_score', "bracket_id = $b"), 'nothing saved');
        // ".5" and "5." still work.
        $this->ok('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $p['Ann'], 'Round' => 1, 'Points' => '.5']);
        $this->ok('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $p['Ann'], 'Round' => 2, 'Points' => '5.']);
    }

    public function testWithdrawnFightersScoresAreLockedAndKept(): void
    {
        [$b, $p] = $this->pointsBracket();
        $this->ok('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $p['Ben'], 'Round' => 1, 'Points' => '4']);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p['Ben'], 'Status' => 'withdrawn']);

        $r = $this->refused('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $p['Ben'], 'Round' => 2, 'Points' => '7']);
        $this->assertStringContainsString('withdrawn', strtolower(self::text($r)));
        $r = $this->refused('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $p['Ben'], 'Round' => 1, 'Points' => null]);
        $this->assertStringContainsString('withdrawn', strtolower(self::text($r)));

        $rows = (new Tournament())->GetPointStandings(['BracketId' => $b])['Detail'];
        $ben = array_values(array_filter($rows, fn ($r) => (int) $r['ParticipantId'] === $p['Ben']))[0];
        $this->assertSame('4.00', $ben['Total'], 'the score earned is kept');
        $this->assertTrue($ben['Placed'], 'a withdrawn fighter keeps the place earned');

        // Back to Active: scoring resumes.
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p['Ben'], 'Status' => 'active']);
        $this->ok('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $p['Ben'], 'Round' => 2, 'Points' => '7']);
    }

    public function testLateEntrantJoinsARunningPointsBracket(): void
    {
        [$b, $p] = $this->pointsBracket();
        $this->ok('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $p['Ann'], 'Round' => 1, 'Points' => '3']);

        $r = $this->add($b, 'Dee');
        $this->assertSame(0, (int) $r['Status'], json_encode($r));
        $dee = (int) $r['Detail']['ParticipantId'];
        $this->assertSame(4, (int) $r['Detail']['ParticipantNumber'], 'next roster number');

        $rows = (new Tournament())->GetPointStandings(['BracketId' => $b])['Detail'];
        $row = array_values(array_filter($rows, fn ($r) => (int) $r['ParticipantId'] === $dee))[0];
        $this->assertSame([null, null, null], $row['RoundScores'], 'empty score cells');
        $this->assertFalse($row['Placed']);
        $seeds = (int) $this->fixture->pdo()->query('SELECT MAX(seed) FROM ' . DB_PREFIX . "participant WHERE bracket_id = $b AND participant_id <> $dee")->fetchColumn();
        $this->assertSame($seeds + 1, (int) $this->fixture->value('participant', 'seed', "participant_id = $dee"), 'seeded last');

        $this->ok('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $dee, 'Round' => 1, 'Points' => '2']);
        $this->assertSame(0, (int) $this->call('GetPointStandings', ['BracketId' => $b])['Status']);

        // A finished points bracket takes nobody new.
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $r = $this->add($b, 'Eve');
        $this->assertNotSame(0, (int) $r['Status']);
    }

    public function testRunningEliminationBracketStillRefusesLateEntrants(): void
    {
        $b = $this->addBracket('single');
        $this->fighters($b, ['Ann', 'Ben', 'Cat', 'Dee']);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $r = $this->add($b, 'Eve');
        $this->assertNotSame(0, (int) $r['Status']);
        $this->assertStringContainsString('setup', self::text($r));
    }

    public function testSetupAndUnscoredPointsAreNotNoContest(): void
    {
        // The No-contest wording is for every fighter disqualified only; the template reads
        // these standings rows. Setup / unscored rows are unplaced but not disqualified.
        $b = $this->addBracket('points', ['PointRounds' => 2, 'PointMode' => 'open', 'PointScale' => '']);
        $this->fighters($b, ['Ann', 'Ben']);
        $rows = (new Tournament())->GetPointStandings(['BracketId' => $b])['Detail'];
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertFalse($row['Placed']);
            $this->assertSame('active', $row['Status']);
        }
    }

    // ---- Swiss late entrants --------------------------------------------

    private function swiss(int $n, int $rounds): array
    {
        $b = $this->addBracket('swiss', ['Rings' => $rounds]);
        $names = [];
        for ($i = 1; $i <= $n; $i++) {
            $names[] = 'S' . $i;
        }
        $p = $this->fighters($b, $names);
        $this->ok('GenerateMatches', ['BracketId' => $b]);

        return [$b, $p];
    }

    public function testSwissLateEntrantTakesTheRoundOneByeSeat(): void
    {
        [$b, $p] = $this->swiss(5, 3);
        $bye = null;
        foreach ($this->round($b, 1) as $m) {
            if ((int) $m['Participant2Id'] === 0) {
                $bye = (int) $m['Participant1Id'];
            }
        }
        $this->assertSame($p['S5'], $bye, 'lowest seed has the bye');

        $r = $this->add($b, 'Late');
        $this->assertSame(0, (int) $r['Status'], json_encode($r));
        $late = (int) $r['Detail']['ParticipantId'];
        $this->assertStringContainsString('round 1', (string) ($r['Detail']['Note'] ?? ''));
        $m = $this->inRound($b, 1, $late);
        $this->assertNotNull($m, 'paired in round 1');
        $this->assertSame([$p['S5'], $late], [(int) $m['Participant1Id'], (int) $m['Participant2Id']]);
        $this->assertSame('', (string) $m['Result'], 'a real match now, not a bye win');
    }

    public function testSwissLateEntrantAgainstAWithdrawnByeHolderWinsTheWalkoverAtOnce(): void
    {
        [$b, $p] = $this->swiss(5, 3);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p['S5'], 'Status' => 'withdrawn']);
        $r = $this->add($b, 'Late');
        $this->assertSame(0, (int) $r['Status'], json_encode($r));
        $late = (int) $r['Detail']['ParticipantId'];
        $m = $this->inRound($b, 1, $late);
        $this->assertNotNull($m);
        $this->assertSame('2-wins', (string) $m['Result'], 'the late entrant wins the walkover at once: ' . json_encode($m));
        $this->assertStringContainsString('walkover', (string) $r['Detail']['Note']);
    }

    public function testSwissLateEntrantBetweenRoundsIsPairedInTheNextRoundWithoutTheBye(): void
    {
        [$b, $p] = $this->swiss(4, 3);
        $this->finishRound($b, 1);
        $this->assertCount(2, $this->round($b, 2), 'round 2 paired');

        $r = $this->add($b, 'Late');
        $this->assertSame(0, (int) $r['Status'], json_encode($r));
        $late = (int) $r['Detail']['ParticipantId'];
        $this->assertStringContainsString('round 2', (string) ($r['Detail']['Note'] ?? ''));

        $m = $this->inRound($b, 2, $late);
        $this->assertNotNull($m, 'paired in round 2');
        $this->assertTrue((int) $m['Participant1Id'] > 0 && (int) $m['Participant2Id'] > 0, 'a real match: the missed round counts as their bye');
        $byes = array_filter($this->round($b, 2), fn ($x) => (int) $x['Participant2Id'] === 0 || (int) $x['Participant1Id'] === 0);
        $this->assertCount(1, $byes, 'five fighters: one bye, to someone who was there for round 1');
        $this->assertSame('active', (string) $this->fixture->value('bracket', 'status', "bracket_id = $b"));
    }

    public function testSwissLateEntrantMidRoundJoinsFromTheNextRound(): void
    {
        [$b, $p] = $this->swiss(4, 3);
        $r1 = $this->round($b, 1);
        $this->win($r1[0]);

        $r = $this->add($b, 'Late');
        $this->assertSame(0, (int) $r['Status'], json_encode($r));
        $late = (int) $r['Detail']['ParticipantId'];
        $this->assertStringContainsString('round 2', (string) ($r['Detail']['Note'] ?? ''));
        $this->assertNull($this->inRound($b, 1, $late), 'not dropped into a round already under way');
        $this->assertSame('', (string) $this->round($b, 1)[1]['Result'], 'the open round-1 match is untouched');

        $this->finishRound($b, 1);
        $m = $this->inRound($b, 2, $late);
        $this->assertNotNull($m, 'paired once round 1 finished');
        $this->assertTrue((int) $m['Participant1Id'] > 0 && (int) $m['Participant2Id'] > 0, 'not handed the bye');
    }

    public function testSwissLateEntrantRefusedOnceTheLastRoundIsUnderWay(): void
    {
        [$b, $p] = $this->swiss(4, 2);
        $this->finishRound($b, 1);
        $this->win($this->round($b, 2)[0]);
        $r = $this->add($b, 'Late');
        $this->assertNotSame(0, (int) $r['Status']);
        $this->assertStringContainsString('last round', strtolower(self::text($r)));
        $this->assertSame(0, $this->fixture->count('participant', "bracket_id = $b AND alias = 'Late'"), 'nothing left behind');
    }

    // ---- Shared ------------------------------------------------------------

    public function testDuplicateAddSaysAlreadyInThisBracket(): void
    {
        $b = $this->addBracket('single');
        $player = $this->fixture->addPlayer($this->park, 'dupe');
        $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => 'Carl', 'MundaneId' => 0]);
        $r = $this->add($b, 'Carl');
        $this->assertNotSame(0, (int) $r['Status']);
        $this->assertStringContainsString('already in this bracket', self::text($r));
        $this->assertStringNotContainsString('sql_mode', self::text($r));

        $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => 'Pat', 'MundaneId' => $player['mundane_id']]);
        $r = $this->add($b, 'Pat again', $player['mundane_id']);
        $this->assertStringContainsString('already in this bracket', self::text($r));
        $this->assertSame(2, $this->fixture->count('participant', "bracket_id = $b"));
    }

    public function testUnlinkedNameNextToALinkedPlayerOfThatNameIsRefused(): void
    {
        $b = $this->addBracket('single');
        $pl = $this->fixture->addPlayer($this->park, 'samename')['mundane_id'];
        $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => 'Ann', 'MundaneId' => $pl]);
        $r = $this->add($b, 'Ann');
        $this->assertNotSame(0, (int) $r['Status']);
        $this->assertStringContainsString('#1', self::text($r));
        // Two different linked players may share a name.
        $pl2 = $this->fixture->addPlayer($this->park, 'samename2')['mundane_id'];
        $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => 'Ann', 'MundaneId' => $pl2]);
    }

    public function testAddingToAFinishedPointsOrSwissBracketSaysWhy(): void
    {
        [$b, $p] = $this->pointsBracket();
        $this->ok('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $p['Ann'], 'Round' => 1, 'Points' => '3']);
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $r = $this->add($b, 'Eve');
        $this->assertNotSame(0, (int) $r['Status']);
        $this->assertStringNotContainsString('setup', self::text($r));
        $this->assertStringContainsString('Reopen', self::text($r));

        [$s] = $this->swiss(2, 1);
        $this->finishRound($s, 1);
        $this->assertSame('complete', (string) $this->fixture->value('bracket', 'status', "bracket_id = $s"));
        $r = $this->add($s, 'Eve');
        $this->assertStringContainsString('no matches', self::text($r));
    }

    public function testTeamAddKeepsTheTeamNameAndARepeatNamesTheBracket(): void
    {
        $b = $this->addBracket('round-robin', ['Participants' => 'team']);
        $m1 = $this->fixture->addPlayer($this->park, 'tm1')['mundane_id'];
        $m2 = $this->fixture->addPlayer($this->park, 'tm2')['mundane_id'];
        $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => 'Red Team', 'MundaneId' => 0, 'Members' => [['MundaneId' => $m1], ['MundaneId' => $m2]]]);
        $this->assertSame('Red Team', (string) $this->fixture->value('participant_teams', 'name', "bracket_id = $b"));

        $r = $this->call('AddParticipant', ['BracketId' => $b, 'Alias' => 'Red Team', 'MundaneId' => 0, 'Members' => [['MundaneId' => $m1], ['MundaneId' => $m2]]]);
        $this->assertNotSame(0, (int) $r['Status']);
        $this->assertStringContainsString('already in this bracket', self::text($r));
        $this->assertStringNotContainsString('another team', self::text($r));

        // Copy bracket carries the good name.
        $copy = (int) $this->ok('AddBracket', ['CopyOfId' => $b])['Detail'];
        $this->assertSame('Red Team', (string) $this->fixture->value('participant_teams', 'name', "bracket_id = $copy"));
    }

    public function testRenameToANameAnotherEntrantUsesIsRefused(): void
    {
        $b = $this->addBracket('single');
        $p = $this->fighters($b, ['Ann', 'Ben']);
        $r = $this->refused('UpdateAlias', ['BracketId' => $b, 'ParticipantId' => $p['Ben'], 'Alias' => 'Ann']);
        $this->assertStringContainsString('#1', self::text($r));
        $r = $this->refused('UpdateAlias', ['BracketId' => $b, 'ParticipantId' => $p['Ben'], 'Alias' => 'ann ']);
        $this->assertSame('Ben', (string) $this->fixture->value('participant', 'alias', 'participant_id = ' . $p['Ben']));
        // Renaming to your own name (different case) is fine.
        $this->ok('UpdateAlias', ['BracketId' => $b, 'ParticipantId' => $p['Ben'], 'Alias' => 'BEN']);
    }

    public function testAliasOnlyEntrantCanBeLinkedToAPlayer(): void
    {
        $b1 = $this->addBracket('single');
        $b2 = $this->addBracket('points', ['PointRounds' => 2, 'PointMode' => 'open', 'PointScale' => '']);
        $this->ok('AddParticipant', ['BracketId' => $b1, 'Alias' => 'Walkup', 'MundaneId' => 0]);
        $this->ok('AssignToBracket', ['BracketId' => $b2, 'ParticipantNumbers' => [1]]);
        $player = $this->fixture->addPlayer($this->park, 'linkme');
        $mid = $player['mundane_id'];

        $r = $this->ok('LinkRegistrant', ['ParticipantNumber' => 1, 'MundaneId' => $mid]);
        $this->assertSame(3, $this->fixture->count('participant_mundane', "tournament_id = {$this->tournament} AND mundane_id = $mid"), 'registration and both bracket rows');
        $this->assertSame('Walkup', (string) $this->fixture->value('participant', 'alias', "tournament_id = {$this->tournament} AND bracket_id IS NULL AND participant_number = 1"), 'the name stays');
        $regs = (new Tournament())->GetRegistrants(['TournamentId' => $this->tournament, 'Token' => $this->token])['Detail'];
        $this->assertSame($mid, (int) $regs[0]['MundaneId']);

        // Already linked, or the player is already on the roster: refused.
        $this->refused('LinkRegistrant', ['ParticipantNumber' => 1, 'MundaneId' => $mid]);
        $this->ok('AddParticipant', ['BracketId' => $b1, 'Alias' => 'Other', 'MundaneId' => 0]);
        $r = $this->refused('LinkRegistrant', ['ParticipantNumber' => 2, 'MundaneId' => $mid]);
        $this->assertStringContainsString('#1', self::text($r));

        // A Legend is not linked.
        $legend = $this->fixture->addPlayer($this->park, 'legend', 2020)['mundane_id'];
        $this->refused('LinkRegistrant', ['ParticipantNumber' => 2, 'MundaneId' => $legend]);
    }

    public function testFullQuickDrawTakesOneMoreFighter(): void
    {
        $b = (int) $this->ok('CreateQuickBracket', ['Method' => 'single', 'DrawSize' => 4])['Detail'];
        for ($s = 1; $s <= 4; $s++) {
            $this->ok('QuickPlace', ['BracketId' => $b, 'Seed' => $s, 'Alias' => 'Q' . $s]);
        }
        $this->ok('QuickPlace', ['BracketId' => $b, 'Seed' => 5, 'Alias' => 'Q5']);
        $this->refused('QuickPlace', ['BracketId' => $b, 'Seed' => 7, 'Alias' => 'Q7']);
        $this->ok('QuickPlace', ['BracketId' => $b, 'Seed' => 6, 'Alias' => 'Q6']);
        $this->ok('StartQuickBracket', ['BracketId' => $b]);
        $this->assertSame(6, $this->fixture->count('participant', "bracket_id = $b"));
    }

    public function testSetupChangesAdvanceTheChangeFeed(): void
    {
        $steps = [];
        $s0 = $this->seq();
        $b = $this->addBracket('single');
        $steps['AddBracket'] = [$s0, $this->seq()];
        $s0 = $this->seq();
        $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => 'Ann', 'MundaneId' => 0]);
        $steps['AddParticipant'] = [$s0, $this->seq()];
        $s0 = $this->seq();
        $this->ok('RegisterParticipant', ['Alias' => 'Ben', 'MundaneId' => 0]);
        $steps['RegisterParticipant'] = [$s0, $this->seq()];
        $s0 = $this->seq();
        $this->ok('AssignToBracket', ['BracketId' => $b, 'ParticipantNumbers' => [2]]);
        $steps['AssignToBracket'] = [$s0, $this->seq()];
        $s0 = $this->seq();
        $this->ok('UnassignFromBracket', ['BracketId' => $b, 'ParticipantNumbers' => [2]]);
        $steps['UnassignFromBracket'] = [$s0, $this->seq()];
        $s0 = $this->seq();
        $this->ok('RemoveRegistrant', ['ParticipantNumber' => 2]);
        $steps['RemoveRegistrant'] = [$s0, $this->seq()];
        $m = $this->fixture->addPlayer($this->park, 'rt')['mundane_id'];
        $s0 = $this->seq();
        $t = $this->ok('RegisterTeam', ['Name' => 'Blue', 'Members' => [['MundaneId' => $m]]]);
        $steps['RegisterTeam'] = [$s0, $this->seq()];
        $s0 = $this->seq();
        $this->ok('UpdateTeam', ['TeamNumber' => (int) $t['Detail']['TeamNumber'], 'Name' => 'Bluer', 'Members' => [['MundaneId' => $m]]]);
        $steps['UpdateTeam'] = [$s0, $this->seq()];
        $s0 = $this->seq();
        $this->ok('SaveStandingsPoints', ['Points' => [5, 3, 1, 0, 0, 0, 0, 0]]);
        $steps['SaveStandingsPoints'] = [$s0, $this->seq()];
        $s0 = $this->seq();
        $this->ok('CreateQuickBracket', ['Method' => 'single', 'DrawSize' => 4]);
        $steps['CreateQuickBracket'] = [$s0, $this->seq()];
        foreach ($steps as $what => [$before, $after]) {
            $this->assertGreaterThan($before, $after, $what . ' emits a change event');
        }
        $types = [];
        $r = (new Tournament())->GetChanges(['TournamentId' => $this->tournament, 'Since' => 0]);
        foreach ($r['Detail']['Events'] as $ev) {
            $types[$ev['Type']] = true;
        }
        $this->assertArrayHasKey('bracket_added', $types);
        $this->assertArrayHasKey('roster_changed', $types);
        $this->assertArrayHasKey('standings_points', $types);
    }

    /**
     * A retried assign (the first attempt hits a lock wait timeout after its rows were
     * written, then rolls back) reports only the rows the committed attempt wrote.
     */
    public function testARetriedAssignReportsOnlyTheCommittedRows(): void
    {
        $b = $this->addBracket('single');
        $this->ok('RegisterParticipant', ['Alias' => 'Ann', 'MundaneId' => 0]);
        $this->ok('RegisterParticipant', ['Alias' => 'Ben', 'MundaneId' => 0]);
        $tb = $this->addBracket('single', ['Participants' => 'team']);
        $m = $this->fixture->addPlayer($this->park, 'rtry')['mundane_id'];
        $this->ok('RegisterTeam', ['Name' => 'Blue', 'Members' => [['MundaneId' => $m]]]);
        $this->assertGreaterThan(0, $this->seq());

        foreach ([
            ['AssignToBracket', ['BracketId' => $b, 'ParticipantNumbers' => [1, 2]], 'ParticipantNumber', [1, 2]],
            ['AssignTeamToBracket', ['BracketId' => $tb, 'TeamNumbers' => [1]], 'TeamNumber', [1]],
        ] as [$method, $req, $key, $want]) {
            $r = $this->withSeqRowLocked(fn () => $this->call($method, $req));
            $this->assertSame(0, (int) $r['Status'], $method . ': ' . json_encode($r));
            $got = array_map(fn ($a) => (int) $a[$key], $r['Detail']['Assigned']);
            $this->assertSame($want, $got, $method . ' lists only the committed rows: ' . json_encode($r['Detail']));
            $bid = (int) $req['BracketId'];
            foreach ($r['Detail']['Assigned'] as $a) {
                $this->assertSame(1, $this->fixture->count('participant', 'participant_id = ' . (int) $a['ParticipantId'] . " AND bracket_id = $bid"), 'reported id exists');
            }
        }
        $ev = $this->fixture->pdo()->query('SELECT payload FROM ' . DB_PREFIX . "tournament_event WHERE tournament_id = {$this->tournament} AND bracket_id = $b AND type = 'roster_changed' ORDER BY seq DESC LIMIT 1")->fetchColumn();
        $this->assertSame(2, (int) json_decode((string) $ev, true)['assigned'], 'the event counts the committed rows');
    }

    /** Runs $fn while another connection holds the change-feed row for ~1.5 s (app lock wait 1 s: one retry). */
    private function withSeqRowLocked(callable $fn): array
    {
        $db = (new ReflectionProperty(Ork3::class, 'db'))->getValue(new Tournament());
        $db->query('SET SESSION innodb_lock_wait_timeout = 1');
        $code = sprintf(
            '$p = new PDO("mysql:host=%s;port=%d;dbname=%s", "%s", "%s"); $p->beginTransaction();'
            . ' $p->query("SELECT last_seq FROM %stournament_seq WHERE tournament_id = %d FOR UPDATE")->fetchAll();'
            . ' echo "locked\n"; usleep(1600000); $p->commit();',
            DB_HOSTNAME,
            DB_PORT,
            DB_DATABASE,
            DB_USERNAME,
            DB_PASSWORD,
            DB_PREFIX,
            $this->tournament
        );
        $proc = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        try {
            $this->assertSame("locked\n", fgets($pipes[1]));
            $t0 = microtime(true);
            $r = $fn();
            $this->assertGreaterThan(0.9, microtime(true) - $t0, 'the first attempt waited for the lock and was retried');
        } finally {
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            proc_close($proc);
            $db->query('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }

        return $r;
    }

    public function testOnlyScopeEditorsMayDeleteTheTournament(): void
    {
        $access = (new Tournament())->GetViewerAccess(['Token' => $this->token, 'TournamentId' => $this->tournament])['Detail'];
        $this->assertTrue($access['CanDelete']);

        $org = $this->fixture->addPlayer($this->park, 'orgreeve')['mundane_id'];
        $this->ok('AddReeve', ['MundaneId' => $org, 'Role' => 'organizer']);
        $orgToken = $this->fixture->addSession($org);
        $access = (new Tournament())->GetViewerAccess(['Token' => $orgToken, 'TournamentId' => $this->tournament])['Detail'];
        $this->assertTrue($access['CanManage']);
        $this->assertFalse($access['CanDelete'], 'an organizer reeve manages but may not delete');
        $r = $this->call('DeleteTournament', [], $orgToken);
        $this->assertNotSame(0, (int) $r['Status']);
        $this->assertSame(1, $this->fixture->count('tournament', 'tournament_id = ' . $this->tournament));
    }

    // ---- Repairs -----------------------------------------------------------

    /** Another change sent under an ActionId already used is saved, so other screens must hear of it. */
    public function testAnIronmanCorrectionUnderAUsedActionIdIsStillLogged(): void
    {
        $b = $this->addBracket('ironman');
        $p = $this->fighters($b, ['Ann', 'Ben', 'Cat']);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->ok('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p['Ann'], 'RingNumber' => 1]);
        $mid = (int) $this->fixture->value('match', 'match_id', "bracket_id = $b AND result = '1-wins'");
        foreach ([[$p['Ann'], $p['Ben']], [$p['Ben'], $p['Cat']]] as $i => [$old, $new]) {
            $this->ok('CorrectIronmanFight', ['BracketId' => $b, 'MatchId' => $mid, 'WinnerId' => $new, 'SeenWinnerId' => $old, 'ActionId' => 'same-id']);
            $this->assertSame($i + 1, $this->fixture->count('tournament_event', "bracket_id = $b AND type = 'ironman_correct'"));
        }
    }

    /** A bracket stored without a status is in setup: its team can still be edited. */
    public function testATeamInABracketWithoutAStatusCanBeEdited(): void
    {
        $num = (int) $this->ok('RegisterTeam', ['Name' => 'Reds', 'Members' => [['MundaneId' => $this->fixture->addPlayer($this->park, 'red1')['mundane_id']]]])['Detail']['TeamNumber'];
        $b = $this->addBracket('single', ['Participants' => 'team']);
        $this->ok('AssignTeamToBracket', ['BracketId' => $b, 'TeamNumbers' => [$num]]);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "bracket SET status = '' WHERE bracket_id = $b");
        $new = (int) $this->fixture->addPlayer($this->park, 'red2')['mundane_id'];
        $r = $this->ok('UpdateTeam', ['TeamNumber' => $num, 'Name' => 'Reds', 'Members' => [['MundaneId' => $new]]]);
        $this->assertFalse($r['Detail']['RosterLocked']);
        $this->assertSame(1, $this->fixture->count('participant_mundane', "bracket_id = $b AND mundane_id = $new"), 'the bracket has the new roster');
    }

    /** The unbeaten finalist forfeiting the Grand Final is a first loss, like losing it. */
    public function testARematchCanBeAddedAfterAForfeitedGrandFinal(): void
    {
        [$b] = $this->grandFinal('1-forfeits');
        $open = $this->openMatches($b);
        $this->assertSame([['grand-final', 2]], array_map(fn ($m) => [$m['BracketSide'], (int) $m['Round']], $open));
        // Waived, reopened, then wanted after all.
        $this->ok('CompleteBracket', ['BracketId' => $b, 'WaiveReset' => 1]);
        $this->ok('ReopenBracket', ['BracketId' => $b]);
        $this->assertCount(0, $this->openMatches($b));
        $this->ok('CreateConfirmationMatch', ['BracketId' => $b]);
        $this->assertCount(1, $this->openMatches($b));
    }

    public function testNoRematchWhenTheUnbeatenFinalistWins(): void
    {
        [$b] = $this->grandFinal('2-forfeits');
        $this->ok('ReopenBracket', ['BracketId' => $b]);
        $this->refused('CreateConfirmationMatch', ['BracketId' => $b], 'Second Chance');
    }

    /** Double elimination of three, fought (fighter 1 wins) up to a Grand Final with this result. */
    private function grandFinal(string $result): array
    {
        $b = $this->addBracket('double');
        $p = $this->fighters($b, ['Ann', 'Ben', 'Cat']);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        for ($i = 0; $i < 9 && ($open = $this->openMatches($b)); $i++) {
            $m = $open[0];
            if ($m['BracketSide'] !== 'grand-final') {
                $this->win($m);
                continue;
            }
            $this->ok('PostMatchResult', ['MatchId' => $m['MatchId'], 'Result' => $result, 'Bouts' => '[]',
                'Participant1Id' => $m['Participant1Id'], 'Participant2Id' => $m['Participant2Id']]);
            break;
        }

        return [$b, $p];
    }
}
