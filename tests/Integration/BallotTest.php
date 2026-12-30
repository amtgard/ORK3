<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class BallotTest extends TestCase
{
    use BallotFixture;

    private Ballot $b;

    protected function setUp(): void
    {
        $this->setUpFixture();
        $this->b = new Ballot();
    }

    protected function tearDown(): void
    {
        $this->tearDownFixture();
    }

    /** @return array{0: int, 1: int} ballot and its first item */
    private function election(array $offices = ['regent'], ?int $by = null): array
    {
        $id = $this->b->create($by ?? $this->pm, ['kind' => 'election', 'scope_type' => 'kingdom', 'scope_id' => 17, 'offices' => $offices]);
        $this->b->update($by ?? $this->pm, $id, ['declare_close_at' => self::in('+7 days'), 'vote_open_at' => self::in('+8 days'), 'vote_close_at' => self::in('+23 days')]);
        $this->b->post($by ?? $this->pm, $id);
        return [$id, $this->items($id)[0]['item_id']];
    }

    private function items(int $id): array
    {
        return $this->b->items($this->b->load($id));
    }

    private function candidateId(int $itemId, int $player): int
    {
        return (int) $this->pdo->query('SELECT candidate_id FROM ' . DB_PREFIX . "ballot_candidate WHERE item_id = $itemId AND mundane_id = $player")->fetchColumn();
    }

    private function stand(int $itemId, int $player): int
    {
        $this->b->declare($player, $itemId, 'Vote for me', true);
        $c = $this->candidateId($itemId, $player);
        $this->b->decideCandidate($this->pm, $c, true, '');
        return $c;
    }

    /** Voting could open between checking the stage and making the change, and a rebuilt roll forgets who has voted. */
    public function testNothingChangesWhileSomeoneElseHoldsTheBallot(): void
    {
        [$id, $item] = $this->election();
        $c = $this->stand($item, $this->voter('ann'));
        $this->whileHeld('ballot', 'ballot_id', $id, fn () => $this->b->refreshRoll($this->pm, $id));
        $this->whileHeld('ballot', 'ballot_id', $id, fn () => $this->b->decideCandidate($this->pm, $c, false, 'No'));
        $this->assertSame('qualified', $this->items($id)[0]['candidates'][0]['status']);
        $this->b->refreshRoll($this->pm, $id);
        $this->b->decideCandidate($this->pm, $c, false, 'No');
        $this->assertSame('disqualified', $this->items($id)[0]['candidates'][0]['status']);
    }

    public function testARefreshKeepsWhoHasVotedOnceTheOpeningTimeHasCome(): void
    {
        [$id, $item] = $this->election();
        $a = $this->voter('ann');
        $this->stand($item, $a);
        $this->openNow($id);
        $this->b->refreshRoll($this->pm, $id);
        $this->b->cast($a, $id, [$item => 'yes']);
        $this->b->refreshRoll($this->pm, $id);
        $this->assertSame(1, $this->b->turnout($id)['voted']);
        $this->refused('already voted', fn () => $this->b->cast($a, $id, [$item => 'yes']));
    }

    /** A double click, or two tabs: the vote that waited must see the one that went through. */
    public function testVotingTwiceAtOnceCountsOnce(): void
    {
        [$id, $item] = $this->election();
        $a = $this->voter('ann');
        $this->stand($item, $a);
        $this->openNow($id);
        $this->b->load($id);
        $row = DB_PREFIX . "ballot_roll WHERE ballot_id = $id AND mundane_id = $a";
        $this->whileAnotherWrites(
            "SELECT 1 FROM $row FOR UPDATE",
            'UPDATE ' . str_replace(' WHERE', " SET voted_method = 'online' WHERE", $row),
            fn () => $this->refused('already voted', fn () => $this->b->cast($a, $id, [$item => 'yes']))
        );
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "ballot_cast WHERE item_id = $item")->fetchColumn(), 'only the first counts');
    }

    public function testABusyBallotSaysSoAndNothingElse(): void
    {
        [$id, $item] = $this->election();
        $a = $this->voter('ann');
        $this->stand($item, $a);
        $this->openNow($id);
        $this->b->load($id);
        $this->whileHeld('ballot', 'ballot_id', $id, fn () => $this->b->cast($a, $id, [$item => 'yes']));
        $this->whileHeld('ballot', 'ballot_id', $id, fn () => $this->b->paperVoter($this->pm, $id, $a, true));
        $this->b->cast($a, $id, [$item => 'yes']);
        $this->closeNow($id);
        $this->b->load($id);
        $this->whileHeld('ballot', 'ballot_id', $id, fn () => $this->b->certify($this->pm, $id));
        $this->b->certify($this->pm, $id);
        $this->assertSame('certified', $this->b->load($id)['status']);
    }

    public function testCarryingSeesWhatWasJustPutOnTheOtherAgenda(): void
    {
        $althing = fn () => $this->b->create($this->pm, ['kind' => 'althing', 'scope_type' => 'kingdom', 'scope_id' => 17]);
        [$talk, $next] = [$althing(), $althing()];
        $item = $this->b->saveItem($this->pm, $talk, ['item_type' => 'discussion', 'title' => 'Later start']);
        $this->b->update($this->pm, $talk, ['meeting_at' => self::in('+40 days'), 'override_note' => 'x']);
        $this->b->post($this->pm, $talk);
        $this->whileAnotherWrites(
            'SELECT 1 FROM ' . DB_PREFIX . "ballot WHERE ballot_id = $next FOR UPDATE",
            'INSERT INTO ' . DB_PREFIX . "ballot_item (ballot_id, sort_order, item_type, title) VALUES ($next, 0, 'motion', 'Later start')",
            fn () => $this->refused('already on', fn () => $this->b->carry($this->pm, $item, $next))
        );
        $this->assertCount(1, $this->items($next));
    }

    public function testEmojiAreStoredWholeAndTheSharedConnectionIsPutBack(): void
    {
        global $DB;
        $speaks = function () use ($DB) {
            $DB->Clear();
            $rs = $DB->DataSet('SELECT @@character_set_client AS cs, @@collation_connection AS co');
            $rs->Next();
            return $rs->cs . ' ' . $rs->co;
        };
        $before = $speaks();
        [$id]   = $this->election();
        $this->b->update($this->pm, $id, ['title' => "É \u{1F451}"]);
        $this->assertSame("É \u{1F451}", $this->b->load($id)['title']);
        $this->assertSame('C38920F09F9191', $this->pdo->query('SELECT HEX(title) FROM ' . DB_PREFIX . "ballot WHERE ballot_id = $id")->fetchColumn());
        $this->assertSame($before, $speaks());
    }

    public function testAnElectionFromDeclarationToSeating(): void
    {
        [$id, $item] = $this->election();
        $a = $this->voter('ann');
        $b = $this->voter('bob');
        $c = $this->voter('cat');
        $ca = $this->stand($item, $a);
        $cb = $this->stand($item, $b);
        $this->openNow($id);
        $this->assertSame('open', $this->b->load($id)['status']);
        $this->assertSame(['voters' => 4, 'voted' => 0, 'paper' => 0], $this->b->turnout($id));

        $this->b->cast($a, $id, [$item => (string) $ca]);
        $this->b->cast($b, $id, [$item => (string) $ca]);
        $this->b->cast($c, $id, [$item => (string) $cb]);
        $this->refused('already voted', fn () => $this->b->cast($c, $id, [$item => (string) $ca]));
        $this->assertNull($this->b->results($this->b->load($id), true), 'results wait for voting to close');

        $this->closeNow($id);
        $row = $this->b->load($id);
        $this->assertNull($this->b->results($row, false), 'uncertified counts are for the officer running it');
        $r = $this->b->results($row, true)[$item];
        $this->assertSame(['elected', (string) $ca, 'T11SHARE ann'], [$r['outcome'], $r['winner'], $r['label']]);

        $this->b->certify($this->pm, $id);
        $this->assertSame(2, $this->b->results($this->b->load($id), false)[$item]['counts'][$ca]);

        // Seating goes through the ORK's own officer change.
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . 'authorization (mundane_id, park_id, kingdom_id, event_id, unit_id, role) VALUES (0, 0, 17, 0, 0, \'create\')');
        $auth = $this->fx['auth'][] = (int) $this->pdo->lastInsertId();
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "officer (kingdom_id, park_id, mundane_id, role, authorization_id, system) VALUES (17, 0, 0, 'Regent', $auth, 0)");
        $token = Ork3::$Lib->authorization->CreateSession($this->pm);
        $this->b->seat($this->pm, $item, (string) $token);
        $this->assertSame($a, $this->b->officers('kingdom', 17)['Regent']);
        $this->refused('no one to seat', fn () => $this->b->seat($this->pm, $item, (string) $token));
    }

    public function testNothingStoredLinksAVoterToAVote(): void
    {
        [$id, $item] = $this->election();
        $a = $this->voter('ann');
        $this->stand($item, $a);
        $this->openNow($id);
        $this->b->load($id);
        $before = $this->b->logEntries($id);
        $this->b->cast($a, $id, [$item => 'yes']);
        $cols = $this->pdo->query('SHOW COLUMNS FROM ' . DB_PREFIX . 'ballot_cast')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['cast_id', 'item_id', 'choice'], $cols);
        $roll = $this->pdo->query('SELECT * FROM ' . DB_PREFIX . "ballot_roll WHERE ballot_id = $id AND mundane_id = $a")->fetch(PDO::FETCH_ASSOC);
        $cast = $this->pdo->query('SELECT cast_id FROM ' . DB_PREFIX . "ballot_cast WHERE item_id = $item")->fetchColumn();
        $this->assertNotContains($cast, $roll);
        $this->assertSame(date('Y-m-d'), $roll['voted_on'], 'a day, not a time');
        $this->assertSame($before, $this->b->logEntries($id), 'the log says nothing of a vote');
    }

    public function testACandidateCannotRunTheElectionTheyAreIn(): void
    {
        $monarch = $this->seated('Monarch');
        [$id, $item] = $this->election();
        $this->b->declare($this->pm, $item, '', true);
        $s = $this->b->standing($this->pm, $this->b->load($id));
        $this->assertFalse($s['manage']);
        $this->assertTrue($s['conflict']);
        $this->assertSame(['role' => 'Monarch', 'mundane_id' => $monarch, 'persona' => 'T11SHARE monarch'], $s['conductor']);
        $this->refused('You are on this ballot', fn () => $this->b->refreshRoll($this->pm, $id));
        $this->assertGreaterThan(0, $this->b->refreshRoll($monarch, $id));
    }

    public function testAGmrRunsItOnlyWhenTheOfficersAboveAreOnTheBallot(): void
    {
        $gmr = $this->seated('GMR');
        [$id, $item] = $this->election();
        $this->assertFalse($this->b->standing($gmr, $this->b->load($id))['manage']);
        $this->b->declare($this->pm, $item, '', true);
        $this->assertTrue($this->b->standing($gmr, $this->b->load($id))['manage']);
    }

    public function testVotingWaitsForUndecidedCandidates(): void
    {
        [$id, $item] = $this->election();
        $this->b->declare($this->voter('ann'), $item, '', true);
        $this->openNow($id);
        $row = $this->b->load($id);
        $this->assertSame('posted', $row['status']);
        $this->assertStringContainsString('1 candidate is waiting', $this->b->waitingOn($row));
    }

    public function testWhoeverRunsItIsToldWhenItNeedsThem(): void
    {
        $monarch = $this->seated('Monarch');
        [$id, $item] = $this->election();
        $todo = fn (int $who) => array_column($this->b->forPlayer($who), 'todo', 'ballot_id')[$id] ?? null;
        $last = fn (int $who) => (string) $this->pdo->query('SELECT message FROM ' . DB_PREFIX . "notification WHERE mundane_id = $who ORDER BY notification_id DESC LIMIT 1")->fetchColumn();
        $this->assertNotSame('run', $todo($this->pm));
        $ann = $this->voter('ann');
        $this->b->declare($ann, $item, '', true);
        $this->assertStringContainsString('ann declared for Regent', $last($this->pm));
        $this->assertSame('run', array_column(array_filter($this->b->forPlayer($this->pm), fn ($t) => $t['todo'] === 'run'), 'todo', 'ballot_id')[$id] ?? null);
        $this->assertNotContains('run', array_column($this->b->forPlayer($monarch), 'todo'), 'only the officer running it is asked');

        $c = $this->candidateId($item, $ann);
        $this->b->decideCandidate($this->pm, $c, true, '');
        $this->assertNotContains('run', array_column($this->b->forPlayer($this->pm), 'todo'));
        $this->openNow($id);
        $this->b->load($id);
        $this->b->cast($ann, $id, [$item => 'yes']);
        $this->closeNow($id);
        $this->assertSame('run', $todo($this->pm), 'a visit after closing time is enough to close it');
        $this->assertStringContainsString('Voting has closed', $last($this->pm));
        $this->b->certify($this->pm, $id);
        $this->assertNull($todo($this->pm));
    }

    public function testThePrimeMinisterSeesVotesInProgressAtTheirLevel(): void
    {
        $monarch = $this->seated('Monarch');
        [$id, $item] = $this->election();
        $ann = $this->voter('ann');
        $this->stand($item, $ann);
        $this->assertNull($this->b->progress($this->pm, $this->b->load($id)), 'nothing before voting opens');
        $this->openNow($id);
        $this->b->load($id);
        $this->b->cast($ann, $id, [$item => 'yes']);
        $row = $this->b->load($id);
        $this->assertSame(1, $this->b->progress($this->pm, $row)[$item]['counts']['yes']);
        $parkPm = $this->voter('parkpm');
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "officer (kingdom_id, park_id, mundane_id, role, authorization_id, system) VALUES (17, {$this->parkId}, $parkPm, 'Prime Minister', 0, 0)");
        foreach (['another officer' => $monarch, 'a voter' => $ann, 'a guest' => 0, 'a park PM, on a kingdom vote' => $parkPm] as $who => $uid) {
            $this->assertNull($this->b->progress($uid, $row), $who);
        }

        $park = $this->b->create($this->pm, ['kind' => 'althing', 'scope_type' => 'park', 'scope_id' => $this->parkId]);
        $vote = $this->b->saveItem($this->pm, $park, ['item_type' => 'motion', 'title' => 'New loaner gear']);
        $this->b->post($this->pm, $park);
        $this->openNow($park);
        $row = $this->b->load($park);
        $this->assertSame('open', $row['status']);
        $this->assertArrayHasKey($vote, $this->b->progress($parkPm, $row) ?? []);
        $this->assertNull($this->b->progress($this->pm, $row), 'a kingdom PM, on a park vote');
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "officer WHERE mundane_id = $parkPm");
    }

    public function testWhoeverStandsInForAPrimeMinisterOnTheBallotSeesItInProgress(): void
    {
        $monarch = $this->seated('Monarch');
        [$id, $item] = $this->election();
        $this->b->declare($this->pm, $item, '', true);
        $c = $this->candidateId($item, $this->pm);
        $this->b->decideCandidate($monarch, $c, true, '');
        $this->openNow($id);
        $row = $this->b->load($id);
        $this->assertSame('open', $row['status']);
        $this->assertNull($this->b->progress($this->pm, $row));
        $this->b->cast($this->pm, $id, [$item => 'yes']);
        $this->assertSame(1, $this->b->progress($monarch, $row)[$item]['counts']['yes'] ?? null);
    }

    public function testOneCandidateGetsAVoteOfConfidence(): void
    {
        [, $item] = $this->election();
        $this->stand($item, $this->voter('ann'));
        $i = $this->items((int) $this->pdo->query('SELECT ballot_id FROM ' . DB_PREFIX . "ballot_item WHERE item_id = $item")->fetchColumn())[0];
        $this->assertSame('yesno', $i['format']);
        $this->assertSame(['yes', 'no', 'abstain'], array_keys(Ballot::choices($i)));
    }

    public function testAnUnmetRequirementNeedsAReason(): void
    {
        [, $item] = $this->election();
        $a = $this->voter('ann');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "mundane SET reeve_qualified_until = '2020-01-01' WHERE mundane_id = $a");
        $this->b->declare($a, $item, '', true);
        $c = $this->candidateId($item, $a);
        $this->refused('unmet requirement', fn () => $this->b->decideCandidate($this->pm, $c, true, ''));
        $this->b->decideCandidate($this->pm, $c, true, 'Passed the test on paper');
        $this->assertSame('qualified', $this->items((int) $this->pdo->query('SELECT ballot_id FROM ' . DB_PREFIX . "ballot_item WHERE item_id = $item")->fetchColumn())[0]['candidates'][0]['status']);
    }

    public function testTheRollFollowsTheEligibilityReportAndOfficersCorrections(): void
    {
        [$id, $item] = $this->election();
        $a      = $this->voter('ann');
        $unpaid = $this->voter('unpaid', false);
        $few    = $this->voter('few', true, 3);
        $out    = $this->voter('out');
        $this->stand($item, $a);
        $this->b->overrideRoll($this->pm, $id, $unpaid, 'added', 'Paid at the gate');
        $this->b->overrideRoll($this->pm, $id, $out, 'removed', 'Under 14');
        $this->openNow($id);
        $row = $this->b->load($id);
        $this->assertSame('can', $this->b->voterState($unpaid, $row)['state']);
        $this->assertSame(['3 of 6 sign-ins in the last 6 months.'], $this->b->voterState($few, $row)['missing']);
        $this->refused('not eligible', fn () => $this->b->cast($out, $id, [$item => 'yes']));
        $this->refused('not eligible', fn () => $this->b->cast($few, $id, [$item => 'yes']));
        $this->b->cast($unpaid, $id, [$item => 'yes']);
        $this->refused('cannot be taken back', fn () => $this->b->overrideRoll($this->pm, $id, $unpaid, 'removed', 'Oops'));
    }

    public function testSomeoneWhoBecomesEligibleDuringVotingCanVote(): void
    {
        [$id, $item] = $this->election();
        $late = $this->voter('late', false);
        $this->stand($item, $this->voter('ann'));
        $this->openNow($id);
        $this->assertSame('not_eligible', $this->b->voterState($late, $this->b->load($id))['state']);
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "dues (mundane_id, kingdom_id, park_id, created_by, terms, dues_until, dues_for_life, revoked) VALUES ($late, 17, {$this->parkId}, 0, 1, DATE_ADD(CURDATE(), INTERVAL 1 MONTH), 0, 0)");
        $this->b->cast($late, $id, [$item => 'no']);
        $this->assertSame('voted', $this->b->voterState($late, $this->b->load($id))['state']);
    }

    public function testPaperVotersCannotAlsoVoteOnlineAndCountsMustFit(): void
    {
        [$id, $item] = $this->election();
        $a = $this->voter('ann');
        $b = $this->voter('bob');
        $this->stand($item, $a);
        $this->openNow($id);
        $this->b->load($id);
        $this->b->paperVoter($this->pm, $id, $b, true);
        $this->refused('voted on paper', fn () => $this->b->cast($b, $id, [$item => 'yes']));
        $this->b->cast($a, $id, [$item => 'no']);
        $this->refused('already voted online', fn () => $this->b->paperVoter($this->pm, $id, $a, true));
        $this->closeNow($id);
        $this->refused('Enter the paper counts', fn () => $this->b->certify($this->pm, $id));
        $this->refused('only 1 person is', fn () => $this->b->savePaperCounts($this->pm, $id, [$item => ['yes' => 2]]));
        $this->b->savePaperCounts($this->pm, $id, [$item => ['yes' => 1]]);
        $this->assertSame('tied', $this->b->results($this->b->load($id), true)[$item]['outcome']);
    }

    public function testATieWaitsForPaperCountsAndFallsWithThem(): void
    {
        $monarch = $this->seated('Monarch');
        [$id, $item] = $this->election();
        $a = $this->voter('ann');
        $b = $this->voter('bob');
        $c = $this->voter('cat');
        $this->stand($item, $a);
        $this->openNow($id);
        $this->b->load($id);
        $this->b->paperVoter($this->pm, $id, $c, true);
        $this->b->cast($a, $id, [$item => 'yes']);
        $this->b->cast($b, $id, [$item => 'no']);
        $this->closeNow($id);
        $this->refused('Enter the paper counts', fn () => $this->b->breakTie($monarch, $item, 'yes', ''));
        // A paper ballot left entirely blank is a count, not a missing one.
        $this->b->savePaperCounts($this->pm, $id, [$item => []]);
        $this->b->breakTie($monarch, $item, 'yes', '');
        $this->assertSame([], $this->b->certifyBlocks($this->b->load($id)));
        $this->b->savePaperCounts($this->pm, $id, [$item => ['no' => 1]]);
        $this->assertNull($this->items($id)[0]['winner_choice']);
        $this->b->paperVoter($this->pm, $id, $c, false);
        $this->refused('more paper votes than people', fn () => $this->b->certify($this->pm, $id));
    }

    public function testTheMonarchBreaksATie(): void
    {
        $monarch = $this->seated('Monarch');
        [$id, $item] = $this->election();
        $ca = $this->stand($item, $a = $this->voter('ann'));
        $cb = $this->stand($item, $b = $this->voter('bob'));
        $this->openNow($id);
        $this->b->load($id);
        $this->b->cast($a, $id, [$item => (string) $ca]);
        $this->b->cast($b, $id, [$item => (string) $cb]);
        $this->closeNow($id);
        $this->refused('is tied', fn () => $this->b->certify($this->pm, $id));
        $this->refused('Say who decided', fn () => $this->b->breakTie($this->pm, $item, (string) $cb, ''));
        $this->b->breakTie($monarch, $item, (string) $cb, '');
        $this->b->certify($this->pm, $id);
        $i = $this->items($id)[0];
        $this->assertSame(['elected', (string) $cb, $monarch], [$i['outcome'], $i['winner_choice'], $i['tiebreak_by']]);
    }

    public function testARunoffKeepsOnlyTheLeaders(): void
    {
        [$id, $item] = $this->election();
        $p = array_map(fn ($n) => $this->voter($n), ['ann', 'bob', 'cat', 'dan', 'eve']);
        $c = array_map(fn ($i) => (string) $this->stand($item, $p[$i]), [0, 1, 2]);
        $this->openNow($id);
        $this->b->load($id);
        foreach ([0, 0, 1, 1, 2] as $voter => $pick) {
            $this->b->cast($p[$voter], $id, [$item => $c[$pick]]);
        }
        $this->closeNow($id);
        $this->b->certify($this->pm, $id);
        $this->assertSame('runoff', $this->items($id)[0]['outcome']);
        $new = $this->b->runoff($this->pm, $item);
        $this->assertSame([$p[0], $p[1]], array_column($this->items($new)[0]['standing'], 'mundane_id'));
    }

    public function testGuildContestsAreForGuildMembers(): void
    {
        $class = $this->pdo->query('SELECT name FROM ' . DB_PREFIX . 'class WHERE class_id = 1')->fetchColumn();
        $keys  = array_filter(BallotRules::offices(17, 'kingdom'), fn ($o) => $o['class'] !== null && $o['class'] !== $class);
        $key   = array_key_first($keys);
        [$id, $item] = $this->election([$key]);
        $a = $this->voter('ann');
        $this->b->declare($a, $item, '', true);
        $c = $this->candidateId($item, $a);
        $this->b->decideCandidate($this->pm, $c, true, 'Test');
        $this->openNow($id);
        $this->assertSame([], $this->b->voterState($a, $this->b->load($id))['item_ids'], 'signed in only as ' . $class);
        $this->assertTrue($this->b->inGuild($a, (string) $class));
    }

    public function testAnAlthingNeedsNoticeOrAReason(): void
    {
        $id = $this->b->create($this->pm, ['kind' => 'althing', 'scope_type' => 'kingdom', 'scope_id' => 17]);
        $this->refused('at least one agenda item', fn () => $this->b->post($this->pm, $id));
        $this->b->saveItem($this->pm, $id, ['item_type' => 'motion', 'title' => 'Buy loaner gear', 'body_md' => 'Up to $400.']);
        $this->b->update($this->pm, $id, ['meeting_at' => self::in('+3 days'), 'vote_open_at' => self::in('+3 days'), 'vote_close_at' => self::in('+10 days')]);
        $this->refused('II.2.6', fn () => $this->b->post($this->pm, $id));
        $this->b->update($this->pm, $id, ['emergency_basis' => 'crown_pm']);
        $this->b->post($this->pm, $id);
        $this->assertSame('posted', $this->b->load($id)['status']);
    }

    public function testAnAlthingIsAnOnlineVoteThenCertifiedAndPublished(): void
    {
        $id   = $this->b->create($this->pm, ['kind' => 'althing', 'scope_type' => 'kingdom', 'scope_id' => 17]);
        $item = $this->b->saveItem($this->pm, $id, ['item_type' => 'motion', 'title' => 'Buy loaner gear']);
        $this->b->post($this->pm, $id);
        $this->assertNull($this->b->load($id)['meeting_at'], 'the suggested dates are enough to post');
        $ann = $this->voter('ann');
        $this->openNow($id);
        $this->b->load($id);
        $this->b->cast($ann, $id, [$item => 'yes']);
        $this->closeNow($id);
        $this->assertNull($this->b->results($this->b->load($id), false), 'members wait for the officers');
        $this->b->certify($this->pm, $id);
        $this->assertSame('passed', $this->b->results($this->b->load($id), false)[$item]['outcome']);
    }

    public function testADiscussionItemIsCarriedToAVote(): void
    {
        $id = $this->b->create($this->pm, ['kind' => 'althing', 'scope_type' => 'kingdom', 'scope_id' => 17]);
        $item = $this->b->saveItem($this->pm, $id, ['item_type' => 'discussion', 'title' => 'Move the coronation']);
        $this->b->update($this->pm, $id, ['vote_close_at' => self::in('+60 days'), 'override_note' => 'test']);
        $this->b->post($this->pm, $id);
        $row = $this->b->load($id);
        $this->assertSame(['posted', null, null], [$row['status'], $row['vote_open_at'], $row['meeting_at']], 'online: no meeting is asked for');
        $this->set($id, ['vote_close_at' => self::in('-1 minute')]);
        $this->assertSame('closed', $this->b->load($id)['status']);
        $next = $this->b->carry($this->pm, $item);
        $this->assertSame(['motion', 'Move the coronation'], [$this->items($next)[0]['item_type'], $this->items($next)[0]['title']]);
        $this->refused('already on', fn () => $this->b->carry($this->pm, $item, $next));
    }

    public function testOnlyOfficersOfTheGroupMayStartOne(): void
    {
        $ann = $this->voter('ann');
        foreach (['kingdom' => 17, 'park' => $this->parkId] as $type => $scope) {
            $this->refused('Only officers', fn () => $this->b->create($ann, ['kind' => 'althing', 'scope_type' => $type, 'scope_id' => $scope]));
        }
        [$id] = $this->election();
        $this->refused('Only officers', fn () => $this->b->roll($ann, $id));
        $this->refused('Only officers', fn () => $this->b->cancel($ann, $id, 'x'));
    }

    public function testMergingPlayersKeepsOneVoteEach(): void
    {
        [$id, $item] = $this->election();
        $a = $this->voter('ann');
        $b = $this->voter('annagain');
        $this->stand($item, $this->voter('cat'));
        $this->openNow($id);
        $this->b->load($id);
        $this->b->cast($a, $id, [$item => 'yes']);
        $this->b->mergePlayers($a, $b);
        $this->assertSame('voted', $this->b->voterState($b, $this->b->load($id))['state']);
        $this->assertSame(1, $this->b->turnout($id)['voted']);
    }

    public function testMergingKeepsCorrectionsAndOneCandidacy(): void
    {
        [$id, $item] = $this->election();
        $a = $this->voter('ann', false);
        $b = $this->voter('annagain', false);
        $this->b->overrideRoll($this->pm, $id, $a, 'added', 'Paid at the gate');
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "ballot_roll (ballot_id, mundane_id, park_id, eligible) VALUES ($id, $b, {$this->parkId}, 0)");
        $this->b->declare($a, $item, '', true);
        $c = $this->items($id)[0]['candidates'][0]['candidate_id'];
        $this->b->decideCandidate($this->pm, $c, true, 'Paid at the gate');
        $this->b->declare($b, $item, '', true);
        $this->b->mergePlayers($a, $b);
        $cands = $this->items($id)[0]['candidates'];
        $this->assertSame([[$b, 'qualified']], array_map(fn ($x) => [$x['mundane_id'], $x['status']], $cands));
        $roll = array_column($this->b->roll($this->pm, $id)['rows'], null, 'mundane_id');
        $this->assertSame(['added', 'Paid at the gate'], [$roll[$b]['override'], $roll[$b]['note']]);
    }

    public function testTheRollIsWorkedOutAfreshWhenVotingOpens(): void
    {
        [$id, $item] = $this->election();
        $this->stand($item, $this->voter('ann'));
        $lapsed = $this->voter('lapsed');
        $this->b->refreshRoll($this->pm, $id);
        $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "dues WHERE mundane_id = $lapsed");
        $this->openNow($id);
        $this->assertSame('not_eligible', $this->b->voterState($lapsed, $this->b->load($id))['state']);
    }

    public function testAVoteThatMissedItsDatesWaitsForNewOnes(): void
    {
        [$id, $item] = $this->election();
        $this->stand($item, $this->voter('ann'));
        $this->openNow($id);
        $this->closeNow($id);
        $row = $this->b->load($id);
        $this->assertSame('posted', $row['status']);
        $this->assertStringContainsString('new dates', $this->b->waitingOn($row));
        $this->b->update($this->pm, $id, ['vote_close_at' => self::in('+20 days')]);
        $this->assertSame('open', $this->b->load($id)['status']);
    }

    public function testAnOfficeNoOneStandsForDoesNotHoldUpTheOthers(): void
    {
        [$id] = $this->election(['regent', 'champion']);
        $this->openNow($id);
        $row = $this->b->load($id);
        $this->assertSame(['posted', 'No one is on the ballot for any office.'], [$row['status'], $this->b->waitingOn($row)]);
        $ann = $this->voter('ann');
        $this->b->enterCandidate($this->pm, $this->items($id)[0]['item_id'], $ann, '');
        $this->b->decideCandidate($this->pm, $this->items($id)[0]['candidates'][0]['candidate_id'], true, '');
        $row = $this->b->load($id);
        $this->assertSame('open', $row['status']);
        $this->assertSame(['Champion'], Ballot::emptyOffices($this->items($id)));
        $this->assertSame([$this->items($id)[0]['item_id']], $this->b->voterState($ann, $row)['item_ids']);
    }

    public function testOnceCertifiedACandidateMaySeatWinnersAndAConductorMaySetUpTheRunoff(): void
    {
        $gmr = $this->seated('GMR');
        [$id, $item] = $this->election();
        $p = [$this->pm, $this->voter('bob'), $this->voter('cat')];
        foreach ($p as $m) {
            $this->b->declare($m, $item, '', true);
        }
        foreach ($this->items($id)[0]['candidates'] as $c) {
            $this->b->decideCandidate($gmr, $c['candidate_id'], true, '');
        }
        $this->openNow($id);
        $this->b->load($id);
        foreach ($this->items($id)[0]['standing'] as $k => $c) {
            $this->b->cast($p[$k], $id, [$item => (string) $c['candidate_id']]);
        }
        $this->closeNow($id);
        $this->b->load($id);
        $this->refused('You are on this ballot', fn () => $this->b->certify($this->pm, $id));
        $this->b->certify($gmr, $id);
        $this->assertTrue($this->b->standing($this->pm, $this->b->load($id))['manage']);
        $new = $this->b->load($this->b->runoff($gmr, $item));
        $this->assertSame([3, 'draft'], [count($this->items($new['ballot_id'])[0]['standing']), $new['status']]);
        $this->b->post($gmr, $new['ballot_id']);
    }

    public function testAnItemAddedAfterPostingNeedsItsOwnNotice(): void
    {
        $id = $this->b->create($this->pm, ['kind' => 'althing', 'scope_type' => 'kingdom', 'scope_id' => 17]);
        $this->b->saveItem($this->pm, $id, ['item_type' => 'motion', 'title' => 'Buy loaner gear']);
        $this->b->post($this->pm, $id);
        $this->set($id, ['posted_at' => self::in('-60 days'), 'vote_open_at' => self::in('+2 days'), 'vote_close_at' => self::in('+9 days')]);
        $this->refused('reason for the timing', fn () => $this->b->saveItem($this->pm, $id, ['item_type' => 'motion', 'title' => 'Buy a trailer']));
        $this->assertCount(1, $this->items($id));
        $this->b->update($this->pm, $id, ['override_note' => 'The seller will not wait']);
        $this->b->saveItem($this->pm, $id, ['item_type' => 'motion', 'title' => 'Buy a trailer']);
        $this->assertCount(2, $this->items($id));
    }

    public function testADisqualifiedOfficerCannotUndoTheDecision(): void
    {
        $monarch = $this->seated('Monarch');
        [$id, $item] = $this->election();
        $this->b->declare($this->pm, $item, '', true);
        $c = $this->items($id)[0]['candidates'][0]['candidate_id'];
        $this->b->decideCandidate($monarch, $c, false, 'Dues lapsed');
        $this->assertContains($this->pm, $this->b->onBallot($id));
        $this->refused('another officer runs it', fn () => $this->b->decideCandidate($this->pm, $c, true, 'Paid now'));
        $this->refused('stays on record', fn () => $this->b->withdraw($this->pm, $c));
        $this->refused('not to qualify', fn () => $this->b->declare($this->pm, $item, '', true));
    }

    public function testAPaperVoterFoundLaterMeansCountingAgain(): void
    {
        [$id, $item] = $this->election();
        $a = $this->voter('ann');
        $b = $this->voter('bob');
        $this->stand($item, $a);
        $this->openNow($id);
        $this->b->load($id);
        $this->b->paperVoter($this->pm, $id, $a, true);
        $this->closeNow($id);
        $this->b->savePaperCounts($this->pm, $id, [$item => ['yes' => 1]]);
        $this->b->paperVoter($this->pm, $id, $a, true);
        $this->assertSame([], $this->b->certifyBlocks($this->b->load($id)), 'marking the same person again changes nothing');
        $this->b->paperVoter($this->pm, $id, $b, true);
        $this->refused('Enter the paper counts', fn () => $this->b->certify($this->pm, $id));
        $this->b->savePaperCounts($this->pm, $id, [$item => ['yes' => 2]]);
        $this->b->certify($this->pm, $id);
        $this->refused('certified', fn () => $this->b->savePaperCounts($this->pm, $id, [$item => ['yes' => 1]]));
    }

    public function testTwoRecordsThatBothVotedWaitForCertification(): void
    {
        [$id, $item] = $this->election();
        $a = $this->voter('ann');
        $b = $this->voter('annagain');
        $this->stand($item, $this->voter('cat'));
        $this->openNow($id);
        $this->b->load($id);
        $this->b->cast($a, $id, [$item => 'yes']);
        $this->b->cast($b, $id, [$item => 'yes']);
        $this->refused('Both records have voted', fn () => $this->b->mergePlayers($a, $b));
        $this->assertSame(2, $this->b->turnout($id)['voted']);
        $this->closeNow($id);
        $this->b->certify($this->pm, $id);
        $this->b->mergePlayers($a, $b);
        $this->assertSame('', $this->b->mergeBlock($a, $b));
    }

    public function testAnElectionNobodyCouldDeclareForIsNotPosted(): void
    {
        $id = $this->b->create($this->pm, ['kind' => 'election', 'scope_type' => 'kingdom', 'scope_id' => 17, 'offices' => ['regent']]);
        $this->set($id, ['declare_close_at' => self::in('-1 day')]);
        $this->refused('already be closed', fn () => $this->b->post($this->pm, $id));
    }
}
