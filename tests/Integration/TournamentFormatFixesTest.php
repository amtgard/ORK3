<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Round robin, Swiss, single and double elimination fixes (readiness assessment 2026-12-05):
 *  RR-F9        a tie the bouts contradict is refused;
 *  SE-F2/DE-F6  a best-of win must agree with its bouts (a win with no bouts stays allowed);
 *  RR-F3        a tiebreaker Reset the button offers is never refused by the server;
 *  RR-F5/TD-F4  a tie at the Pools to Brackets cut can be broken by a tiebreaker, then promoted;
 *  SW-F1        a Swiss can end after the current round;
 *  SW-F3        two withdrawals give the same next round whatever order they are clicked in;
 *  SW-F5        a running bracket refuses format changes instead of saying "updated";
 *  SE-F1        an automatic 3rd place result does not block a semifinal reset;
 *  DE-F1        new double brackets use the later-rematch drop mapping; old ones keep theirs;
 *  Swiss status after a status change removes the only thing left to play.
 */
final class TournamentFormatFixesTest extends TestCase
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
            $tid = $this->tournament;
            $pdo->exec('DELETE ptm FROM ' . DB_PREFIX . 'participant_team_members ptm JOIN ' . DB_PREFIX . 'participant_teams pt ON pt.team_id = ptm.team_id WHERE pt.tournament_id = ' . $tid);
            foreach (['participant_teams', 'match', 'tournament_event', 'tournament_seq', 'bracket'] as $table) {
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

    private function addBracket(string $method, array $extra = []): int
    {
        return (int) $this->ok('AddBracket', $extra + [
            'Style' => 'Single Sword', 'StyleNote' => '', 'Method' => $method, 'Rings' => 1,
            'Participants' => 'individual', 'Seeding' => 'manual', 'DurationMinutes' => 0, 'BestOf' => 1,
        ])['Detail'];
    }

    /** @return array<string, int> alias => participant id, seeded in the order given */
    private function fighters(int $bracket, array $aliases): array
    {
        $p = [];
        foreach ($aliases as $alias) {
            $p[$alias] = (int) $this->ok('AddParticipant', ['BracketId' => $bracket, 'Alias' => $alias, 'MundaneId' => 0])['Detail']['ParticipantId'];
        }
        $this->ok('ReorderSeeds', ['BracketId' => $bracket, 'Order' => array_values($p)]);

        return $p;
    }

    /** @return array<string, int> */
    private function seededBracket(string $method, int $n, array $extra = []): array
    {
        $b = $this->addBracket($method, $extra);
        $names = [];
        for ($i = 1; $i <= $n; $i++) {
            $names[] = 'F' . str_pad((string) $i, 2, '0', STR_PAD_LEFT);
        }

        return [$b, $this->fighters($b, $names)];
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

    private function post(array $m, string $result, array $bouts = []): array
    {
        return $this->call('PostMatchResult', [
            'MatchId' => $m['MatchId'], 'Result' => $result, 'Bouts' => json_encode($bouts),
            'Participant1Id' => $m['Participant1Id'], 'Participant2Id' => $m['Participant2Id'],
        ]);
    }

    private function beat(int $bracket, int $winner, int $loser, string $side = 'winners'): void
    {
        $m = $this->open($bracket, $winner, $loser, $side);
        $this->assertNotNull($m, "no open $side match $winner v $loser");
        $r = $this->post($m, ((int) $m['Participant1Id'] === $winner) ? '1-wins' : '2-wins');
        $this->assertSame(0, (int) $r['Status'], json_encode($r));
    }

    /** Records 1-wins on every open two-fighter match that $keep accepts, until none is left. */
    private function playOut(int $bracket, ?callable $skip = null): void
    {
        for ($guard = 0; $guard < 400; $guard++) {
            $next = null;
            foreach ($this->matchList($bracket) as $m) {
                if ((string) $m['Result'] === '' && !(int) $m['Voided'] && (int) $m['Participant1Id'] > 0 && (int) $m['Participant2Id'] > 0
                    && ($skip === null || !$skip($m))) {
                    $next = $m;
                    break;
                }
            }
            if ($next === null) {
                return;
            }
            $r = $this->post($next, '1-wins');
            $this->assertSame(0, (int) $r['Status'], json_encode($r));
        }
    }

    /** Plays every open match of one Swiss round (1-wins), or only the first $limit of them. */
    private function playRound(int $bracket, int $round, int $limit = 99): void
    {
        $n = 0;
        foreach ($this->matchList($bracket) as $m) {
            if ((int) $m['Round'] === $round && $m['BracketSide'] === 'winners' && (string) $m['Result'] === '' && !(int) $m['Voided']
                && (int) $m['Participant1Id'] > 0 && (int) $m['Participant2Id'] > 0 && $n < $limit) {
                $r = $this->post($m, '1-wins');
                $this->assertSame(0, (int) $r['Status'], json_encode($r));
                $n++;
            }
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

    private function bracketStatus(int $bracket): string
    {
        return (string) $this->fixture->value('bracket', 'status', 'bracket_id = ' . $bracket);
    }

    private function findMatch(int $bracket, string $side, int $round, int $match): ?array
    {
        foreach ($this->matchList($bracket) as $m) {
            if ($m['BracketSide'] === $side && (int) $m['Round'] === $round && (int) $m['Match'] === $match) {
                return $m;
            }
        }

        return null;
    }

    // ── RR-F9 / SE-F2 / DE-F6 ────────────────────────────────────────────────

    public function testATieTheBoutsContradictIsRefused(): void
    {
        $b = $this->addBracket('round-robin', ['BestOf' => 3]);
        ['A' => $a, 'B' => $bb, 'C' => $c] = $this->fighters($b, ['A', 'B', 'C']);
        $this->ok('GenerateMatches', ['BracketId' => $b]);

        $m = $this->open($b, $a, $bb, 'winners');
        $r = $this->post($m, 'tie', ['1']);
        $this->assertNotSame(0, (int) $r['Status'], 'pips 1-0 and "Tie" disagree');
        $this->assertStringContainsString('1-0', self::text($r));
        $this->assertSame(0, (int) $this->post($m, 'tie', ['1', '2'])['Status'], 'level bouts and a tie agree');
        $this->assertSame(0, (int) $this->post($this->open($b, $a, $c, 'winners'), 'tie', [])['Status'], 'a tie with no bouts is the reeve\'s call');
    }

    public function testABestOfWinMustAgreeWithItsBouts(): void
    {
        foreach (['single', 'double'] as $method) {
            [$b, $p] = $this->seededBracket($method, 4, ['BestOf' => 3]);
            $this->ok('GenerateMatches', ['BracketId' => $b]);
            $m = $this->open($b, $p['F01'], $p['F04'], 'winners');
            $p1Wins = (int) $m['Participant1Id'] === $p['F01'] ? '1-wins' : '2-wins';
            $s1 = (int) $m['Participant1Id'] === $p['F01'] ? '1' : '2';
            $s2 = $s1 === '1' ? '2' : '1';
            foreach ([[$s1, $s2], [$s2, $s2], [$s1, $s1, $s1], [$s2, $s2, $s1, $s1, $s1, $s1, $s1]] as $bouts) {
                $r = $this->post($m, $p1Wins, $bouts);
                $this->assertNotSame(0, (int) $r['Status'], "$method best of 3: " . json_encode($bouts) . ' does not show F01 winning');
            }
            $this->assertSame('', (string) $this->open($b, $p['F01'], $p['F04'], 'winners')['Result'], 'nothing was saved');
            $this->assertSame(0, (int) $this->post($m, $p1Wins, [$s1, $s2, $s1])['Status'], "$method: 2-1 is a real best of 3");
            $m2 = $this->open($b, $p['F02'], $p['F03'], 'winners');
            $this->assertSame(0, (int) $this->post($m2, '1-wins', [])['Status'], "$method: Quick Win (no bouts) stays allowed");
        }
    }

    // ── RR-F3 ────────────────────────────────────────────────────────────────

    public function testATiebreakerResetTheButtonOffersIsNeverRefused(): void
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
        // C withdraws: the second tiebreaker round now holds C's automatic forfeits.
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $c, 'Status' => 'withdrawn', 'Mode' => 'forfeit']);

        $checked = 0;
        foreach ($this->matchList($b) as $m) {
            if ($m['BracketSide'] !== 'tiebreaker' || (string) $m['Result'] === '' || (int) $m['AutoResolved'] === 1) {
                continue;
            }
            $pair = [(int) $m['Participant1Id'], (int) $m['Participant2Id']];
            if (in_array($c, $pair, true)) {
                continue;
            }
            $this->assertSame('', (string) $m['ResetBlock'], 'the button offers Reset');
            $this->ok('ResetMatch', ['MatchId' => $m['MatchId']]);
            $checked++;
        }
        $this->assertSame(1, $checked);
    }

    // ── RR-F5 / TD-F4 ────────────────────────────────────────────────────────

    /** A beats everyone; B, C and D beat each other in a circle: tied for 2nd. */
    private function cutTieRoundRobin(): array
    {
        $b = $this->addBracket('round-robin');
        $p = $this->fighters($b, ['A', 'B', 'C', 'D']);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->beat($b, $p['A'], $p['B']);
        $this->beat($b, $p['A'], $p['C']);
        $this->beat($b, $p['A'], $p['D']);
        $this->beat($b, $p['B'], $p['C']);
        $this->beat($b, $p['C'], $p['D']);
        $this->beat($b, $p['D'], $p['B']);
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->assertSame('finalized', $this->bracketStatus($b), 'no tie for first');

        return [$b, $p];
    }

    public function testATieAtThePoolsToBracketsCutCanBeBrokenThenPromoted(): void
    {
        [$b, $p] = $this->cutTieRoundRobin();
        $r = $this->refused('PoolsToBracket', ['BracketId' => $b, 'Method' => 'single', 'TopX' => 2]);
        $this->assertSame(2, (int) ($r['CutTie']['Rank'] ?? 0), 'the refusal says which place is tied: ' . json_encode($r));
        $this->assertEqualsCanonicalizing(['B', 'C', 'D'], $r['CutTie']['Names'] ?? []);
        $this->assertTrue((bool) ($r['CutTie']['CanBreak'] ?? false), 'a round robin can run a tiebreaker for it');

        $this->refused('CreateRoundRobinTiebreaker', ['BracketId' => $b, 'ForRank' => 1]);
        $tb = $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b, 'ForRank' => 2]);
        $this->assertSame(3, (int) $tb['Detail']['MatchesCreated']);
        $this->assertSame('active', $this->bracketStatus($b), 'a finished pool reopens for the tiebreaker');
        $this->beat($b, $p['B'], $p['C'], 'tiebreaker');
        $this->beat($b, $p['B'], $p['D'], 'tiebreaker');
        $this->beat($b, $p['C'], $p['D'], 'tiebreaker');
        $this->assertSame('complete', $this->bracketStatus($b));
        $st = $this->standings($b);
        $this->assertSame([1, 2, 3, 4], [(int) $st[$p['A']]['Rank'], (int) $st[$p['B']]['Rank'], (int) $st[$p['C']]['Rank'], (int) $st[$p['D']]['Rank']]);

        $new = (int) $this->ok('PoolsToBracket', ['BracketId' => $b, 'Method' => 'single', 'TopX' => 2])['Detail'];
        $seeds = [];
        foreach ((new Tournament())->GetParticipants(['BracketId' => $new])['Detail'] as $row) {
            $seeds[(string) $row['Alias']] = (int) $row['Seed'];
        }
        $this->assertSame(['A' => 1, 'B' => 2], $seeds);
    }

    public function testJointWinnersCanStillBeSplitForAPoolsToBracketsCut(): void
    {
        $b = $this->addBracket('round-robin');
        $p = $this->fighters($b, ['A', 'B', 'C']);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->beat($b, $p['A'], $p['B']);
        $this->beat($b, $p['B'], $p['C']);
        $this->beat($b, $p['C'], $p['A']);
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->ok('DeclineRoundRobinTiebreaker', ['BracketId' => $b]);
        $this->assertSame('finalized', $this->bracketStatus($b), 'joint winners accepted');
        $r = $this->refused('PoolsToBracket', ['BracketId' => $b, 'Method' => 'single', 'TopX' => 2]);
        $this->assertSame(1, (int) ($r['CutTie']['Rank'] ?? 0));
        $this->refused('CreateRoundRobinTiebreaker', ['BracketId' => $b]); // the banner's request: joint winners stand
        $this->assertSame(3, (int) $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b, 'ForRank' => 1])['Detail']['MatchesCreated']);
    }

    public function testACutLineTiebreakerStandsWhenAStatusChangeLeavesItsTieAlone(): void
    {
        [$b, $p] = $this->cutTieRoundRobin();
        $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b, 'ForRank' => 2]);
        $this->beat($b, $p['B'], $p['C'], 'tiebreaker');
        $this->beat($b, $p['B'], $p['D'], 'tiebreaker');
        $this->beat($b, $p['C'], $p['D'], 'tiebreaker');
        $this->ok('ReopenBracket', ['BracketId' => $b]);
        // A leaves: B, C and D are still exactly one tied group, so their tiebreaker holds.
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p['A'], 'Status' => 'disqualified', 'Mode' => 'forfeit']);
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->assertSame('finalized', $this->bracketStatus($b));
        $this->assertSame(1, (int) $this->standings($b)[$p['B']]['Rank'], 'B won the tiebreaker');
    }

    // ── SW-F1 ────────────────────────────────────────────────────────────────

    public function testASwissEndsAfterTheRoundJustFinished(): void
    {
        [$b, $p] = $this->seededBracket('swiss', 8, ['Rings' => 4]);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        for ($r = 1; $r <= 3; $r++) {
            $this->playRound($b, $r);
        }
        $this->assertSame(4, $this->fixture->count('match', "bracket_id = $b AND bracket_side = 'winners' AND round = 4 AND participant_1_id > 0"), 'round 4 is paired');
        $winsBefore = array_sum(array_map(fn ($row) => (int) $row['Wins'], $this->standings($b)));

        $r = $this->ok('EndSwissAfterRound', ['BracketId' => $b]);
        $this->assertSame(3, (int) $r['Detail']['Round']);
        $this->assertSame(0, $this->fixture->count('match', "bracket_id = $b AND bracket_side = 'winners' AND round + 0 > 3"), 'the unfought round 4 is gone');
        $this->assertSame('complete', $this->bracketStatus($b));
        $this->assertSame(3, (int) $this->fixture->value('bracket', 'rings', 'bracket_id = ' . $b), 'the card says 3 rounds');
        $this->assertSame($winsBefore, array_sum(array_map(fn ($row) => (int) $row['Wins'], $this->standings($b))), 'standings unchanged');
        $done = $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->assertContains($this->bracketStatus($b), ['finalized', 'complete'], json_encode($done));
    }

    public function testASwissEndsAfterTheRoundInPlay(): void
    {
        [$b, $p] = $this->seededBracket('swiss', 8, ['Rings' => 4]);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->playRound($b, 1);
        $this->playRound($b, 2, 2);
        $r = $this->ok('EndSwissAfterRound', ['BracketId' => $b]);
        $this->assertSame(2, (int) $r['Detail']['Round'], 'round 2 has results: it is the last round');
        $this->assertSame(0, $this->fixture->count('match', "bracket_id = $b AND bracket_side = 'winners' AND round + 0 > 2"));
        $this->assertSame('active', $this->bracketStatus($b), 'round 2 still has two matches to fight');
        $this->playRound($b, 2);
        $this->assertSame('complete', $this->bracketStatus($b), 'no round 3 is paired');
        $this->assertSame(0, $this->fixture->count('match', "bracket_id = $b AND round + 0 > 2 AND bracket_side = 'winners'"));

        [$b2] = $this->seededBracket('round-robin', 3);
        $this->ok('GenerateMatches', ['BracketId' => $b2]);
        $this->refused('EndSwissAfterRound', ['BracketId' => $b2]);
    }

    public function testRegeneratingAnEndedSwissDrawsItsConfiguredRounds(): void
    {
        [$b] = $this->seededBracket('swiss', 8, ['Rings' => 4]);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->playRound($b, 1);
        $this->playRound($b, 2);
        $this->ok('EndSwissAfterRound', ['BracketId' => $b]);
        $this->assertSame(2, (int) $this->fixture->value('bracket', 'rings', 'bracket_id = ' . $b));
        // Re-generate = clear, then generate: the rounds the organizer set come back.
        $this->ok('ClearBracketMatches', ['BracketId' => $b]);
        $this->assertSame(4, (int) $this->fixture->value('bracket', 'rings', 'bracket_id = ' . $b));
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->assertGreaterThan(0, $this->fixture->count('match', "bracket_id = $b AND bracket_side = 'winners' AND round = 4"), 'four rounds drawn');
        $this->assertSame(0, $this->fixture->count('match', "bracket_id = $b AND bracket_side = 'winners' AND round + 0 > 4"));
    }

    public function testAFighterBackFromAMistakenWithdrawalGetsARoundAlreadyUnderWay(): void
    {
        [$b, $p] = $this->seededBracket('swiss', 7, ['Rings' => 3]);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->playRound($b, 1);
        $x = 0;
        foreach ($this->matchList($b) as $m) {
            if ((int) $m['Round'] === 2 && (int) $m['Participant1Id'] > 0 && (int) $m['Participant2Id'] > 0) {
                $x = (int) $m['Participant1Id'];
                break;
            }
        }
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $x, 'Status' => 'withdrawn']);
        $this->playRound($b, 2, 1); // round 2 was paired again without them; one match is fought
        $fought = $this->fixture->count('match', "bracket_id = $b AND round = 2 AND result IS NOT NULL AND result != '' AND participant_2_id > 0");
        $r = $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $x, 'Status' => 'active']);
        $this->assertStringContainsString('round 2', (string) ($r['Detail']['Note'] ?? ''), json_encode($r));
        $this->assertSame(1, $this->fixture->count('match', "bracket_id = $b AND round = 2 AND voided = 0 AND (participant_1_id = $x OR participant_2_id = $x)"), 'back in round 2 (a match or the bye)');
        $this->assertSame($fought, $this->fixture->count('match', "bracket_id = $b AND round = 2 AND result IS NOT NULL AND result != '' AND participant_2_id > 0"), 'the fought result stands');
        $this->playRound($b, 2);
        $this->assertSame(1, $this->fixture->count('match', "bracket_id = $b AND round = 3 AND (participant_1_id = $x OR participant_2_id = $x)"), 'and paired in round 3');
    }

    // ── Standings points (shared) ───────────────────────────────────────────

    public function testStandingsPointsSaveOnlyTheEightPlacesTheyAreReadAs(): void
    {
        foreach ([[5, 3, 1], [5, 4, 3, 2, 1, 0, 0, 0, 0], [5, 4, 3, 2, 1, 0, 0, -1], [5, 4, 3, 2, 1, 0, 0, 'x'], []] as $bad) {
            $r = $this->refused('SaveStandingsPoints', ['Points' => $bad]);
            $this->assertStringContainsString('8', self::text($r), json_encode($bad));
        }
        $this->assertSame([5, 4, 3, 2, 1, 0, 0, 0], (new Tournament())->GetStandingsPoints($this->tournament)['Detail'], 'nothing saved: still the defaults');
        $this->ok('SaveStandingsPoints', ['Points' => [10, 6, 3.5, '2', 1, 0, 0, 0]]);
        $this->assertSame([10, 6, 3.5, 2, 1, 0, 0, 0], (new Tournament())->GetStandingsPoints($this->tournament)['Detail'], 'what was saved is what is used');
    }

    // ── SW-F3 ────────────────────────────────────────────────────────────────

    public function testTwoWithdrawalsGiveTheSameNextRoundWhateverTheOrder(): void
    {
        $outcome = [];
        foreach (['X first', 'Z first'] as $order) {
            [$b, $p] = $this->seededBracket('swiss', 8, ['Rings' => 3]);
            $alias = array_flip($p);
            $this->ok('GenerateMatches', ['BracketId' => $b]);
            $this->playRound($b, 1);
            $this->playRound($b, 2, 3);
            $x = 0;
            $z = 0;
            foreach ($this->matchList($b) as $m) {
                if ((int) $m['Round'] !== 2 || (int) $m['Participant2Id'] <= 0) {
                    continue;
                }
                if ((string) $m['Result'] === '') {
                    $x = (int) $m['Participant1Id'];
                } elseif ($z === 0) {
                    $z = (int) $m['Participant2Id'];
                }
            }
            $this->assertGreaterThan(0, $x * $z);
            foreach ($order === 'X first' ? [$x, $z] : [$z, $x] as $pid) {
                $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $pid, 'Status' => 'withdrawn']);
            }
            $pairs = [];
            foreach ($this->matchList($b) as $m) {
                if ((int) $m['Round'] === 3 && $m['BracketSide'] === 'winners' && !(int) $m['Voided']) {
                    $two = [$alias[(int) $m['Participant1Id']] ?? '-', $alias[(int) $m['Participant2Id']] ?? '-'];
                    sort($two);
                    $pairs[] = implode(' v ', $two) . ' ' . ((int) $m['AutoResolved'] ? 'auto' : '');
                }
            }
            sort($pairs);
            $outcome[$order] = $pairs;
            foreach ($pairs as $pair) {
                $this->assertStringNotContainsString($alias[$x], $pair, 'a withdrawn fighter is not paired');
                $this->assertStringNotContainsString($alias[$z], $pair, 'a withdrawn fighter is not paired');
            }
        }
        $this->assertSame($outcome['X first'], $outcome['Z first']);
    }

    // ── SW-F5 ────────────────────────────────────────────────────────────────

    public function testARunningBracketRefusesFormatChangesInsteadOfIgnoringThem(): void
    {
        [$b] = $this->seededBracket('swiss', 6, ['Rings' => 4]);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $base = ['BracketId' => $b, 'Style' => 'Single Sword', 'StyleNote' => 'Pool A', 'Method' => 'swiss'];
        foreach ([['Rings' => 3], ['Seeding' => 'random'], ['Participants' => 'team'], ['Method' => 'round-robin']] as $change) {
            $r = $this->refused('UpdateBracket', $change + $base);
            $this->assertStringContainsString('locked', self::text($r));
        }
        $this->assertSame(4, (int) $this->fixture->value('bracket', 'rings', 'bracket_id = ' . $b));
        $this->ok('UpdateBracket', ['Rings' => 4, 'Seeding' => 'manual', 'Participants' => 'individual'] + $base);
        $this->ok('UpdateBracket', $base);
        $this->assertSame('Pool A', (string) $this->fixture->value('bracket', 'style_note', 'bracket_id = ' . $b), 'the note still saves');
    }

    // ── SE-F1 ────────────────────────────────────────────────────────────────

    public function testAnAutomaticThirdPlaceResultDoesNotBlockASemifinalReset(): void
    {
        [$b, $p] = $this->seededBracket('single', 4);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->beat($b, $p['F01'], $p['F04']);
        $this->beat($b, $p['F02'], $p['F03']);
        $this->ok('CreateTiebreakerMatch', ['BracketId' => $b]);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p['F04'], 'Status' => 'disqualified']);
        $third = null;
        $semi = null;
        foreach ($this->matchList($b) as $m) {
            if ($m['BracketSide'] === 'tiebreaker-3rd') {
                $third = $m;
            }
            if ($m['BracketSide'] === 'winners' && (int) $m['Round'] === 1 && in_array($p['F03'], [(int) $m['Participant1Id'], (int) $m['Participant2Id']], true)) {
                $semi = $m;
            }
        }
        $this->assertSame(1, (int) $third['AutoResolved'], 'F04 is out: the 3rd place match settled itself');
        $this->assertSame('', (string) $semi['ResetBlock'], 'the other semifinal can be corrected');
        $this->assertStringContainsString('3rd place', (string) $semi['ResetAlso']);
        $this->ok('ResetMatch', ['MatchId' => $semi['MatchId']]);
        $this->assertSame(0, $this->fixture->count('match', "bracket_id = $b AND bracket_side = 'tiebreaker-3rd'"), 'the automatic 3rd place match went with it');
        $this->beat($b, $p['F03'], $p['F02']);
        $this->ok('CreateTiebreakerMatch', ['BracketId' => $b]);
    }

    // ── DE-F1 ────────────────────────────────────────────────────────────────

    /** Losers-round match a winners-round loser dropped into: [round, match]. */
    private function dropOf(int $b, int $loser, int $lbRound): int
    {
        foreach ($this->matchList($b) as $m) {
            if ($m['BracketSide'] === 'losers' && (int) $m['Round'] === $lbRound && (int) $m['Participant2Id'] === $loser) {
                return (int) $m['Match'];
            }
        }

        return 0;
    }

    /** Plays winners rounds 1-3 of a 32-slot double bracket; returns WR3 match => loser. */
    private function playWinnersToRound3(int $b): array
    {
        $this->playOut($b, fn ($m) => $m['BracketSide'] !== 'winners' || (int) $m['Round'] > 3);
        $losers = [];
        foreach ($this->matchList($b) as $m) {
            if ($m['BracketSide'] === 'winners' && (int) $m['Round'] === 3) {
                $losers[(int) $m['Match']] = (int) $m['Participant2Id'];
            }
        }
        $this->assertCount(4, $losers);

        return $losers;
    }

    public function testNewDoubleBracketsDelayRematchesAndOldOnesKeepTheirMapping(): void
    {
        [$b] = $this->seededBracket('double', 32);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $payload = json_decode((string) $this->fixture->value('tournament_event', 'payload', "bracket_id = $b AND type = 'matches_generated'"), true);
        $this->assertSame(3, (int) ($payload['drop_map'] ?? 0), 'a new draw records the new mapping');
        // Winners round 3 losers drop into losers round 4 rotated by half (4 matches: 1->3, 2->4, 3->1, 4->2).
        foreach ($this->playWinnersToRound3($b) as $wm => $loser) {
            $this->assertSame([1 => 3, 2 => 4, 3 => 1, 4 => 2][$wm], $this->dropOf($b, $loser, 4), "WR3 match $wm");
        }

        // A draw made before this change (drop_map 2 in its event) keeps the reversed drop.
        [$old] = $this->seededBracket('double', 32);
        $this->ok('GenerateMatches', ['BracketId' => $old]);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "tournament_event SET payload = JSON_SET(payload, '$.drop_map', 2) WHERE bracket_id = $old AND type = 'matches_generated'");
        foreach ($this->playWinnersToRound3($old) as $wm => $loser) {
            $this->assertSame(5 - $wm, $this->dropOf($old, $loser, 4), "old bracket, WR3 match $wm");
        }
    }

    public function testASeventeenFighterDoubleBracketHasNoRematchBeforeLosersRoundFive(): void
    {
        [$b] = $this->seededBracket('double', 17);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->playOut($b);
        $this->assertSame('complete', $this->bracketStatus($b));
        $met = [];
        $early = [];
        $rows = $this->matchList($b);
        usort($rows, fn ($x, $y) => [(int) ($x['BracketSide'] !== 'winners'), (int) $x['Round']] <=> [(int) ($y['BracketSide'] !== 'winners'), (int) $y['Round']]);
        foreach ($rows as $m) {
            $a = (int) $m['Participant1Id'];
            $c = (int) $m['Participant2Id'];
            if ($a <= 0 || $c <= 0 || (string) $m['Result'] === '' || !in_array($m['BracketSide'], ['winners', 'losers'], true)) {
                continue;
            }
            $k = min($a, $c) . '-' . max($a, $c);
            if (isset($met[$k]) && $m['BracketSide'] === 'losers' && (int) $m['Round'] < 5) {
                $early[] = 'losers round ' . $m['Round'];
            }
            $met[$k] = true;
        }
        $this->assertSame([], $early);
    }

    // ── Swiss status after a status change ───────────────────────────────────

    public function testASwissWithNothingLeftToPlayAfterAStatusChangeIsComplete(): void
    {
        [$b, $p] = $this->seededBracket('swiss', 4, ['Rings' => 2]);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        // Every match a tie: all four level, a four-way tiebreaker (6 matches) is drawn.
        for ($guard = 0; $guard < 6; $guard++) {
            foreach ($this->matchList($b) as $m) {
                if ($m['BracketSide'] === 'winners' && (int) $m['Participant2Id'] > 0 && (int) $m['Participant1Id'] > 0 && (string) $m['Result'] === '' && !(int) $m['Voided']) {
                    $this->assertSame(0, (int) $this->post($m, 'tie')['Status']);
                }
            }
        }
        $done = $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->assertCount(4, $done['Detail']['Tied'] ?? [], 'four-way tie: ' . json_encode($done));
        $this->ok('CreateRoundRobinTiebreaker', ['BracketId' => $b]);
        $this->assertSame('active', $this->bracketStatus($b));
        // F04 leaves: the four-way tiebreaker is about a tie that no longer exists and goes.
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p['F04'], 'Status' => 'disqualified']);
        $this->assertSame(0, $this->fixture->count('match', "bracket_id = $b AND bracket_side = 'tiebreaker'"));
        $this->assertSame('complete', $this->bracketStatus($b), 'nothing to play: the bracket is complete, ready to finish');
        $again = $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->assertCount(3, $again['Detail']['Tied'] ?? [], 'the three left are offered a tiebreaker: ' . json_encode($again));
    }
}
