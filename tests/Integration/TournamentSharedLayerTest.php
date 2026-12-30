<?php

declare(strict_types=1);

require_once __DIR__ . '/../Support/TournamentHarness.php';

use PHPUnit\Framework\TestCase;

/**
 * The layer every format shares:
 *  - who may do what: ORK admin, park officer, kingdom officer, organizer reeve,
 *    bracket-runner reeve, an officer of another park, a spectator and an anonymous caller,
 *    across the main actions, plus ids from another tournament sent under one's own;
 *  - Quick Bracket seating (gaps close, a long-way entrant takes the lowest empty seat, byes
 *    to the top seeds);
 *  - Pools to Brackets (withdrawn and disqualified fighters skipped, the next in rank moves
 *    up, a tie at the cut refused with the way out);
 *  - leaderboard, tournament standings, report podium, workbook export and the player's
 *    profile history all agreeing with the bracket standings;
 *  - Copy bracket (entrants, seeds, team rosters; no results, statuses or matches);
 *  - teams added at the same moment to one bracket (the L1 regression).
 */
final class TournamentSharedLayerTest extends TestCase
{
    use TournamentHarness;

    // ── Permission matrix ──────────────────────────────────────────────────

    /** @return array<string, array{token: string, manage: bool, run: bool, delete: bool, role: ?string}> */
    private function roles(): array
    {
        $player = fn (string $s) => (int) $this->fixture->addPlayer($this->park, $s)['mundane_id'];
        $organizer = $player('tn-org');
        $runner = $player('tn-run');
        $this->ok('AddReeve', ['MundaneId' => $organizer, 'Role' => 'organizer']);
        $this->ok('AddReeve', ['MundaneId' => $runner, 'Role' => 'bracket_runner']);
        $other = $this->fixture->parkOutsideKingdom($this->kingdom);

        return [
            'ORK admin' => ['token' => $this->token, 'manage' => true, 'run' => true, 'delete' => true, 'role' => null],
            'park officer' => ['token' => $this->fixture->addSession($this->fixture->addParkOfficer($this->park, 'tn-po')), 'manage' => true, 'run' => true, 'delete' => true, 'role' => null],
            'kingdom officer' => ['token' => $this->fixture->addSession($this->fixture->addKingdomOfficer($this->kingdom, $this->park, 'tn-ko')), 'manage' => true, 'run' => true, 'delete' => true, 'role' => null],
            'organizer reeve' => ['token' => $this->fixture->addSession($organizer), 'manage' => true, 'run' => true, 'delete' => false, 'role' => 'organizer'],
            'bracket runner' => ['token' => $this->fixture->addSession($runner), 'manage' => false, 'run' => true, 'delete' => false, 'role' => 'bracket_runner'],
            'other park officer' => ['token' => $this->fixture->addSession($this->fixture->addParkOfficer($other, 'tn-xpo')), 'manage' => false, 'run' => false, 'delete' => false, 'role' => null],
            'spectator' => ['token' => $this->fixture->addSession($player('tn-spec')), 'manage' => false, 'run' => false, 'delete' => false, 'role' => null],
            'anonymous' => ['token' => '', 'manage' => false, 'run' => false, 'delete' => false, 'role' => null],
        ];
    }

    public function testPermissionMatrixAcrossRolesAndActions(): void
    {
        foreach ($this->roles() as $who => $role) {
            $tok = $role['token'];
            $as = fn (string $method, array $req) => (new Tournament())->$method($req + ['Token' => $tok, 'TournamentId' => $this->tournament]);
            $expect = function (string $action, bool $allowed, array $r) use ($who): void {
                $this->assertSame($allowed, (int) $r['Status'] === 0, "$who: $action " . ($allowed ? 'allowed' : 'refused') . ' ' . json_encode($r));
            };

            // What the screen is told.
            $va = (new Tournament())->GetViewerAccess(['Token' => $tok, 'TournamentId' => $this->tournament])['Detail'];
            $this->assertSame([$role['manage'], $role['delete'], $role['role'], $role['run'], $role['run']], [$va['CanManage'], $va['CanDelete'], $va['Role'], $va['CanRecordResult'], $va['CanRecommend']], "$who: viewer access");

            // Fresh targets, made by the admin.
            [$setup, $sp] = $this->seeded('single', 3, [], false);
            [$se, $ep] = $this->seeded('single', 4);
            [$im, $ip] = $this->seeded('ironman', 3);
            [$pt, $pp] = $this->seeded('points', 2, ['PointRounds' => 1, 'PointMode' => 'open', 'PointScale' => '']);
            $spare = $this->addBracket('round-robin');
            $first = $this->openMatches($se)[0];

            // Manage actions.
            $before = $this->fixture->count('bracket', 'tournament_id = ' . $this->tournament);
            $expect('AddBracket', $role['manage'], $as('AddBracket', ['Style' => 'Single Sword', 'StyleNote' => '', 'Method' => 'single', 'Rings' => 1, 'Participants' => 'individual', 'Seeding' => 'manual', 'DurationMinutes' => 0, 'BestOf' => 1]));
            $this->assertSame($before + ($role['manage'] ? 1 : 0), $this->fixture->count('bracket', 'tournament_id = ' . $this->tournament));
            $expect('AddParticipant', $role['manage'], $as('AddParticipant', ['BracketId' => $setup, 'Alias' => 'Extra', 'MundaneId' => 0]));
            $this->assertSame($role['manage'] ? 4 : 3, $this->fixture->count('participant', "bracket_id = $setup"));
            $expect('ReorderSeeds', $role['manage'], $as('ReorderSeeds', ['BracketId' => $setup, 'Order' => array_reverse(array_values($sp))]));
            $expect('UpdateBracket', $role['manage'], $as('UpdateBracket', ['BracketId' => $setup, 'Style' => 'Single Sword', 'Method' => 'single', 'StyleNote' => 'renamed']));
            $this->assertSame($role['manage'] ? 'renamed' : '', (string) $this->fixture->value('bracket', 'style_note', "bracket_id = $setup"));
            $expect('UpdateAlias', $role['manage'], $as('UpdateAlias', ['BracketId' => $setup, 'ParticipantId' => $sp[1], 'Alias' => 'Renamed by ' . $who]));
            $expect('GenerateMatches', $role['manage'], $as('GenerateMatches', ['BracketId' => $setup]));
            $this->assertSame($role['manage'] ? 'active' : 'setup', $this->bracketStatus($setup));
            $expect('AddReeve', $role['manage'], $as('AddReeve', ['MundaneId' => (int) $this->fixture->addPlayer($this->park, 'tn-new')['mundane_id'], 'Role' => 'bracket_runner']));
            $expect('GetReeves', $role['manage'], $as('GetReeves', []));
            $expect('SaveStandingsPoints', $role['manage'], $as('SaveStandingsPoints', ['Points' => [5, 3, 1, 0, 0, 0, 0, 0]]));
            $expect('DeleteBracket', $role['manage'], $as('DeleteBracket', ['BracketId' => $spare]));
            $this->assertSame($role['manage'] ? 0 : 1, $this->fixture->count('bracket', "bracket_id = $spare"));
            $expect('UpdateTournament', $role['manage'], $as('UpdateTournament', ['Name' => 'Matrix Open', 'ParkId' => $this->park, 'KingdomId' => $this->kingdom]));

            // Running a bracket.
            $r = $as('PostMatchResult', ['MatchId' => $first['MatchId'], 'Result' => '1-wins', 'Participant1Id' => $first['Participant1Id'], 'Participant2Id' => $first['Participant2Id']]);
            $expect('PostMatchResult', $role['run'], $r);
            $this->assertSame($role['run'] ? '1-wins' : '', (string) $this->fixture->value('match', 'result', 'match_id = ' . (int) $first['MatchId']));
            if (!$role['run']) {
                $this->win($first, (int) $first['Participant1Id']);
            }
            $expect('ResetMatch', $role['run'], $as('ResetMatch', ['MatchId' => $first['MatchId']]));
            $this->assertSame($role['run'] ? '' : '1-wins', (string) $this->fixture->value('match', 'result', 'match_id = ' . (int) $first['MatchId']));
            $expect('RecordIronmanWin', $role['run'], $as('RecordIronmanWin', ['BracketId' => $im, 'WinnerId' => $ip[1], 'RingNumber' => 1]));
            if (!$role['run']) {
                $this->ok('RecordIronmanWin', ['BracketId' => $im, 'WinnerId' => $ip[1], 'RingNumber' => 1]);
            }
            $fight = array_values(array_filter($this->matchList($im), fn ($m) => (int) $m['Participant1Id'] > 0))[0];
            $expect('CorrectIronmanFight', $role['run'], $as('CorrectIronmanFight', ['BracketId' => $im, 'MatchId' => $fight['MatchId'], 'WinnerId' => $ip[2], 'SeenWinnerId' => $ip[1]]));
            $expect('UndoIronmanFight', $role['run'], $as('UndoIronmanFight', ['BracketId' => $im, 'RingNumber' => 1, 'FightNum' => (int) $fight['Order']]));
            $this->assertSame($role['run'] ? 0 : 1, $this->fixture->count('match', "bracket_id = $im AND voided = 0"));
            $expect('SavePointScore', $role['run'], $as('SavePointScore', ['BracketId' => $pt, 'ParticipantId' => $pp[1], 'Round' => 1, 'Points' => '7']));
            $expect('AddPointsRound', $role['run'], $as('AddPointsRound', ['BracketId' => $pt]));

            // Organizer-only bracket controls, still refused for a runner.
            $expect('UpdateParticipantStatus', $role['manage'], $as('UpdateParticipantStatus', ['BracketId' => $se, 'ParticipantId' => $ep[4], 'Status' => 'withdrawn', 'Mode' => '']));
            $this->assertSame($role['manage'] ? 'withdrawn' : 'active', (string) $this->fixture->value('participant', 'status', 'participant_id = ' . $ep[4]));
            $expect('IronmanTimer end', $role['manage'], $as('IronmanTimer', ['BracketId' => $im, 'Op' => 'end']));
            $expect('ClearBracketMatches', $role['manage'], $as('ClearBracketMatches', ['BracketId' => $pt]));
            [$setup2, $sp2] = $this->seeded('single', 3, [], false);
            $expect('RemoveParticipant', $role['manage'], $as('RemoveParticipant', ['ParticipantId' => $sp2[3]]));
            $this->assertSame($role['manage'] ? 2 : 3, $this->fixture->count('participant', "bracket_id = $setup2"));

            // Reading is open to everyone (the public tournament page).
            $this->assertSame(0, (int) (new Tournament())->GetStandings(['BracketId' => $se, 'Token' => $tok])['Status']);
            $this->assertNotEmpty((new Tournament())->GetMatches(['BracketId' => $se, 'Token' => $tok])['Detail']);
        }
    }

    public function testIdsFromAnotherTournamentAreRefusedEvenToItsOwnReeves(): void
    {
        $roles = $this->roles();
        $t2 = $this->anotherTournament();
        $in2 = fn (string $method, array $req) => (new Tournament())->$method($req + ['Token' => $this->token, 'TournamentId' => $t2]);
        $mk = function (string $method, int $n, array $extra = []) use ($in2): array {
            $b = (int) $in2('AddBracket', $extra + ['Style' => 'Single Sword', 'StyleNote' => '', 'Method' => $method, 'Rings' => 1, 'Participants' => 'individual', 'Seeding' => 'manual', 'DurationMinutes' => 0, 'BestOf' => 1])['Detail'];
            $p = [];
            for ($i = 1; $i <= $n; $i++) {
                $p[$i] = (int) $in2('AddParticipant', ['BracketId' => $b, 'Alias' => "T2-$i", 'MundaneId' => 0])['Detail']['ParticipantId'];
            }
            $this->assertSame(0, (int) $in2('GenerateMatches', ['BracketId' => $b])['Status']);

            return [$b, $p];
        };
        [$se2, $sp2] = $mk('single', 4);
        [$im2, $ip2] = $mk('ironman', 3);
        [$pt2, $pp2] = $mk('points', 2, ['PointRounds' => 1, 'PointMode' => 'open', 'PointScale' => '']);
        $this->assertSame(0, (int) $in2('RecordIronmanWin', ['BracketId' => $im2, 'WinnerId' => $ip2[1], 'RingNumber' => 1])['Status']);
        $m2 = array_values(array_filter($this->matchList($se2), [self::class, 'isOpen']))[0];
        $fight2 = array_values(array_filter($this->matchList($im2), fn ($m) => (int) $m['Participant1Id'] > 0))[0];
        // One's own bracket in tournament 1, to smuggle tournament 2's rows into.
        [$own, $op] = $this->seeded('single', 3, [], false);
        [$ownIm] = $this->seeded('ironman', 3);
        $snapshot = fn () => [
            $this->fixture->count('participant', "tournament_id = $t2"),
            $this->fixture->count('match', "tournament_id = $t2 AND result IS NOT NULL AND result <> ''"),
            $this->fixture->count('bracket', "tournament_id = $t2"),
            (string) $this->fixture->value('participant', 'alias', 'participant_id = ' . $sp2[1]),
            (string) $this->fixture->value('participant', 'status', 'participant_id = ' . $sp2[2]),
            (int) $this->fixture->value('participant', 'seed', 'participant_id = ' . $sp2[3]),
            (int) $this->fixture->value('match', 'participant_1_id', 'match_id = ' . (int) $fight2['MatchId']),
            $this->fixture->count('point_score', "bracket_id = $pt2"),
            $this->fixture->count('participant', "bracket_id = $own"),
        ];
        $was = $snapshot();

        foreach (['ORK admin', 'organizer reeve', 'bracket runner'] as $who) {
            $tok = $roles[$who]['token'];
            // Tournament 1's id, tournament 2's rows.
            $as = fn (string $method, array $req) => (new Tournament())->$method($req + ['Token' => $tok, 'TournamentId' => $this->tournament]);
            $attempts = [
                'AddParticipant into T2' => $as('AddParticipant', ['BracketId' => $se2, 'Alias' => 'Smuggled', 'MundaneId' => 0]),
                'PostMatchResult on T2' => $as('PostMatchResult', ['MatchId' => $m2['MatchId'], 'Result' => '1-wins', 'Participant1Id' => $m2['Participant1Id'], 'Participant2Id' => $m2['Participant2Id']]),
                'ResetMatch on T2' => $as('ResetMatch', ['MatchId' => $fight2['MatchId']]),
                'UpdateParticipantStatus on T2' => $as('UpdateParticipantStatus', ['BracketId' => $se2, 'ParticipantId' => $sp2[2], 'Status' => 'withdrawn', 'Mode' => '']),
                'UpdateParticipantStatus, own bracket, T2 fighter' => $as('UpdateParticipantStatus', ['BracketId' => $own, 'ParticipantId' => $sp2[2], 'Status' => 'withdrawn', 'Mode' => '']),
                'UpdateAlias on T2' => $as('UpdateAlias', ['BracketId' => $se2, 'ParticipantId' => $sp2[1], 'Alias' => 'Hijacked']),
                'UpdateAlias, own bracket, T2 fighter' => $as('UpdateAlias', ['BracketId' => $own, 'ParticipantId' => $sp2[1], 'Alias' => 'Hijacked']),
                'RemoveParticipant of T2' => $as('RemoveParticipant', ['ParticipantId' => $sp2[4]]),
                'ReorderSeeds on T2' => $as('ReorderSeeds', ['BracketId' => $se2, 'Order' => array_reverse(array_values($sp2))]),
                'RecordIronmanWin on T2' => $as('RecordIronmanWin', ['BracketId' => $im2, 'WinnerId' => $ip2[2], 'RingNumber' => 1]),
                'RecordIronmanWin, own bracket, T2 fighter' => $as('RecordIronmanWin', ['BracketId' => $ownIm, 'WinnerId' => $ip2[2], 'RingNumber' => 1]),
                'CorrectIronmanFight on T2' => $as('CorrectIronmanFight', ['BracketId' => $im2, 'MatchId' => $fight2['MatchId'], 'WinnerId' => $ip2[3]]),
                'CorrectIronmanFight, own bracket, T2 fight' => $as('CorrectIronmanFight', ['BracketId' => $ownIm, 'MatchId' => $fight2['MatchId'], 'WinnerId' => $ip2[3]]),
                'UndoIronmanFight on T2' => $as('UndoIronmanFight', ['BracketId' => $im2, 'RingNumber' => 1]),
                'SavePointScore on T2' => $as('SavePointScore', ['BracketId' => $pt2, 'ParticipantId' => $pp2[1], 'Round' => 1, 'Points' => '9']),
                'AddPointsRound on T2' => $as('AddPointsRound', ['BracketId' => $pt2]),
                'CompleteBracket on T2' => $as('CompleteBracket', ['BracketId' => $pt2]),
                'ClearBracketMatches on T2' => $as('ClearBracketMatches', ['BracketId' => $se2]),
                'DeleteBracket on T2' => $as('DeleteBracket', ['BracketId' => $se2]),
                'GenerateMatches on T2' => $as('GenerateMatches', ['BracketId' => $se2]),
                'PoolsToBracket from T2' => $as('PoolsToBracket', ['BracketId' => $im2, 'Method' => 'single', 'TopX' => 2, 'SeedMethod' => 'standing']),
                'Copy a T2 bracket' => $as('AddBracket', ['CopyOfId' => $se2]),
            ];
            foreach ($attempts as $what => $r) {
                $this->assertNotSame(0, (int) $r['Status'], "$who: $what must be refused: " . json_encode($r));
            }
            // Tournament 2's own id: refused for tournament 1's reeves.
            if ($who !== 'ORK admin') {
                $r = (new Tournament())->PostMatchResult(['Token' => $tok, 'TournamentId' => $t2, 'MatchId' => $m2['MatchId'], 'Result' => '1-wins', 'Participant1Id' => $m2['Participant1Id'], 'Participant2Id' => $m2['Participant2Id']]);
                $this->assertNotSame(0, (int) $r['Status'], "$who has no role in tournament 2");
                $r = (new Tournament())->AddParticipant(['Token' => $tok, 'TournamentId' => $t2, 'BracketId' => $se2, 'Alias' => 'Smuggled', 'MundaneId' => 0]);
                $this->assertNotSame(0, (int) $r['Status'], "$who has no role in tournament 2");
            }
            $this->assertSame($was, $snapshot(), "$who: tournament 2 is untouched");
        }
    }

    public function testOnlyScopeEditorsDeleteATournamentAndAnOrganizerCannotMoveIt(): void
    {
        $roles = $this->roles();
        $other = $this->fixture->parkOutsideKingdom($this->kingdom);
        $r = (new Tournament())->UpdateTournament(['Token' => $roles['organizer reeve']['token'], 'TournamentId' => $this->tournament, 'Name' => 'Moved', 'ParkId' => $other, 'KingdomId' => 0]);
        $this->assertNotSame(0, (int) $r['Status'], 'an organizer reeve cannot move the tournament to a park they do not run');
        $this->assertSame($this->park, (int) $this->fixture->value('tournament', 'park_id', 'tournament_id = ' . $this->tournament));

        foreach ($roles as $who => $role) {
            $t = $this->anotherTournament();
            if ($role['role'] !== null) {
                $this->assertSame(0, (int) (new Tournament())->AddReeve(['Token' => $this->token, 'TournamentId' => $t, 'MundaneId' => (int) $this->fixture->value('session', 'mundane_id', "token = '" . $role['token'] . "'"), 'Role' => $role['role']])['Status']);
            }
            $this->addBracket('single', [], $t);
            $r = (new Tournament())->DeleteTournament(['Token' => $role['token'], 'TournamentId' => $t]);
            $this->assertSame($role['delete'], (int) $r['Status'] === 0, "$who: delete " . json_encode($r));
            $this->assertSame($role['delete'] ? 0 : 1, $this->fixture->count('tournament', "tournament_id = $t"));
            $this->assertSame($role['delete'] ? 0 : 1, $this->fixture->count('bracket', "tournament_id = $t"));
        }
    }

    // ── Quick Bracket ──────────────────────────────────────────────────────

    public function testQuickBracketClosesGapsAndGivesTheByesToTheTopSeeds(): void
    {
        $b = (int) $this->ok('CreateQuickBracket', ['Method' => 'single', 'DrawSize' => 8, 'Style' => 'Single Sword'])['Detail'];
        $q = [];
        foreach ([1 => 'Q1', 2 => 'Q2', 3 => 'Q3', 5 => 'Q5', 7 => 'Q7'] as $seat => $alias) {
            $q[$alias] = (int) $this->ok('QuickPlace', ['BracketId' => $b, 'Seed' => $seat, 'Alias' => $alias])['Detail']['ParticipantId'];
        }
        $this->refused('QuickPlace', ['BracketId' => $b, 'Seed' => 3, 'Alias' => 'Late'], 'just filled');
        $this->refused('QuickPlace', ['BracketId' => $b, 'Seed' => 6, 'Alias' => 'Q1'], 'already in this bracket');
        // A fighter added the long way has no seat: they take the lowest empty one (4).
        $q['Long'] = (int) $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => 'Long', 'MundaneId' => 0])['Detail']['ParticipantId'];
        $this->ok('StartQuickBracket', ['BracketId' => $b]);
        $seed = [];
        foreach ($q as $alias => $pid) {
            $seed[$alias] = (int) $this->fixture->value('participant', 'seed', "participant_id = $pid");
        }
        $this->assertSame(['Q1' => 1, 'Q2' => 2, 'Q3' => 3, 'Q5' => 5, 'Q7' => 6, 'Long' => 4], $seed, 'seats 1 2 3 Long 5 7, gaps closed');
        // Six fighters in an eight-slot draw: seeds 1 and 2 have byes; 3 v 6 and 4 v 5.
        $pairs = [];
        $byes = [];
        foreach ($this->matchList($b) as $m) {
            if ($m['BracketSide'] === 'winners' && (int) $m['Round'] === 1) {
                $s = array_map(fn ($x) => array_search((int) $x, $q, true) === false ? 0 : $seed[array_search((int) $x, $q, true)], [$m['Participant1Id'], $m['Participant2Id']]);
                sort($s);
                if ($s[0] === 0) {
                    $byes[] = $s[1];
                } else {
                    $pairs[] = $s;
                }
            }
        }
        sort($byes);
        sort($pairs);
        $this->assertSame([1, 2], $byes);
        $this->assertSame([[3, 6], [4, 5]], $pairs);
        $this->refused('QuickPlace', ['BracketId' => $b, 'Seed' => 7, 'Alias' => 'Too late'], 'already started');
    }

    // ── Pools to Brackets ──────────────────────────────────────────────────

    public function testPoolsToBracketsSkipsTheWithdrawnAndRefusesATieAtTheCut(): void
    {
        // Round robin of 6, strict order S01 > S02 > ... > S06 except S04 and S05 level.
        [$b, $p] = $this->seeded('round-robin', 6);
        foreach ($this->openMatches($b) as $m) {
            $a = (int) $m['Participant1Id'];
            $c = (int) $m['Participant2Id'];
            $pair = [array_search($a, $p, true), array_search($c, $p, true)];
            sort($pair);
            if ($pair === [4, 5]) {
                $this->assertSame(0, (int) $this->post($m, 'tie')['Status']);
                continue;
            }
            $this->win($m, $p[min($pair)]);
        }
        // S03 is disqualified in the pool; S02 withdraws from the event on the roster.
        $this->ok('ReopenBracket', ['BracketId' => $b]);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[3], 'Status' => 'disqualified', 'Mode' => 'forfeit']);
        $this->ok('CompleteBracket', ['BracketId' => $b]);
        $this->ok('UpdateRegistrationStatus', ['ParticipantNumber' => (int) $this->fixture->value('participant', 'participant_number', 'participant_id = ' . $p[2]), 'Status' => 'withdrawn']);
        $s = $this->standings($b);
        $this->assertFalse($s[$p[3]]['Placed'], 'the disqualified fighter is unplaced');

        // Top 2 (S01, then S04 and S05 level for the next place): the cut goes through a tie.
        $r = $this->refused('PoolsToBracket', ['BracketId' => $b, 'Method' => 'single', 'TopX' => 2, 'SeedMethod' => 'standing']);
        $this->assertStringContainsString('S04', self::text($r));
        $this->assertStringContainsString('S05', self::text($r));
        $this->assertMatchesRegularExpression('/tiebreaker|Top \d/i', self::text($r), 'the refusal names the way out');
        $this->assertSame(0, $this->fixture->count('bracket', 'tournament_id = ' . $this->tournament . " AND bracket_id <> $b"), 'nothing created');

        // Top 3 takes S01, S04 and S05: S02 (withdrawn on the roster) and S03 (disqualified) skipped.
        $r = $this->ok('PoolsToBracket', ['BracketId' => $b, 'Method' => 'single', 'TopX' => 3, 'SeedMethod' => 'standing']);
        $new = (int) $r['Detail'];
        $aliases = $this->fixture->pdo()->query('SELECT alias FROM ' . DB_PREFIX . "participant WHERE bracket_id = $new ORDER BY seed")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame('S01', $aliases[0], 'the pool winner is seed 1');
        $this->assertEqualsCanonicalizing(['S01', 'S04', 'S05'], $aliases);
        $this->assertEqualsCanonicalizing([$p[2], $p[3]], array_column($r['LeftOut'], 'ParticipantId'));
        $this->assertSame('active', $this->bracketStatus($new), 'the new bracket is drawn');
        // Seed 1 has the bye; seeds 2 and 3 meet.
        $open = $this->openMatches($new);
        $this->assertCount(1, $open);
        $this->assertNotContains($this->pidIn($new, 'S01'), [(int) $open[0]['Participant1Id'], (int) $open[0]['Participant2Id']]);
    }

    // ── Leaderboard, standings, report, export, profile ────────────────────

    public function testLeaderboardReportExportAndProfileAgreeWithTheStandings(): void
    {
        // The Standings Points dialog always sends all eight places.
        $this->ok('SaveStandingsPoints', ['Points' => [10, 6, 3, 1, 0, 0, 0, 0]]);
        $people = [];
        foreach (['ann', 'bob', 'cat', 'dan', 'eve'] as $s) {
            $people[$s] = (int) $this->fixture->addPlayer($this->park, "tn-lb-$s")['mundane_id'];
        }
        $persona = fn (string $s) => (string) $this->fixture->value('mundane', 'persona', 'mundane_id = ' . $people[$s]);
        $enter = function (int $b, array $who): array {
            $p = [];
            foreach ($who as $s) {
                $p[$s] = (int) $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => '', 'MundaneId' => (int) $s])['Detail']['ParticipantId'];
            }

            return $p;
        };

        // Single: ann, bob, cat, dan seeded in that order; chalk -> ann 1, bob 2, cat & dan 3.
        $se = $this->addBracket('single');
        $sp = array_combine(['ann', 'bob', 'cat', 'dan'], array_values($enter($se, [$people['ann'], $people['bob'], $people['cat'], $people['dan']])));
        $this->ok('ReorderSeeds', ['BracketId' => $se, 'Order' => array_values($sp)]);
        $this->ok('GenerateMatches', ['BracketId' => $se]);
        $seedOf = array_flip(array_values($sp));
        for ($i = 0; $i < 3; $i++) {
            $m = $this->openMatches($se)[0];
            $a = (int) $m['Participant1Id'];
            $c = (int) $m['Participant2Id'];
            $this->win($m, $seedOf[$a] < $seedOf[$c] ? $a : $c);
        }
        // Round robin: eve beats all, then cat, bob, ann.
        $rr = $this->addBracket('round-robin');
        $rp = array_combine(['eve', 'cat', 'bob', 'ann'], array_values($enter($rr, [$people['eve'], $people['cat'], $people['bob'], $people['ann']])));
        $this->ok('GenerateMatches', ['BracketId' => $rr]);
        $order = array_flip(array_values($rp));
        foreach ($this->openMatches($rr) as $m) {
            $a = (int) $m['Participant1Id'];
            $c = (int) $m['Participant2Id'];
            $this->win($m, $order[$a] < $order[$c] ? $a : $c);
        }
        $this->ok('CompleteBracket', ['BracketId' => $rr]);
        // Points: dan 30, ann 20, eve 20 (shared 2nd), bob 5.
        $pt = $this->addBracket('points', ['PointRounds' => 1, 'PointMode' => 'open', 'PointScale' => '']);
        $pp = array_combine(['dan', 'ann', 'eve', 'bob'], array_values($enter($pt, [$people['dan'], $people['ann'], $people['eve'], $people['bob']])));
        $this->ok('GenerateMatches', ['BracketId' => $pt]);
        foreach (['dan' => '30', 'ann' => '20', 'eve' => '20', 'bob' => '5'] as $s => $v) {
            $this->ok('SavePointScore', ['BracketId' => $pt, 'ParticipantId' => $pp[$s], 'Round' => 1, 'Points' => $v]);
        }
        $this->ok('CompleteBracket', ['BracketId' => $pt]);
        // A running ironman earns nothing yet.
        [$im] = $this->seeded('ironman', 3);

        // The oracle's places.
        $places = [
            $se => ['ann' => 1, 'bob' => 2, 'cat' => 3, 'dan' => 3],
            $rr => ['eve' => 1, 'cat' => 2, 'bob' => 3, 'ann' => 4],
            $pt => ['dan' => 1, 'ann' => 2, 'eve' => 2, 'bob' => 4],
        ];
        $ids = [$se => $sp, $rr => $rp, $pt => $pp];
        foreach ($places as $b => $want) {
            $s = $this->standings($b);
            foreach ($want as $who => $place) {
                $this->assertSame($place, (int) $s[$ids[$b][$who]]['Rank'], "bracket $b: $who");
            }
        }
        $pointsFor = [10, 6, 3, 1, 0, 0, 0, 0];
        $lb = [];
        foreach ($places as $want) {
            foreach ($want as $who => $place) {
                $lb[$who] = ($lb[$who] ?? 0) + $pointsFor[$place - 1];
            }
        }
        // ann 10+1+6 = 17, eve 10+6 = 16, dan 3+10 = 13, bob 6+3+1 = 10, cat 3+6 = 9.

        $got = (new Tournament())->GetLeaderboard(['TournamentId' => $this->tournament])['Detail'];
        $board = [];
        foreach ($got['Individuals'] as $row) {
            $board[(int) $row['MundaneId']] = [(float) $row['Points'], (int) $row['Rank']];
        }
        $ranks = self::competitionRanks($lb);
        foreach ($lb as $who => $pts) {
            $this->assertSame([(float) $pts, $ranks[$who]], $board[$people[$who]] ?? null, "leaderboard: $who");
        }
        $this->assertCount(5, $board, 'the running ironman adds nobody');

        // Tournament standings carry the same rows.
        $ts = (new Tournament())->GetTournamentStandings(['TournamentId' => $this->tournament])['Detail'];
        foreach ($places as $b => $want) {
            $rows = [];
            foreach ($ts['Standings'][$b] as $row) {
                $rows[(int) $row['ParticipantId']] = (int) $row['Rank'];
            }
            foreach ($want as $who => $place) {
                $this->assertSame($place, $rows[$ids[$b][$who]], "tournament standings, bracket $b: $who");
            }
        }
        $this->assertSame($got['Individuals'], $ts['Leaderboard']['Individuals']);

        // Report podium.
        $report = new TournamentReport();
        foreach ($places as $b => $want) {
            $podium = [];
            foreach ($report->GetBracketPlacements(['BracketId' => $b])['Placements'] as $row) {
                $podium[(int) $row['ParticipantId']] = (int) $row['Place'];
            }
            $expect = [];
            foreach ($want as $who => $place) {
                if ($place <= ($b === $se ? 4 : 3)) {
                    $expect[$ids[$b][$who]] = $place;
                }
            }
            ksort($podium);
            ksort($expect);
            $this->assertSame($expect, $podium, "report podium, bracket $b");
        }

        // Workbook summary: 1st, 2nd, 3rd columns.
        $summary = $this->workbookSummary();
        $cell = fn (array $who) => implode(', ', array_map($persona, $who));
        $line = fn (string $prefix) => array_values(array_filter($summary, fn ($r) => str_starts_with($r[0] ?? '', $prefix)));
        $names = fn (string $c) => array_values(array_filter(array_map('trim', explode(',', $c))));
        $seRow = $line('#1 ')[0];
        $this->assertSame([$persona('ann')], $names($seRow[6]));
        $this->assertSame([$persona('bob')], $names($seRow[7]));
        $this->assertEqualsCanonicalizing($names($cell(['cat', 'dan'])), $names($seRow[8]));
        $ptRow = $line('#3 ')[0];
        $this->assertSame([$persona('dan')], $names($ptRow[6]));
        $this->assertEqualsCanonicalizing($names($cell(['ann', 'eve'])), $names($ptRow[7]), 'the shared 2nd place');

        // A player's profile history shows the same places.
        $hist = [];
        foreach ((new Tournament())->GetPlayerHistory(['MundaneId' => $people['ann']])['Detail'] as $row) {
            $hist[(int) $row['BracketId']] = $row['Placement'];
        }
        $this->assertSame(1, $hist[$se]);
        $this->assertSame(4, $hist[$rr]);
        $this->assertSame(2, $hist[$pt]);
    }

    // ── Copy bracket ───────────────────────────────────────────────────────

    public function testCopyingARunningBracketCarriesEntrantsSeedsAndRostersButNoResults(): void
    {
        [$b, $p] = $this->seeded('single', 5);
        $this->win($this->openMatches($b)[0], (int) $this->openMatches($b)[0]['Participant1Id']);
        $this->ok('UpdateParticipantStatus', ['BracketId' => $b, 'ParticipantId' => $p[5], 'Status' => 'withdrawn', 'Mode' => '']);
        $copy = (int) $this->ok('AddBracket', ['CopyOfId' => $b])['Detail'];
        $this->assertSame('setup', $this->bracketStatus($copy));
        $this->assertSame(0, $this->fixture->count('match', "bracket_id = $copy"), 'no matches, no results');
        $rows = $this->fixture->pdo()->query('SELECT alias, seed, status FROM ' . DB_PREFIX . "participant WHERE bracket_id = $copy ORDER BY seed")->fetchAll(PDO::FETCH_NUM);
        $this->assertSame([['S01', 1, 'active'], ['S02', 2, 'active'], ['S03', 3, 'active'], ['S04', 4, 'active'], ['S05', 5, 'active']], array_map(fn ($r) => [$r[0], (int) $r[1], (string) $r[2]], $rows), 'same entrants in the same seeds, all active again');
        $this->ok('GenerateMatches', ['BracketId' => $copy]);
        $this->assertCount(2, $this->openMatches($copy), 'five fighters, three byes: 4 v 5 and 2 v 3 open');

        // A team bracket in play: every team, its roster and team number go across, and the copy plays.
        $t = $this->addBracket('round-robin', ['Participants' => 'team']);
        $teams = [];
        for ($i = 1; $i <= 3; $i++) {
            $members = [];
            foreach (['a', 'b'] as $x) {
                $members[] = ['MundaneId' => (int) $this->fixture->addPlayer($this->park, "tn-cp$i$x")['mundane_id']];
            }
            $teams[] = (int) $this->ok('AddParticipant', ['BracketId' => $t, 'Alias' => "Team $i", 'MundaneId' => 0, 'Members' => $members])['Detail']['ParticipantId'];
        }
        $this->ok('GenerateMatches', ['BracketId' => $t]);
        $this->win($this->openMatches($t)[0], (int) $this->openMatches($t)[0]['Participant1Id']);
        $tc = (int) $this->ok('AddBracket', ['CopyOfId' => $t])['Detail'];
        $roster = fn (int $bid) => $this->fixture->pdo()->query('SELECT pt.name, pt.team_number, COUNT(ptm.mundane_id) FROM ' . DB_PREFIX . 'participant_teams pt LEFT JOIN ' . DB_PREFIX . "participant_team_members ptm ON ptm.team_id = pt.team_id WHERE pt.bracket_id = $bid GROUP BY pt.team_id, pt.name, pt.team_number ORDER BY pt.team_number")->fetchAll(PDO::FETCH_NUM);
        $this->assertSame($roster($t), $roster($tc));
        $this->assertCount(3, $roster($tc));
        $this->ok('GenerateMatches', ['BracketId' => $tc]);
        foreach ($this->openMatches($tc) as $m) {
            $this->win($m, (int) $m['Participant1Id']);
        }
        $this->assertSame('complete', $this->bracketStatus($tc));
        $this->assertSame('active', $this->bracketStatus($t), 'the source is untouched');
    }

    // ── Concurrent team adds ────────────────────────────────────────────────

    public function testTeamsAddedAtTheSameMomentToOneBracketAreAllSavedOnce(): void
    {
        $b = $this->addBracket('single', ['Participants' => 'team']);
        $script = tempnam(sys_get_temp_dir(), 'tnl1b');
        file_put_contents($script, '<?php
require ' . var_export(ORK3_ROOT . '/tests/bootstrap.php', true) . ';
[, $token, $tid, $bid, $at, $name, $m1, $m2] = $argv;
while (microtime(true) < (float) $at) { usleep(200); }
$r = (new Tournament())->AddParticipant(["Token" => $token, "TournamentId" => (int) $tid, "BracketId" => (int) $bid, "Alias" => $name,
    "UnitId" => 0, "ParkId" => 0, "KingdomId" => 0, "MundaneId" => 0, "Members" => [["MundaneId" => (int) $m1], ["MundaneId" => (int) $m2]]]);
echo json_encode(["ok" => (int) ($r["Status"] ?? 1) === 0, "pid" => (int) ($r["Detail"]["ParticipantId"] ?? 0), "r" => $r]), "\n";
');
        try {
            $ok = [];
            for ($round = 0; $round < 3; $round++) {
                $at = sprintf('%.4f', microtime(true) + 1.2);
                $kids = [];
                // Three different teams, and the third sent twice at once (two reeves, one team).
                $gold = [];
                foreach (["Red$round", "Blue$round", "Gold$round", "Gold$round"] as $k => $name) {
                    if ($k === 3) {
                        [$m1, $m2] = $gold;
                    } else {
                        $m1 = (int) $this->fixture->addPlayer($this->park, "tn-l1-$round-$k-a")['mundane_id'];
                        $m2 = (int) $this->fixture->addPlayer($this->park, "tn-l1-$round-$k-b")['mundane_id'];
                        $gold = [$m1, $m2];
                    }
                    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', $script, $this->token, (string) $this->tournament, (string) $b, $at, $name, (string) $m1, (string) $m2], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                    $kids[] = [$name, $proc, $pipes];
                }
                $saved = [];
                foreach ($kids as [$name, $proc, $pipes]) {
                    $line = (string) stream_get_contents($pipes[1]);
                    $err = (string) stream_get_contents($pipes[2]);
                    $this->assertSame(0, proc_close($proc), "child failed: $line $err");
                    $res = json_decode(trim($line), true);
                    $this->assertIsArray($res, "child said: $line $err");
                    if ($res['ok']) {
                        $this->assertSame(1, $this->fixture->count('participant', 'participant_id = ' . (int) $res['pid']), "$name reported saved but is missing");
                        $saved[] = $name;
                    }
                }
                sort($saved);
                $this->assertSame(["Blue$round", "Gold$round", "Red$round"], $saved, 'each different team saved; the same team only once');
                $ok = array_merge($ok, $saved);
            }
        } finally {
            @unlink($script);
        }
        $this->assertSame(9, $this->fixture->count('participant', "bracket_id = $b"));
        $this->assertSame(9, $this->fixture->count('participant_teams', "bracket_id = $b"), 'one team record per team');
        $this->assertSame(18, $this->fixture->count('participant_team_members', 'team_id IN (SELECT team_id FROM ' . DB_PREFIX . "participant_teams WHERE bracket_id = $b)"), 'two members each');
        $nums = $this->fixture->pdo()->query('SELECT team_number FROM ' . DB_PREFIX . "participant_teams WHERE bracket_id = $b")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertCount(9, array_unique($nums), 'distinct team numbers');
        $this->assertSame(0, $this->fixture->count('participant_teams', 'tournament_id = ' . $this->tournament . ' AND participant_id NOT IN (SELECT participant_id FROM ' . DB_PREFIX . 'participant)'), 'no orphan team rows');
    }

    // ── helpers ────────────────────────────────────────────────────────────

    private function pidIn(int $bracket, string $alias): int
    {
        return (int) $this->fixture->value('participant', 'participant_id', "bracket_id = $bracket AND alias = " . $this->fixture->pdo()->quote($alias));
    }

    /** @return list<list<string>> rows of the workbook's Summary & Standings sheet */
    private function workbookSummary(): array
    {
        $r = (new TournamentExport())->BuildWorkbook(['TournamentId' => $this->tournament]);
        $this->assertSame(0, $r['Status']['Status']);
        $bytes = (string) file_get_contents($r['Path']);
        $parts = [];
        for ($at = 0; substr($bytes, $at, 4) === "PK\x03\x04";) {
            $h = unpack('Vsize', substr($bytes, $at + 18, 4));
            $n = unpack('vname/vextra', substr($bytes, $at + 26, 4));
            $name = substr($bytes, $at + 30, $n['name']);
            $from = $at + 30 + $n['name'] + $n['extra'];
            $parts[$name] = substr($bytes, $from, $h['size']);
            $at = $from + $h['size'];
        }
        $shared = [];
        if (isset($parts['xl/sharedStrings.xml'])) {
            foreach (simplexml_load_string($parts['xl/sharedStrings.xml'])->si as $si) {
                $shared[] = (string) $si->t;
            }
        }
        $book = simplexml_load_string($parts['xl/workbook.xml']);
        $i = 0;
        foreach ($book->sheets->sheet as $sheet) {
            $i++;
            if ((string) $sheet['name'] !== 'Summary & Standings') {
                continue;
            }
            $rows = [];
            foreach (simplexml_load_string($parts["xl/worksheets/sheet$i.xml"])->sheetData->row as $row) {
                $cells = [];
                foreach ($row->c as $c) {
                    preg_match('/^[A-Z]+/', (string) $c['r'], $m);
                    $col = 0;
                    foreach (str_split($m[0]) as $letter) {
                        $col = $col * 26 + ord($letter) - 64;
                    }
                    while (count($cells) < $col - 1) {
                        $cells[] = '';
                    }
                    $type = (string) $c['t'];
                    $cells[] = $type === 'inlineStr' ? (string) $c->is->t : ($type === 's' ? $shared[(int) $c->v] : (string) $c->v);
                }
                $rows[] = $cells;
            }

            return $rows;
        }
        $this->fail('no Summary & Standings sheet');
    }
}
