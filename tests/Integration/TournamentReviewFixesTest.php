<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Support/LegendFixture.php';
require_once dirname(__DIR__) . '/Support/TournamentHarness.php';

/**
 * Regressions from the tournament module review: checks that must run under the tournament
 * lock, authority over events, identities in public feeds, and corrections that were blocked.
 */
final class TournamentReviewFixesTest extends TestCase
{
    use TournamentHarness;

    /**
     * Runs $fn while another connection holds the tournament row, changes something with $sql
     * and commits: $fn passes any check it makes before the lock on the old state, and must
     * notice the new state once it holds the lock.
     */
    private function racing(string $sql, callable $fn): array
    {
        $code = sprintf(
            '$p = new PDO("mysql:host=%s;port=%d;dbname=%s", "%s", "%s"); $p->beginTransaction();'
            . ' $p->query("SELECT tournament_id FROM %stournament WHERE tournament_id = %d FOR UPDATE")->fetchAll();'
            . ' echo "locked\n"; usleep(600000); $p->exec(%s); $p->commit();',
            DB_HOSTNAME,
            DB_PORT,
            DB_DATABASE,
            DB_USERNAME,
            DB_PASSWORD,
            DB_PREFIX,
            $this->tournament,
            var_export($sql, true)
        );
        $proc = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        try {
            $this->assertSame("locked\n", fgets($pipes[1]));
            $t0 = microtime(true);
            $r = $fn();
            $this->assertGreaterThan(0.3, microtime(true) - $t0, 'the call waited for the other change');
        } finally {
            stream_get_contents($pipes[1]);
            $this->assertSame('', stream_get_contents($pipes[2]));
            proc_close($proc);
        }

        return $r;
    }

    private function assertRefused(array $r, string $needle): void
    {
        $this->assertNotSame(0, (int) $r['Status'], json_encode($r));
        $this->assertStringContainsString($needle, self::text($r));
    }

    private function tournamentRow(string $column, ?int $tid = null): mixed
    {
        return $this->fixture->value('tournament', $column, 'tournament_id = ' . ($tid ?? $this->tournament));
    }

    /** @return array<string, mixed> */
    private function newTournament(array $extra = []): array
    {
        return $extra + [
            'Name' => 'Review Fixture Cup', 'Description' => '', 'Url' => '', 'When' => '2031-04-05',
            'KingdomId' => $this->kingdom, 'ParkId' => $this->park, 'EventCalendarDetailId' => 0,
        ];
    }

    private function create(array $extra = [], ?string $token = null): array
    {
        $r = (new Tournament())->CreateTournament($this->newTournament($extra) + ['Token' => $token ?? $this->token]);
        if ((int) $r['Status'] === 0) {
            $this->extraTournaments[] = (int) $r['Detail'];
            $this->created[] = (int) $r['Detail'];
        }

        return $r;
    }

    /** @var list<int> tournaments the fixture does not know, removed after each test */
    private array $created = [];

    #[\PHPUnit\Framework\Attributes\After]
    protected function removeCreated(): void
    {
        if ($this->created) {
            $pdo = LegendFixture::create()->pdo();
            foreach ($this->created as $tid) {
                $pdo->exec('DELETE FROM ' . DB_PREFIX . 'tournament WHERE tournament_id = ' . $tid);
            }
        }
    }

    // ── Checks under the lock ────────────────────────────────────────────────

    public function testGenerateSeesAWithdrawalThatLandedWhileItWaited(): void
    {
        [$b, $p] = $this->seeded('single', 4, [], false);
        $r = $this->racing(
            'UPDATE ' . DB_PREFIX . "participant SET status = 'withdrawn' WHERE participant_id = {$p[4]}",
            fn () => $this->call('GenerateMatches', ['BracketId' => $b])
        );
        $this->assertSame(0, (int) $r['Status'], json_encode($r));
        foreach ($this->matchList($b) as $m) {
            $this->assertNotContains($p[4], [(int) $m['Participant1Id'], (int) $m['Participant2Id']], 'the withdrawn fighter is not drawn');
        }
    }

    public function testRemovingARegistrantSeesABracketThatJustStarted(): void
    {
        $b = $this->addBracket('single');
        $this->ok('RegisterParticipant', ['Alias' => 'Ann', 'MundaneId' => 0]);
        $this->ok('AssignToBracket', ['BracketId' => $b, 'ParticipantNumbers' => [1]]);
        $r = $this->racing(
            'UPDATE ' . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $b",
            fn () => $this->call('RemoveRegistrant', ['ParticipantNumber' => 1])
        );
        $this->assertNotSame(0, (int) $r['Status']);
        $this->assertSame(2, $this->fixture->count('participant', 'tournament_id = ' . $this->tournament));
    }

    public function testRemovingATeamSeesABracketThatJustStarted(): void
    {
        $b = $this->addBracket('single', ['Participants' => 'team']);
        $m = $this->fixture->addPlayer($this->park, 'rvteam')['mundane_id'];
        $this->ok('RegisterTeam', ['Name' => 'Blue', 'Members' => [['MundaneId' => $m]]]);
        $this->ok('AssignTeamToBracket', ['BracketId' => $b, 'TeamNumbers' => [1]]);
        $r = $this->racing(
            'UPDATE ' . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $b",
            fn () => $this->call('RemoveRegisteredTeam', ['TeamNumber' => 1])
        );
        $this->assertNotSame(0, (int) $r['Status']);
        $this->assertSame(2, $this->fixture->count('participant_teams', 'tournament_id = ' . $this->tournament));
    }

    public function testUpdateBracketSeesADrawThatJustLanded(): void
    {
        [$b] = $this->seeded('single', 4, [], false);
        $r = $this->racing(
            'UPDATE ' . DB_PREFIX . "bracket SET status = 'active' WHERE bracket_id = $b",
            fn () => $this->call('UpdateBracket', ['BracketId' => $b, 'Style' => 'Single Sword', 'StyleNote' => '', 'Method' => 'double', 'DurationMinutes' => 0, 'BestOf' => 1])
        );
        $this->assertNotSame(0, (int) $r['Status']);
        $this->assertSame('single', (string) $this->fixture->value('bracket', 'method', "bracket_id = $b"));
        $this->assertSame('active', $this->bracketStatus($b));
    }

    public function testAFailedSaveIsNotReportedAsSaved(): void
    {
        [$b] = $this->seeded('single', 2, [], false);
        $t = new Tournament();
        $save = new ReflectionMethod($t, 'txSave');
        $tx = new ReflectionMethod($t, 'tnTransaction');
        $record = new class () {
            public function save(): void
            {
                trigger_error('PDOStatement::execute(): SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry', E_USER_WARNING);
            }
        };
        $r = $tx->invoke($t, $this->tournament, function () use ($t, $save, $record, $b) {
            $this->fixture->value('bracket', 'status', "bracket_id = $b");
            $save->invoke($t, $record);

            return Success(true);
        });
        $this->assertNotSame(0, (int) $r['Status']);
    }

    // ── Regenerate ───────────────────────────────────────────────────────────

    public function testARefusedRegenerateKeepsTheResults(): void
    {
        [$b, $p] = $this->seeded('double', 3);
        $this->win($this->openMatches($b)[0], (int) $this->openMatches($b)[0]['Participant1Id']);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "participant SET status = 'withdrawn' WHERE participant_id = {$p[3]}");
        $before = $this->matchList($b);
        $plan = (new Tournament())->GetDrawPlan(['BracketId' => $b])['Detail'];
        $this->assertStringContainsString('at least 3', $plan['Refusal']);
        $r = $this->refused('RegenerateMatches', ['BracketId' => $b], 'at least 3');
        $this->assertStringContainsString($plan['Refusal'], self::text($r), 'the plan and the refusal say the same');
        $this->assertEquals($before, $this->matchList($b));
        $this->assertSame('active', $this->bracketStatus($b));
    }

    public function testRegenerateDrawsAgainOnceForARetriedAction(): void
    {
        [$b] = $this->seeded('single', 4);
        $first = $this->openMatches($b)[0];
        $this->win($first, (int) $first['Participant1Id']);
        $this->assertSame($b, (int) $this->ok('RegenerateMatches', ['BracketId' => $b, 'ActionId' => 'regen-1'])['Detail']);
        $drawn = $this->matchList($b);
        $this->assertCount(2, $this->openMatches($b), 'a fresh first round');
        $this->assertNotContains($first['MatchId'], array_column($drawn, 'MatchId'));
        $this->ok('RegenerateMatches', ['BracketId' => $b, 'ActionId' => 'regen-1']);
        $this->assertEquals($drawn, $this->matchList($b), 'the retry changes nothing');
        $this->assertSame('', (new Tournament())->GetDrawPlan(['BracketId' => $b])['Detail']['Refusal']);
    }

    public function testRegenerateNeedsAManager(): void
    {
        [$b] = $this->seeded('single', 2);
        $r = (new Tournament())->RegenerateMatches(['Token' => '', 'TournamentId' => $this->tournament, 'BracketId' => $b]);
        $this->assertNotSame(0, (int) $r['Status']);
        $this->assertSame('active', $this->bracketStatus($b));
    }

    // ── Copy ─────────────────────────────────────────────────────────────────

    public function testACopyKeepsSettingsLevelsAndTournamentWithdrawals(): void
    {
        $b = $this->addBracket('single');
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "bracket SET first_round_mode = 'play-in' WHERE bracket_id = $b");
        foreach (['Ann', 'Ben', 'Cat'] as $alias) {
            $this->ok('RegisterParticipant', ['Alias' => $alias, 'MundaneId' => 0]);
        }
        $this->ok('AssignToBracket', ['BracketId' => $b, 'ParticipantNumbers' => [1, 2, 3]]);
        $pdo = $this->fixture->pdo();
        $pdo->exec('UPDATE ' . DB_PREFIX . "participant SET warrior_level = 7, griffon_level = 3 WHERE bracket_id = $b");
        $pdo->exec('UPDATE ' . DB_PREFIX . "participant SET status = 'withdrawn' WHERE tournament_id = {$this->tournament} AND participant_number = 2");
        $pdo->exec('UPDATE ' . DB_PREFIX . "participant SET status = 'withdrawn' WHERE bracket_id = $b AND participant_number = 3");
        $copy = (int) $this->ok('AddBracket', ['CopyOfId' => $b])['Detail'];
        $this->assertSame('play-in', (string) $this->fixture->value('bracket', 'first_round_mode', "bracket_id = $copy"));
        $this->assertSame(3, $this->fixture->count('participant', "bracket_id = $copy AND warrior_level = 7 AND griffon_level = 3"));
        foreach ([1 => 'active', 2 => 'withdrawn', 3 => 'active'] as $num => $status) {
            $this->assertSame($status, (string) $this->fixture->value('participant', 'status', "bracket_id = $copy AND participant_number = $num"));
        }
    }

    // ── Create and edit ──────────────────────────────────────────────────────

    public function testCreatingTheSameTournamentTwiceIsRefused(): void
    {
        $this->assertSame(0, (int) $this->create()['Status']);
        $this->assertRefused($this->create(['Name' => ' Review Fixture Cup ']), 'already exists on that date');
        $this->assertSame(0, (int) $this->create(['When' => '2031-04-06'])['Status'], 'another date is another tournament');
    }

    #[DataProvider('badUrls')]
    public function testOnlyWebLinksAreSaved(string $url): void
    {
        $this->assertRefused($this->create(['Url' => $url]), 'http');
        $this->refused('UpdateTournament', ['Url' => $url], 'http');
        $this->ok('UpdateTournament', ['Url' => 'https://example.com/x']);
        $this->ok('UpdateTournament', ['Url' => '']);
    }

    /** @return array<string, array{0: string}> */
    public static function badUrls(): array
    {
        return ['script' => ['javascript:alert(1)'], 'data' => ['data:text/html,x'], 'bare' => ['example.com'], 'no host' => ['https://']];
    }

    public function testFieldsNotSentKeepTheirValues(): void
    {
        $detail = $this->fixture->futureEvent($this->park, 'keep');
        $this->ok('UpdateTournament', ['Description' => 'Bring water', 'Url' => 'https://example.com', 'EventCalendarDetailId' => $detail]);
        $when = $this->tournamentRow('date_time');
        $this->ok('UpdateTournament', ['Name' => 'Renamed Open']);
        $this->assertSame('Renamed Open', $this->tournamentRow('name'));
        $this->assertSame('Bring water', $this->tournamentRow('description'));
        $this->assertSame('https://example.com', $this->tournamentRow('url'));
        $this->assertSame($when, $this->tournamentRow('date_time'));
        $this->assertSame($detail, (int) $this->tournamentRow('event_calendardetail_id'));
        $this->assertSame($this->park, (int) $this->tournamentRow('park_id'));
    }

    public function testLinkingAndUnlinkingAnEventNeedsRightsOnIt(): void
    {
        $foreignPark = $this->fixture->parkOutsideKingdom($this->kingdom);
        $foreign = $this->fixture->futureEvent($foreignPark, 'foreign');
        $own     = $this->fixture->futureEvent($this->park, 'own');
        $officer = $this->fixture->addSession($this->fixture->addParkOfficer($this->park));

        $this->assertRefused($this->create(['EventCalendarDetailId' => $foreign], $officer), 'edit rights on that event');
        $this->assertSame(0, (int) $this->create(['EventCalendarDetailId' => $own], $officer)['Status']);

        $asOfficer = ['Token' => $officer];
        $this->refused('UpdateTournament', $asOfficer + ['EventCalendarDetailId' => $foreign], 'edit rights on that event');
        $this->ok('UpdateTournament', ['EventCalendarDetailId' => $foreign]);
        $this->refused('UpdateTournament', $asOfficer + ['EventCalendarDetailId' => 0], 'edit rights on that event');
        $this->refused('UpdateTournament', $asOfficer + ['EventCalendarDetailId' => $own], 'edit rights on that event');
        $this->assertSame($foreign, (int) $this->tournamentRow('event_calendardetail_id'));
        $this->ok('UpdateTournament', $asOfficer + ['Name' => 'Still editable', 'EventCalendarDetailId' => $foreign]);
    }

    public function testALinkToADeletedEventCanBeKeptOrRemoved(): void
    {
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . 'tournament SET event_calendardetail_id = 2000000000 WHERE tournament_id = ' . $this->tournament);
        $officer = ['Token' => $this->fixture->addSession($this->fixture->addParkOfficer($this->park))];
        $this->ok('UpdateTournament', $officer + ['Name' => 'Kept', 'EventCalendarDetailId' => 2000000000]);
        $this->ok('UpdateTournament', $officer + ['EventCalendarDetailId' => 0]);
        $this->assertSame(0, (int) $this->tournamentRow('event_calendardetail_id'));
    }

    public function testAnEditOverSomeoneElsesChangeIsStale(): void
    {
        $this->ok('UpdateTournament', ['Description' => "Line one\r\nLine two"]);
        $d = $this->ok('GetTournamentDetails', [])['Detail'];
        $this->assertSame(
            ['Name', 'Description', 'Url', 'When', 'ParkId', 'KingdomId', 'EventCalendarDetailId', 'ParkName', 'EventLabel'],
            array_keys($d)
        );
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d$/', $d['When']);
        $seen = ['Description' => "Line one\nLine two"] + $d;
        $this->ok('UpdateTournament', ['Name' => 'First edit', 'Seen' => $seen]);
        $r = $this->refused('UpdateTournament', ['Name' => 'Second edit', 'Seen' => $seen], 'changed the name while');
        $this->assertTrue($r['Stale']);
        $this->assertSame('First edit', $this->tournamentRow('name'));

        $anon = (new Tournament())->GetTournamentDetails(['TournamentId' => $this->tournament, 'Token' => '']);
        $this->assertNotSame(0, (int) $anon['Status'], 'managers only');
    }

    // ── Public feeds ─────────────────────────────────────────────────────────

    public function testTheChangeFeedNamesPeopleOnlyToThoseWhoMaySee(): void
    {
        $m = $this->fixture->addPlayer($this->park, 'rvreeve')['mundane_id'];
        $this->ok('AddReeve', ['MundaneId' => $m, 'Role' => 'bracket_runner']);
        $viewer = $this->fixture->addSession($this->fixture->addPlayer($this->park, 'rvviewer')['mundane_id']);
        $reeveEvent = function (string $token): array {
            $events = (new Tournament())->GetChanges(['TournamentId' => $this->tournament, 'Since' => 0, 'Token' => $token])['Detail']['Events'];

            return array_values(array_filter($events, fn ($e) => str_starts_with($e['Type'], 'reeve_')))[0];
        };
        foreach (['', 'not-a-token'] as $token) {
            $e = $reeveEvent($token);
            $this->assertNull($e['ActorId']);
            $this->assertSame('', $e['ActorName']);
            $this->assertArrayNotHasKey('mundane_id', $e['Payload']);
        }
        $e = $reeveEvent($viewer);
        $this->assertGreaterThan(0, $e['ActorId']);
        $this->assertArrayNotHasKey('mundane_id', $e['Payload']);
        $this->assertSame($m, (int) $reeveEvent($this->token)['Payload']['mundane_id']);
    }

    /** One request may log two events: both name who did it, and each has its own ActionId. */
    public function testEveryLoggedEventNamesItsActorAndAction(): void
    {
        [$b] = $this->seeded('single', 2);
        $m = $this->openMatches($b)[0];
        $this->win($m, (int) $m['Participant1Id']);
        $this->ok('CompleteBracket', ['BracketId' => $b, 'ActionId' => 'done-1']);
        $this->ok('UpdateBracket', ['BracketId' => $b, 'StyleNote' => 'after', 'ActionId' => 'note-1']);
        $this->ok('ResetMatch', ['BracketId' => $b, 'MatchId' => $m['MatchId'], 'ActionId' => 'reset-1']);
        $rows = $this->fixture->pdo()->query('SELECT type, action_id, actor_id FROM ' . DB_PREFIX . "tournament_event
            WHERE bracket_id = $b AND action_id IS NOT NULL ORDER BY seq DESC LIMIT 4")->fetchAll(PDO::FETCH_ASSOC);
        $this->assertSame([
            'match_reset' => 'reset-1', 'bracket_reopened' => 'reset-1:reopen',
            'bracket_updated' => 'note-1', 'bracket_finalized' => 'done-1',
        ], array_column($rows, 'action_id', 'type'));
        foreach ($rows as $row) {
            $this->assertGreaterThan(0, (int) $row['actor_id'], $row['type']);
        }
    }

    public function testAnActorWithoutAPersonaIsNeverNamedByLegalName(): void
    {
        $m = $this->fixture->addPlayer($this->park, 'rvnoname')['mundane_id'];
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "mundane SET persona = '', given_name = 'Legal', surname = 'Name' WHERE mundane_id = $m");
        $t = new Tournament();
        $this->assertSame('', (new ReflectionMethod($t, 'tnActorName'))->invoke($t, $m));
    }

    public function testDraftEventsAreFoundOnlyByTheirEditors(): void
    {
        $detail = $this->fixture->futureEvent($this->park, 'rvdraft');
        $event  = $this->fixture->eventIdForDetail($detail);
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "event SET name = 'Zyxdraft Review', status = 'draft' WHERE event_id = $event");
        $officer = $this->fixture->addSession($this->fixture->addParkOfficer($this->park));
        $viewer  = $this->fixture->addSession($this->fixture->addPlayer($this->park, 'rvsearch')['mundane_id']);
        $find = fn (string $token) => count((new Tournament())->SearchEvents('Zyxdraft', 0, 0, $token)['Detail']);
        $this->assertSame(0, $find(''));
        $this->assertSame(0, $find($viewer));
        $this->assertSame(1, $find($officer));
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "event SET status = 'published' WHERE event_id = $event");
        $this->assertSame(1, $find(''));
    }

    public function testListsNeedABracketOrTournament(): void
    {
        foreach (['GetParticipants', 'GetMatches'] as $method) {
            $this->assertNotSame(0, (int) (new Tournament())->$method([])['Status'], $method);
            $this->assertSame(0, (int) (new Tournament())->$method(['TournamentId' => $this->tournament])['Status'], $method);
        }
    }

    // ── Roster, resets, ironman ──────────────────────────────────────────────

    public function testRemovingARegistrationRowFollowsTheRosterRules(): void
    {
        $b = $this->addBracket('single');
        foreach (['Ann', 'Ben', 'Cat'] as $alias) {
            $this->ok('RegisterParticipant', ['Alias' => $alias, 'MundaneId' => 0]);
        }
        $this->ok('AssignToBracket', ['BracketId' => $b, 'ParticipantNumbers' => [1, 2]]);
        $row = fn (int $n) => (int) $this->fixture->value('participant', 'participant_id', "tournament_id = {$this->tournament} AND bracket_id IS NULL AND participant_number = $n");
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        $this->refused('RemoveParticipant', ['ParticipantId' => $row(1)]);
        $this->assertSame(2, $this->fixture->count('participant', "tournament_id = {$this->tournament} AND participant_number = 1"));
        $cat = $row(3);
        $this->assertSame($cat, (int) $this->ok('RemoveParticipant', ['ParticipantId' => $cat])['Detail']);
        $this->assertSame(0, $this->fixture->count('participant', "participant_id = $cat"));
    }

    public function testAnAutomaticGrandFinalDoesNotBlockCorrectingTheLosersFinal(): void
    {
        [$b, $p] = $this->seeded('double', 4);
        $lbFinal = null;
        while ($open = $this->openMatches($b)) {
            $m = $open[0];
            $pair = [(int) $m['Participant1Id'], (int) $m['Participant2Id']];
            if (!in_array($p[1], $pair, true) && count($open) === 1 && $m['BracketSide'] === 'losers' && (int) $m['Round'] === 2) {
                $lbFinal = $m;
                break;
            }
            $this->win($m, min($pair));
        }
        $this->assertNotNull($lbFinal);
        $this->assertSame(0, (int) $this->setStatus($b, $p[1], 'withdrawn')['Status']);
        $this->win($lbFinal, (int) $lbFinal['Participant1Id']);
        $gf = array_values(array_filter($this->matchList($b), fn ($m) => $m['BracketSide'] === 'grand-final'));
        $this->assertNotSame('', (string) $gf[0]['Result'], 'the Grand Final settled by itself');

        $now = array_values(array_filter($this->matchList($b), fn ($m) => (int) $m['MatchId'] === (int) $lbFinal['MatchId']))[0];
        $this->assertSame('', (string) ($now['ResetBlocked'] ?? ''), json_encode($now));
        $this->ok('ResetMatch', ['MatchId' => $lbFinal['MatchId']]);
        $this->win($lbFinal, (int) $lbFinal['Participant2Id']);
        $gf = array_values(array_filter($this->matchList($b), fn ($m) => $m['BracketSide'] === 'grand-final'));
        $this->assertContains((int) $lbFinal['Participant2Id'], [(int) $gf[0]['Participant1Id'], (int) $gf[0]['Participant2Id']]);
        $this->assertNotSame('', (string) $gf[0]['Result'], 'and settles again for the corrected finalist');
    }

    public function testIronmanFightsAreCheckedUnderTheLock(): void
    {
        [$b, $p] = $this->seeded('ironman', 3);
        $fight = fn () => $this->call('RecordIronmanWin', ['BracketId' => $b, 'WinnerId' => $p[1], 'RingNumber' => 1]);
        $r = $this->racing('UPDATE ' . DB_PREFIX . "participant SET status = 'withdrawn' WHERE participant_id = {$p[1]}", $fight);
        $this->assertRefused($r, 'withdrawn');

        [$rr, $q] = $this->seeded('round-robin', 3);
        $this->refused('RecordIronmanWin', ['BracketId' => $rr, 'WinnerId' => $q[1], 'RingNumber' => 1], 'ironman');
    }

    public function testAFightAfterTimeIsUpIsRefused(): void
    {
        [$b, $p] = $this->seeded('ironman', 3, ['DurationMinutes' => 5]);
        $this->ok('IronmanTimer', ['BracketId' => $b, 'Op' => 'start']);
        $startedAgo = function (int $seconds) use ($b): void {
            $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "tournament_event SET payload = JSON_SET(payload, '$.since', " . (time() - $seconds) . ") WHERE bracket_id = $b AND type = 'ironman_timer'");
        };
        $win = ['BracketId' => $b, 'WinnerId' => $p[1], 'RingNumber' => 1];
        $startedAgo(305);
        $this->ok('RecordIronmanWin', $win);
        $startedAgo(330);
        $this->refused('RecordIronmanWin', $win, 'Time is up');
    }

    // ── Reports and standings ────────────────────────────────────────────────

    public function testTheProvisionalBoardSaysWhenThereIsAResult(): void
    {
        [$b] = $this->seeded('round-robin', 3);
        $flag = fn () => (new Tournament())->GetTournamentStandings(['TournamentId' => $this->tournament])['Detail']['Leaderboard']['Provisional']['HasResults'];
        $this->assertFalse($flag());
        $m = $this->openMatches($b)[0];
        $this->win($m, (int) $m['Participant1Id']);
        $this->assertTrue($flag());
    }

    public function testAPointsBracketHasAResultOnceAScoreIsEntered(): void
    {
        [$b, $p] = $this->seeded('points', 2, ['PointRounds' => 1, 'PointMode' => 'open', 'PointScale' => '']);
        $flag = fn () => (new Tournament())->GetTournamentStandings(['TournamentId' => $this->tournament])['Detail']['Leaderboard']['Provisional']['HasResults'];
        $this->assertFalse($flag());
        $this->ok('SavePointScore', ['BracketId' => $b, 'ParticipantId' => $p[1], 'Round' => 1, 'Points' => '3']);
        $this->assertTrue($flag());
    }

    public function testWinPercentLeavesOutByes(): void
    {
        $b = $this->addBracket('single');
        $ids = [];
        foreach ([1, 2, 3] as $i) {
            $m = $this->fixture->addPlayer($this->park, 'rvbye' . $i)['mundane_id'];
            $ids[$m] = (int) $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => '', 'MundaneId' => $m])['Detail']['ParticipantId'];
        }
        $this->ok('ReorderSeeds', ['BracketId' => $b, 'Order' => array_values($ids)]);
        $this->ok('GenerateMatches', ['BracketId' => $b]);
        while ($open = $this->openMatches($b)) {
            $this->win($open[0], max((int) $open[0]['Participant1Id'], (int) $open[0]['Participant2Id']));
        }
        // Seed 1 had a bye, then lost the final: one fought match, none won.
        $top = array_key_first($ids);
        $scope = ['KingdomId' => $this->kingdom, 'ParkId' => $this->park];
        $board = array_column((new TournamentReport())->GetFighterLeaderboard($scope + ['Limit' => 500])['Fighters'] ?? [], null, 'MundaneId');
        $this->assertArrayHasKey($top, $board);
        $this->assertEquals(0, $board[$top]['WinPct']);
    }

    public function testTheTrendIgnoresDatelessTournamentsAndNamesMethods(): void
    {
        $this->addBracket('round-robin');
        $zero = $this->fixture->addTournament($this->kingdom, $this->park, '2030-01-01 00:00:00');
        $this->fixture->pdo()->exec("SET SESSION sql_mode = ''");
        $this->fixture->pdo()->exec('UPDATE ' . DB_PREFIX . "tournament SET date_time = '0000-00-00 00:00:00' WHERE tournament_id = $zero");
        $old = $this->fixture->addTournament($this->kingdom, $this->park, '2005-02-03 00:00:00');
        $this->assertGreaterThan(0, $old);
        $stats = (new TournamentReport())->GetTournamentProgramStats(['KingdomId' => $this->kingdom, 'ParkId' => $this->park]);
        $months = array_column($stats['Trend'], 'Tournaments', 'Month');
        $this->assertArrayHasKey('2005-02', $months);
        $this->assertGreaterThan(0, $months[date('Y-m', strtotime('+2 days'))] ?? 0, 'the newest month is charted');
        $labels = array_column($stats['ByMethod'], 'Label', 'Key');
        $this->assertSame('Round Robin', $labels['round-robin']);
    }

    /** Found by simulated tournaments: the match could be made for two fighters who had both left. */
    public function testNoThirdPlaceMatchOnceBothSemifinalLosersAreOut(): void
    {
        [$b, $p] = $this->seeded('single', 4);
        $losers = [];
        foreach ($this->openMatches($b) as $m) {
            $this->win($m, (int) $m['Participant1Id']);
            $losers[] = (int) $m['Participant2Id'];
        }
        $this->assertCount(2, $losers);
        foreach ($losers as $pid) {
            $this->setStatus($b, $pid, 'withdrawn');
        }
        $this->refused('CreateTiebreakerMatch', ['BracketId' => $b], 'both semifinal losers are out');
        $this->setStatus($b, $losers[0], 'active');
        $this->ok('CreateTiebreakerMatch', ['BracketId' => $b]);
    }

    /** A fighter whose only bracket is their team's was listed as unassigned. */
    public function testARegistrantOnATeamListsTheTeamsBracket(): void
    {
        $b = $this->addBracket('single', ['Participants' => 'team']);
        $on = $this->fixture->addPlayer($this->park, 'onteam')['mundane_id'];
        $off = $this->fixture->addPlayer($this->park, 'noteam')['mundane_id'];
        $this->ok('RegisterParticipant', ['Alias' => 'Not On A Team', 'MundaneId' => $off]);
        $this->ok('AddParticipant', ['BracketId' => $b, 'Alias' => 'Raven Crew', 'MundaneId' => 0, 'Members' => [['MundaneId' => $on]]]);
        $regs = array_column((new Tournament())->GetRegistrants(['TournamentId' => $this->tournament])['Detail'], null, 'MundaneId');
        $this->assertSame([['BracketId' => $b, 'BracketStyle' => 'Single Sword', 'TeamName' => 'Raven Crew']], $regs[$on]['TeamBrackets']);
        $this->assertSame([], $regs[$on]['Brackets'], 'the team fights there, not the fighter');
        $this->assertSame([], $regs[$off]['TeamBrackets']);
    }
}
