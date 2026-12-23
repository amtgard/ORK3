<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** An election from draft to published, and everything that must be refused on the way. */
final class VotingTest extends TestCase
{
    private VotingFixture $f;

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        $this->f = new VotingFixture();
    }

    protected function tearDown(): void
    {
        if (isset($this->f)) {
            $this->f->cleanup();
        }
    }

    private function refused(string $code, array $r): void
    {
        $this->assertNotSame(0, (int) $r['Status'], json_encode($r));
        $this->assertSame($code, $r['Code'] ?? '', json_encode($r));
        $this->assertNotSame('', (string) $r['Detail'] . $r['Error']);
    }

    private function eventStatus(int $event): string
    {
        return $this->f->pdo->query('SELECT status FROM ' . DB_PREFIX . "voting_event WHERE voting_event_id = $event")->fetchColumn();
    }

    /** One race, two candidates, open. @return array{int,int,list<int>,list<array>} */
    private function openRace(string $mode = 'plurality', int $candidates = 2, array $fields = []): array
    {
        $c = [];
        for ($i = 0; $i < $candidates; $i++) {
            $c[] = $this->f->voter("candidate$i");
        }
        [$event, $races] = $this->f->event(['Monarch' => [$mode, array_column($c, 'mundane_id')]], $fields);
        $this->f->open($event);
        return [$event, $races['Monarch'][0], $races['Monarch'][1], $c];
    }

    public function testAnElectionFromDraftToPublishedResults(): void
    {
        [$event, $race, [$a, $b]] = $this->openRace();
        VotingFixture::ok($this->f->cast($this->f->officer, $event, [$race => [$a]]));
        VotingFixture::ok($this->f->cast($this->f->regent, $event, [$race => [$b]]));
        VotingFixture::ok($this->f->cast($this->f->regent, $event, [$race => [$a]]));
        $this->refused('', array_replace(['Code' => ''], $this->f->as($this->f->officer, 'Publish', ['VotingEventId' => $event])));
        $this->f->close($event);
        $tally = $this->f->voting->tally($event)[$race];
        $this->assertSame(2, $tally['result']['counts'][$a], 'a changed ballot counts once');
        $this->assertSame($a, (int) $tally['final']['winner_id']);
        VotingFixture::ok($this->f->as($this->f->officer, 'Publish', ['VotingEventId' => $event]));
        $this->assertSame('published', $this->eventStatus($event));
    }

    public function testNobodySeesATallyWhileVotingIsOpen(): void
    {
        [$event, $race, [$a]] = $this->openRace();
        VotingFixture::ok($this->f->cast($this->f->regent, $event, [$race => [$a]]));
        $this->f->reset();
        $r = $this->f->voting->GetTallyPublic(['VotingEventId' => $event, 'Token' => $this->f->officer['token']]);
        $this->assertNotSame(0, (int) $r['Status']);
    }

    public function testOnlyEligibleMembersVoteAndOnlyForThemselves(): void
    {
        [$event, $race, [$a]] = $this->openRace();
        $absent = $this->f->voter('absent', true, 2);
        $this->refused('not_eligible', $this->f->cast($absent, $event, [$race => [$a]]));
        $other = $this->f->voter('other');
        $r = $this->f->as($absent, 'CastBallot', ['VotingEventId' => $event, 'VoterMundaneId' => $other['mundane_id'], 'Votes' => VotingFixture::votes([$race => [$a]])]);
        $this->assertNotSame(0, (int) $r['Status'], 'a member cannot vote as someone else');
        $this->assertSame(0, $this->f->voting->ballot_counts($event)['total']);
    }

    public function testImpossibleBallotsAreRefusedWhole(): void
    {
        [$event, $race, [$a, $b]] = $this->openRace();
        $v = $this->f->voter();
        $this->refused('empty', $this->f->cast($v, $event, [$race => []]));
        $this->refused('invalid', $this->f->cast($v, $event, [$race => [$a, $b]]));
        $this->refused('ballot_changed', $this->f->cast($v, $event, [$race => [999999999]]));
        $this->refused('ballot_changed', $this->f->cast($v, $event, [$race => [$a]], ['BallotVersion' => 'old']));
        $this->assertSame(0, $this->f->voting->ballot_counts($event)['total']);
    }

    public function testABallotHeldForDuesCountsOnceDuesAreRecorded(): void
    {
        [$event, $race, [$a]] = $this->openRace();
        $v = $this->f->voter('lapsed', false);
        $this->assertSame(1, (int) VotingFixture::ok($this->f->cast($v, $event, [$race => [$a]]))['is_provisional']);
        $this->assertSame(1, $this->f->voting->ballot_counts($event)['provisional']);
        $this->f->reset();
        VotingFixture::ok((new Player())->AddDues(['Token' => $this->f->officer['token'], 'MundaneId' => $v['mundane_id'],
            'DuesFrom' => date('Y-m-d'), 'Months' => 6, 'DuesPeriodType' => 'month', 'DuesForLife' => 0]));
        $c = $this->f->voting->ballot_counts($event);
        $this->assertSame([1, 0], [$c['counted'], $c['provisional']]);
    }

    public function testHeldBallotsAreDecidedBeforeAnyoneSeesResults(): void
    {
        [$event, $race, [$a]] = $this->openRace();
        $v = $this->f->voter('lapsed', false);
        VotingFixture::ok($this->f->cast($v, $event, [$race => [$a]]));
        $this->f->close($event);
        $this->refused('review_first', $this->f->as($this->f->officer, 'Publish', ['VotingEventId' => $event]));
        $ballot = (int) $this->f->voting->provisional_ballots($event)[0]['voting_ballot_id'];
        VotingFixture::ok($this->f->as($this->f->officer, 'DecideProvisional', ['VotingBallotId' => $ballot, 'Count' => 1, 'Reason' => 'Paid in cash']));
        $this->assertSame(1, $this->f->voting->tally($event)[$race]['result']['counts'][$a]);
        $late = $this->f->as($this->f->officer, 'DecideProvisional', ['VotingBallotId' => $ballot, 'Count' => 0, 'Reason' => 'Changed my mind']);
        $this->assertNotSame(0, (int) $late['Status'], 'no changing a ballot after seeing the result');
    }

    /** What the new election page sends. */
    private function create(array $items, array $more = []): array
    {
        return $this->f->as($this->f->officer, 'CreateEvent', $more + [
            'ScopeType' => 'kingdom', 'ScopeId' => $this->f->kingdomId, 'EventType' => 'election', 'Title' => 'Crown', 'AllowProvisional' => 1,
            'StartDate' => VotingClock::toInput(gmdate('Y-m-d H:i:s', time() + 3600)), 'EndDate' => VotingClock::toInput(gmdate('Y-m-d H:i:s', time() + 90000)), 'Items' => $items,
        ]);
    }

    private function races(int $event): array
    {
        return array_column($this->f->as($this->f->officer, 'GetEvent', ['VotingEventId' => $event])['Event']['races'], null, 'title');
    }

    public function testAWholeElectionIsCreatedInOneStepAndReadyToOpen(): void
    {
        [$a, $b, $c] = [$this->f->voter('a')['mundane_id'], $this->f->voter('b')['mundane_id'], $this->f->voter('c')['mundane_id']];
        $office = static fn ($title, $who) => ['RaceType' => 'position', 'Title' => $title, 'Candidates' => $who, 'Typed' => '', 'Optional' => '1'];
        $event = (int) VotingFixture::ok($this->create([$office('Monarch', "$a"), $office('Regent', "$b,$c"), $office('Champion', "$c"), $office('GMR', ''),
            ['RaceType' => 'position', 'Title' => '', 'Candidates' => '', 'Typed' => '']]));
        $races = $this->races($event);
        $this->assertSame(['Monarch', 'Regent', 'Champion'], array_keys($races), 'an office nobody stands for is left off');
        $this->assertSame(['confidence', 'single', 'confidence'], array_column($races, 'kind'));
        $this->assertSame(['plurality'], array_unique(array_column($races, 'voting_mode')), 'the most votes wins unless told otherwise');
        $this->assertSame([], $this->f->voting->open_problems($event));
        $this->f->open($event);
    }

    public function testNothingIsCreatedWhenAnyPartOfTheFormIsWrong(): void
    {
        $r = $this->create([['RaceType' => 'position', 'Title' => 'Monarch', 'Candidates' => '', 'Typed' => 'Bob', 'Optional' => '1'],
            ['RaceType' => 'position', 'Title' => 'Regent', 'Candidates' => '999999999'], ['RaceType' => 'yesno', 'Title' => '', 'Rationale' => 'Because']], ['EndDate' => '']);
        $this->refused('invalid', $r);
        $this->assertSame(['EndDate', 'Items[0][Typed]', 'Items[1][Typed]', 'Items[2][Title]'], array_keys($r['Fields']));
        $this->assertSame(0, (int) $this->f->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . "voting_event WHERE scope_id = {$this->f->kingdomId} AND scope_type = 'kingdom'")->fetchColumn());
    }

    public function testTheMethodIsSetOnceForEveryOfficeAndOneCanDiffer(): void
    {
        $who   = $this->f->voter('a')['mundane_id'];
        $items = array_map(static fn ($t) => ['RaceType' => 'position', 'Title' => $t, 'Candidates' => (string) $who], ['Monarch', 'Regent']);
        $event = (int) VotingFixture::ok($this->create($items, ['VotingMode' => 'majority', 'AllowNoneOfAbove' => '1']));
        $add   = fn ($title) => VotingFixture::ok($this->f->as($this->f->officer, 'AddRace', ['VotingEventId' => $event, 'RaceType' => 'position', 'Title' => $title]));
        $modes = fn () => array_column($this->races($event), 'voting_mode');
        $add('Champion');
        $this->assertSame(['majority', 'majority', 'majority'], $modes(), 'a later office follows the others');
        $this->assertSame([1, 1, 1], array_map('intval', array_column($this->races($event), 'allow_none_of_above')));
        VotingFixture::ok($this->f->as($this->f->officer, 'EditRace', ['VotingRaceId' => (int) $this->races($event)['Regent']['voting_race_id'], 'VotingMode' => 'irv']));
        $this->assertSame(['majority', 'irv', 'majority'], $modes());
        $this->assertNull(Voting::officeRules($this->races($event))['voting_mode']);
        VotingFixture::ok($this->f->as($this->f->officer, 'UpdateEvent', ['VotingEventId' => $event, 'Title' => 'Still differing']));
        $this->assertSame(['majority', 'irv', 'majority'], $modes(), 'saving something else leaves them alone');
        VotingFixture::ok($this->f->as($this->f->officer, 'UpdateEvent', ['VotingEventId' => $event, 'VotingMode' => 'plurality']));
        $this->assertSame(['plurality', 'plurality', 'plurality'], $modes());
    }

    public function testHowARaceIsDecidedCannotChangeOnceSomeoneHasVoted(): void
    {
        [$event, $race, [$a]] = $this->openRace();
        VotingFixture::ok($this->f->cast($this->f->regent, $event, [$race => [$a]]));
        VotingFixture::ok($this->f->as($this->f->officer, 'ReopenEvent', ['VotingEventId' => $event, 'Confirm' => 1]));
        foreach (['EditRace' => ['VotingRaceId' => $race], 'UpdateEvent' => ['VotingEventId' => $event]] as $method => $id) {
            $this->refused('locked', $this->f->as($this->f->officer, $method, $id + ['VotingMode' => 'majority']));
            $this->refused('locked', $this->f->as($this->f->officer, $method, $id + ['AllowNoneOfAbove' => '0']));
        }
    }

    public function testNobodyIsElectedWhenNoneOfTheAboveWins(): void
    {
        [$event, $race, [$a]] = $this->openRace();
        VotingFixture::ok($this->f->cast($this->f->regent, $event, [$race => 'nota']));
        VotingFixture::ok($this->f->cast($this->f->officer, $event, [$race => 'nota']));
        VotingFixture::ok($this->f->cast($this->f->voter(), $event, [$race => [$a]]));
        $this->f->close($event);
        $t = $this->f->voting->tally($event)[$race];
        $this->assertSame(['none_of_above', null, ''], [$t['final']['outcome'], $t['final']['winner_id'], $t['final']['needs']]);
        VotingFixture::ok($this->f->as($this->f->officer, 'Publish', ['VotingEventId' => $event]));
    }

    public function testAPickOneQuestionTakesItsAnswersOnePerLine(): void
    {
        [$event] = $this->f->event([]);
        $q = ['VotingEventId' => $event, 'RaceType' => 'multichoice', 'Title' => 'Where?'];
        $this->assertArrayHasKey('Options', $this->f->as($this->f->officer, 'AddRace', $q + ['Options' => "North\nnorth"])['Fields']);
        VotingFixture::ok($this->f->as($this->f->officer, 'AddRace', $q + ['Options' => "North\r\n\r\nSouth\n"]));
        $this->assertSame(['North', 'South'], array_column($this->races($event)['Where?']['choices'], 'label'));
    }

    public function testACandidateCannotDecideTheirOwnElection(): void
    {
        $rival = $this->f->voter('rival');
        [$event] = $this->f->event(['Monarch' => ['plurality', [$this->f->regent['mundane_id'], $rival['mundane_id']]]]);
        $this->f->open($event);
        foreach (['CloseEvent' => [], 'CancelEvent' => ['Reason' => 'x']] as $m => $more) {
            $r = $this->f->as($this->f->regent, $m, ['VotingEventId' => $event] + $more);
            $this->assertNotSame(0, (int) $r['Status'], $m);
        }
        $this->f->close($event);
        $this->assertNotSame(0, (int) $this->f->as($this->f->regent, 'Publish', ['VotingEventId' => $event])['Status']);
        $this->assertSame('closed', $this->eventStatus($event));
    }

    public function testAPaperBallotNeedsAReasonAndAWarningBeforeItReplacesAnOnlineVote(): void
    {
        [$event, $race, [$a, $b]] = $this->openRace();
        $v = $this->f->voter();
        VotingFixture::ok($this->f->cast($v, $event, [$race => [$a]]));
        $paper = ['VotingEventId' => $event, 'VoterMundaneId' => $v['mundane_id'], 'IsPaper' => 1, 'Votes' => VotingFixture::votes([$race => [$b]])];
        $this->assertArrayHasKey('Reason', $this->f->as($this->f->officer, 'CastBallot', $paper)['Fields'] ?? []);
        $this->refused('confirm_required', $this->f->as($this->f->officer, 'CastBallot', $paper + ['Reason' => 'Handed in']));
        VotingFixture::ok($this->f->as($this->f->officer, 'CastBallot', $paper + ['Reason' => 'Handed in', 'OverwriteConfirm' => 1]));
        $this->assertSame(1, $this->f->voting->ballot_counts($event)['total']);
        $this->assertCount(1, $this->f->voting->paper_replacement_notices($v['mundane_id']));
    }

    public function testAnUnfinishedOrUnreadyDraftNeverOpensByItself(): void
    {
        [$empty] = $this->f->event(['Monarch' => ['plurality', []]]);
        [$unready] = $this->f->event(['Adopt it?' => ['yesno', []]]);
        $this->f->voting->cycle_event_status();
        $this->assertSame('draft', $this->eventStatus($empty));
        $this->assertSame('draft', $this->eventStatus($unready));
        $this->assertNotSame(0, (int) $this->f->as($this->f->officer, 'OpenEvent', ['VotingEventId' => $empty])['Status']);
        VotingFixture::ok($this->f->as($this->f->officer, 'MarkReady', ['VotingEventId' => $unready, 'Ready' => 1]));
        $this->f->voting->cycle_event_status();
        $this->assertSame('open', $this->eventStatus($unready));
    }

    public function testVotingClosesOnTimeWithoutAnyoneOpeningThePage(): void
    {
        [$event, $race, [$a]] = $this->openRace();
        VotingClock::freeze(time() + 49 * 3600);
        $this->refused('closed', $this->f->cast($this->f->voter(), $event, [$race => [$a]]));
        $this->f->voting->cycle_event_status();
        $this->assertSame('closed', $this->eventStatus($event));
    }

    public function testClearingOneRaceKeepsTheVotesInTheOthers(): void
    {
        $c = [$this->f->voter('c1'), $this->f->voter('c2')];
        [$event, $r] = $this->f->event(['Monarch' => ['plurality', array_column($c, 'mundane_id')], 'Adopt it?' => ['yesno', []]]);
        $this->f->open($event);
        [$race, [$a]] = $r['Monarch'];
        [$q, [$yes]]  = $r['Adopt it?'];
        $v = $this->f->voter();
        VotingFixture::ok($this->f->cast($v, $event, [$race => [$a], $q => [$yes]]));
        $this->refused('confirm_required', $this->f->as($this->f->officer, 'ReopenEvent', ['VotingEventId' => $event]));
        VotingFixture::ok($this->f->as($this->f->officer, 'ReopenEvent', ['VotingEventId' => $event, 'Confirm' => 1]));
        $this->refused('closed', $this->f->cast($v, $event, [$q => [$yes]]));
        VotingFixture::ok($this->f->as($this->f->officer, 'EditRace', ['VotingRaceId' => $q, 'Title' => 'Reject it?']));
        $this->refused('decision_required', $this->f->as($this->f->officer, 'ResumeEvent', ['VotingEventId' => $event]));
        VotingFixture::ok($this->f->as($this->f->officer, 'ResumeEvent', ['VotingEventId' => $event, 'Decision' => 'discard']));
        $this->assertSame([$q], array_map('intval', $this->f->voting->pending_revote_race_ids($event, $v['mundane_id'])));
        $this->f->close($event);
        $t = $this->f->voting->tally($event);
        $this->assertSame(1, $t[$race]['result']['counts'][$a]);
        $this->assertSame(0, $t[$q]['result']['yes']);
        $this->assertSame(1, $t[$q]['result']['blank']);
    }

    public function testATieBlocksPublishingUntilSomeoneDecidesAndSaysHow(): void
    {
        [$event, $race, [$a, $b]] = $this->openRace();
        VotingFixture::ok($this->f->cast($this->f->officer, $event, [$race => [$a]]));
        VotingFixture::ok($this->f->cast($this->f->regent, $event, [$race => [$b]]));
        $this->f->close($event);
        $this->assertNotSame(0, (int) $this->f->as($this->f->officer, 'Publish', ['VotingEventId' => $event])['Status']);
        $this->assertNotSame(0, (int) $this->f->as($this->f->officer, 'ResolveTie', ['VotingRaceId' => $race, 'WinnerChoiceId' => $b])['Status'], 'a note is required');
        VotingFixture::ok($this->f->as($this->f->officer, 'ResolveTie', ['VotingRaceId' => $race, 'WinnerChoiceId' => $b, 'Note' => 'Coin toss']));
        VotingFixture::ok($this->f->as($this->f->officer, 'Publish', ['VotingEventId' => $event]));
        $this->assertSame($b, (int) $this->f->voting->tally($event)[$race]['final']['winner_id']);
    }

    public function testNoMajorityCanGoToARunoffDraft(): void
    {
        [$event, $race, $ch] = $this->openRace('majority', 3);
        foreach ([0, 0, 1, 1, 2] as $i) {
            VotingFixture::ok($this->f->cast($this->f->voter(), $event, [$race => [$ch[$i]]]));
        }
        $this->f->close($event);
        $this->assertSame('majority', $this->f->voting->tally($event)[$race]['final']['needs']);
        VotingFixture::ok($this->f->as($this->f->officer, 'ResolveNoMajority', ['VotingRaceId' => $race, 'Resolution' => 'runoff']));
        $runoff = (int) $this->f->voting->tally($event)[$race]['final']['runoff_event_id'];
        $this->assertSame('draft', $this->eventStatus($runoff));
        $this->assertCount(2, $this->f->as($this->f->officer, 'GetEvent', ['VotingEventId' => $runoff])['Event']['races'][0]['choices']);
    }

    public function testAMissedQuorumIsNotAResultUntilOverriddenWithAReason(): void
    {
        [$event, $race, [$a]] = $this->openRace('plurality', 2, ['QuorumType' => 'count', 'QuorumValue' => 5]);
        VotingFixture::ok($this->f->cast($this->f->officer, $event, [$race => [$a]]));
        $this->f->close($event);
        $this->assertSame('no_quorum', $this->f->voting->tally($event)[$race]['final']['outcome']);
        $this->assertNotSame(0, (int) $this->f->as($this->f->officer, 'OverrideQuorum', ['VotingEventId' => $event, 'Override' => 1])['Status']);
        VotingFixture::ok($this->f->as($this->f->officer, 'OverrideQuorum', ['VotingEventId' => $event, 'Override' => 1, 'Note' => 'Storm']));
        $this->assertSame($a, (int) $this->f->voting->tally($event)[$race]['final']['winner_id']);
    }

    public function testVotingIsOffUntilAnAdministratorTurnsItOnForAKingdom(): void
    {
        $this->f->enable(false);
        $card = fn (int $who) => $this->f->voting->scope_card('kingdom', $this->f->kingdomId, $who)['link'];
        $this->assertTrue($card($this->f->officer['mundane_id']), 'officers are told it exists');
        $this->assertFalse($card($this->f->voter()['mundane_id']), 'members are not');
        $new = ['ScopeType' => 'kingdom', 'ScopeId' => $this->f->kingdomId, 'EventType' => 'election', 'Title' => 'X', 'StartDate' => '2030-01-01T10:00', 'EndDate' => '2030-01-02T10:00'];
        $this->assertNotSame(0, (int) $this->f->as($this->f->officer, 'CreateEvent', $new)['Status']);
        $this->assertNotSame(0, (int) $this->f->as($this->f->officer, 'SetKingdomVoting', ['KingdomId' => $this->f->kingdomId, 'Enabled' => 1])['Status']);
        VotingFixture::ok($this->f->as($this->f->admin(), 'SetKingdomVoting', ['KingdomId' => $this->f->kingdomId, 'Enabled' => 1]));
        VotingFixture::ok($this->f->as($this->f->officer, 'CreateEvent', $new));
    }

    public function testMergingTwoPlayersLeavesOneBallot(): void
    {
        [$event, $race, [$a, $b]] = $this->openRace();
        $old = $this->f->voter('old');
        $new = $this->f->voter('new');
        VotingFixture::ok($this->f->cast($old, $event, [$race => [$a]]));
        VotingFixture::ok($this->f->cast($new, $event, [$race => [$b]]));
        $admin = $this->f->admin();
        $this->f->reset();
        VotingFixture::ok((new Player())->MergePlayer(['Token' => $admin['token'], 'FromMundaneId' => $old['mundane_id'], 'ToMundaneId' => $new['mundane_id']]));
        $this->f->close($event);
        $counts = $this->f->voting->tally($event)[$race]['result']['counts'];
        $this->assertSame(1, array_sum($counts));
        $left = $this->f->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'voting_ballot WHERE voter_mundane_id = ' . $old['mundane_id'])->fetchColumn();
        $this->assertSame(0, (int) $left);
    }

    /** The ballot, the roll and the Voting Eligible report must agree under every kingdom's rule. */
    public function testEligibilityAgreesWithTheReportInEveryKingdom(): void
    {
        $people = [$this->f->voter('good'), $this->f->voter('nodues', false), $this->f->voter('few', true, 1)];
        $ids = array_column($people, 'mundane_id');
        $in  = implode(',', $ids);
        foreach (VotingRules::supportedKingdomIds() as $kid) {
            foreach (['park' => "park_id = {$this->f->parkId}", 'mundane' => "mundane_id IN ($in)", 'attendance' => "mundane_id IN ($in)", 'dues' => "mundane_id IN ($in)"] as $t => $where) {
                $this->f->pdo->exec('UPDATE ' . DB_PREFIX . "$t SET kingdom_id = $kid WHERE $where");
            }
            $report = [];
            foreach ((new Report())->GetVotingEligible(VotingRules::rulesForKingdom($kid) + ['KingdomId' => $kid, 'ParkId' => $this->f->parkId])['Players'] as $p) {
                $report[(int) $p['MundaneId']] = !empty($p['VotingEligible']);
            }
            $roll = array_map('intval', $this->f->voting->compute_eligible_roll('park', $this->f->parkId)['ids']);
            foreach ($ids as $id) {
                $says = $report[$id] ?? false;
                $live = $this->f->voting->check_eligibility_live($id, 'park', $this->f->parkId);
                $this->assertSame($says, (bool) $live['eligible'], "kingdom $kid, player $id: " . json_encode($live['reason'] ?? null));
                $this->assertSame($says, in_array($id, $roll, true), "roll, kingdom $kid, player $id");
            }
        }
        $this->f->pdo->exec('DELETE FROM ' . DB_PREFIX . "attendance WHERE mundane_id IN ($in)");
    }

    /** The old module never recorded its actions; a silent log is as bad as none. */
    public function testEveryStepIsInTheHistoryWithoutTheVotersName(): void
    {
        [$event, $race, [$a]] = $this->openRace();
        VotingFixture::ok($this->f->cast($this->f->voter('secret'), $event, [$race => [$a]]));
        $this->f->close($event);
        $log = $this->f->voting->audit_log($event, 500, true);
        $actions = array_column($log, 'action');
        foreach (['event_created', 'race_created', 'candidate_added', 'ballot_cast', 'event_updated'] as $x) {
            $this->assertContains($x, $actions);
        }
        $this->assertStringNotContainsString('secret', json_encode($log));
    }
}
