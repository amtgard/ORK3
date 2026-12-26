<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Arts & Sciences competition tool: who may see what under anonymous judging, score saving, the
 * results frozen at close, and the edits that used to report success and save nothing.
 */
final class ArtsSciencesCompetitionTest extends TestCase
{
    private PlayerProfileFixture $fixture;
    private PDO $pdo;
    private ArtsSciences $as;
    private int $kingdomId;
    private int $cid;
    /** @var array<string, array{mundane_id: int, park_id: int, kingdom_id: int, username: string, token: string}> */
    private array $people = [];
    /** @var list<int> */
    private array $competitionIds = [];

    protected function setUp(): void
    {
        if (!ork3_test_db_available()) {
            $this->markTestSkipped('Test database is not available.');
        }
        unset($_SESSION['is_authorized_mundane_id']);
        $this->fixture = PlayerProfileFixture::create();
        $this->pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', DB_HOSTNAME, DB_PORT, DB_DATABASE),
            DB_USERNAME,
            DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        if (!$this->pdo->query("SHOW TABLES LIKE '" . DB_PREFIX . "as_entry_recommendation'")->fetchColumn()) {
            $this->markTestSkipped('Arts & Sciences migrations are not applied to the test database.');
        }
        $parkId = $this->fixture->firstParkId();
        foreach (['officer', 'judge1', 'judge2', 'artisan1', 'artisan2', 'member'] as $who) {
            $this->people[$who] = $this->fixture->createPlayer($parkId, 'as' . $who);
        }
        $this->kingdomId = $this->people['officer']['kingdom_id'];
        $this->fixture->insertScopedAuth($this->people['officer']['mundane_id'], 0, $this->kingdomId, 'edit');
        $this->as  = new ArtsSciences();
        $this->cid = $this->newCompetition();
    }

    protected function tearDown(): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        if (isset($this->pdo)) {
            $p = DB_PREFIX;
            foreach ($this->competitionIds as $cid) {
                $this->pdo->exec("DELETE er FROM {$p}as_entry_recommendation er JOIN {$p}as_entry e ON e.entry_id = er.entry_id WHERE e.competition_id = $cid");
                $this->pdo->exec("DELETE s FROM {$p}as_score s JOIN {$p}as_entry e ON e.entry_id = s.entry_id WHERE e.competition_id = $cid");
                foreach (['entry', 'judge', 'participant', 'taxonomy', 'criterion', 'award', 'winner', 'result_snapshot', 'competition'] as $t) {
                    $this->pdo->exec("DELETE FROM {$p}as_$t WHERE competition_id = $cid");
                }
            }
            foreach ($this->people as $m) {
                $id = $m['mundane_id'];
                $this->pdo->exec("DELETE FROM {$p}notification WHERE mundane_id = $id");
                $this->pdo->exec("DELETE FROM {$p}mundane_design WHERE mundane_id = $id");
                $this->pdo->exec("DELETE FROM {$p}recommendations WHERE mundane_id = $id OR recommended_by_id = $id");
                $this->pdo->exec("DELETE FROM {$p}as_preset_taxonomy WHERE created_by = $id");
                $this->pdo->exec("DELETE FROM {$p}as_preset_award WHERE created_by = $id");
            }
        }
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }

    // ---- helpers ------------------------------------------------------

    /** Call a lib method as one of the fixture's people. */
    private function call(string $who, string $method, array $request = []): array
    {
        unset($_SESSION['is_authorized_mundane_id']);
        return $this->as->$method($request + ['Token' => $this->people[$who]['token'], 'CompetitionId' => $this->cid ?? 0]);
    }

    private function ok(array $response): mixed
    {
        $this->assertSame(0, $response['Status'], json_encode($response));
        return $response['Detail'] ?? null;
    }

    private function refused(array $response, string $because = ''): void
    {
        $this->assertNotSame(0, $response['Status'], json_encode($response));
        if ($because !== '') {
            $this->assertStringContainsString($because, (string)($response['Detail'] ?? ''));
        }
    }

    private function newCompetition(array $extra = []): int
    {
        unset($_SESSION['is_authorized_mundane_id']);
        $id = (int)$this->ok($this->as->CreateCompetition($extra + [
            'Token' => $this->people['officer']['token'], 'KingdomId' => $this->kingdomId, 'Name' => 'AS test', 'Status' => 'open',
        ]));
        $this->competitionIds[] = $id;
        return $id;
    }

    private function field(string $name): int
    {
        foreach ($this->ok($this->call('officer', 'GetTaxonomy')) as $t) {
            if ($t['Name'] === $name) {
                return $t['TaxonomyId'];
            }
        }
        $this->fail("No field named $name");
    }

    private function one(string $sql): mixed
    {
        return $this->pdo->query($sql)->fetchColumn();
    }

    /** Two artisans with one Owl entry each, two judges, judging open. @return array<string,int> */
    private function seedJudging(array $settings = []): array
    {
        $ids = [];
        foreach (['artisan1', 'artisan2'] as $i => $who) {
            $pid = (int)$this->ok($this->call('officer', 'SaveParticipant', ['MundaneId' => $this->people[$who]['mundane_id'], 'Persona' => "Secret $who", 'Notes' => "note $who"]));
            $ids[$who] = $pid;
            $ids["entry_$who"] = (int)$this->ok($this->call('officer', 'SaveEntry', [
                'ParticipantId' => $pid, 'TaxonomyId' => $this->field('Owl'), 'Title' => "Piece $i", 'EntryNumber' => 'N' . ($i + 7),
            ]));
        }
        foreach (['judge1', 'judge2'] as $who) {
            $ids[$who] = (int)$this->ok($this->call('officer', 'SaveJudge', ['MundaneId' => $this->people[$who]['mundane_id'], 'Persona' => "Hidden $who"]));
        }
        $this->ok($this->call('officer', 'UpdateCompetition', $settings + ['Status' => 'judging']));
        foreach (['artisan1', 'artisan2'] as $who) {
            if (($settings['Status'] ?? 'judging') === 'judging') {
                $this->ok($this->call('judge1', 'CheckInEntry', ['EntryId' => $ids["entry_$who"]]));
            }
        }
        return $ids;
    }

    private function scoreAll(array $ids, string $judge, string $entry, float $score, string $feedback = ''): void
    {
        foreach ($this->ok($this->call('officer', 'GetCriteria')) as $c) {
            $this->ok($this->call($judge, 'SaveScore', [
                'EntryId' => $ids["entry_$entry"], 'JudgeId' => $ids[$judge], 'CriterionId' => $c['CriterionId'], 'Score' => $score, 'Feedback' => $feedback,
            ]));
        }
    }

    // ---- anonymous judging --------------------------------------------

    public function testAnonymousResultsNeverNameAnArtisanOrExposeOtherJudges(): void
    {
        $ids = $this->seedJudging(['AnonymousJudging' => 1]);
        $this->ok($this->call('officer', 'SaveAward', ['Name' => 'Top 2', 'AwardType' => 'custom', 'Rules' => ['ranking' => ['mode' => 'top_n_per_participant', 'n' => 2]]]));
        // A second entry, so the per-participant award nests full entry rows.
        $ids['entry_extra'] = (int)$this->ok($this->call('officer', 'SaveEntry', ['Override' => 1, 'ParticipantId' => $ids['artisan1'], 'TaxonomyId' => $this->field('Dragon'), 'Title' => 'Extra', 'Status' => 'checked_in']));
        foreach (['artisan1' => 4.0, 'artisan2' => 3.0, 'extra' => 5.0] as $entry => $score) {
            $this->scoreAll($ids, 'judge1', $entry, $score);
            $this->scoreAll($ids, 'judge2', $entry, $score);
        }
        $live = ['judge1' => $this->ok($this->call('judge1', 'ComputeResults'))];
        $this->refused($this->call('member', 'ComputeResults'));

        $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => 'closed']));
        $views = $live + ['closed judge2' => $this->ok($this->call('judge2', 'ComputeResults')), 'closed member' => $this->ok($this->call('member', 'ComputeResults'))];
        $park = (string)$this->one('SELECT name FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $this->people['artisan1']['park_id']);
        foreach ($views as $label => $detail) {
            $json = json_encode($detail);
            $this->assertStringNotContainsString('Secret', $json, $label);
            $this->assertStringNotContainsString('"MundaneId":' . $this->people['artisan1']['mundane_id'], $json, $label);
            $this->assertStringNotContainsString(json_encode($park), $json, $label);
            $this->assertArrayNotHasKey('EntryFeedback', $detail, $label);
            foreach ($detail['Entries'] as $e) {
                $this->assertSame([], $e['JudgeScores'], $label);
                $this->assertSame([], $e['JudgeCriterionScores'], $label);
            }
            $nested = 0;
            foreach ($detail['Awards'] as $a) {
                foreach ($a['Winners'] as $w) {
                    if ($w['Type'] === 'entry') {
                        $number = array_column($detail['Entries'], 'EntryNumber', 'EntryId')[$w['EntryId']];
                        $this->assertSame("Entry #$number", $w['Persona'], $label);
                    }
                    foreach ($w['TopEntries'] ?? [] as $te) {
                        $nested++;
                        $this->assertSame([], $te['JudgeScores'], $label);
                        $this->assertSame([], $te['LadderCounts'], $label);
                    }
                }
            }
            $this->assertGreaterThan(0, $nested, $label);
        }
        // Officers still see everything, live and frozen.
        $this->assertStringContainsString('Secret artisan1', json_encode($this->ok($this->call('officer', 'ComputeResults'))));
    }

    public function testJudgeSeesOnlyTheirOwnScoresWhenJudgingIsNotAnonymous(): void
    {
        $ids = $this->seedJudging();
        $this->scoreAll($ids, 'judge1', 'artisan1', 4.0);
        $this->scoreAll($ids, 'judge2', 'artisan1', 2.0);
        $entries = array_column($this->ok($this->call('judge1', 'ComputeResults'))['Entries'], null, 'EntryId');
        $this->assertSame([$ids['judge1']], array_keys($entries[$ids['entry_artisan1']]['JudgeScores']));
        $this->assertSame('Secret artisan1', $entries[$ids['entry_artisan1']]['Persona']);
    }

    public function testRecommendationContextDoesNotIdentifyTheArtisan(): void
    {
        $ids = $this->seedJudging(['AnonymousJudging' => 1]);
        $judge = $this->people['judge1']['mundane_id'];
        $artisan = $this->people['artisan1']['mundane_id'];
        // An older recommendation for the same player, made somewhere else.
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "recommendations (mundane_id, recommended_by_id, kingdomaward_id, award_id, `rank`, reason, date_recommended) VALUES ($artisan, $judge, 1, 1, 1, 'old', '2020-01-01')");
        $ctx = $this->ok($this->call('judge1', 'GetRecContext', ['EntryId' => $ids['entry_artisan1']]));
        $this->assertTrue($ctx['HasArtisan']);
        $this->assertNull($ctx['ExistingRec']);
        $this->assertSame('{}', json_encode($ctx['AwardRanks']));
        $this->assertStringNotContainsString((string)$artisan, json_encode($ctx));
    }

    public function testRecommendationIsShownOnTheEntryItWasMadeFrom(): void
    {
        $ids = $this->seedJudging(['AnonymousJudging' => 1]);
        $second = (int)$this->ok($this->call('officer', 'SaveEntry', ['Override' => 1, 'ParticipantId' => $ids['artisan1'], 'Title' => 'Second']));
        $ka = (int)$this->one('SELECT ka.kingdomaward_id FROM ' . DB_PREFIX . 'kingdomaward ka JOIN ' . DB_PREFIX . "award a ON a.award_id = ka.award_id WHERE ka.kingdom_id = {$this->kingdomId} AND a.is_ladder = 1 ORDER BY ka.kingdomaward_id LIMIT 1");
        if (!$ka) {
            $this->markTestSkipped('No ladder award in the test kingdom.');
        }
        $this->ok($this->call('judge1', 'SaveRec', ['EntryId' => $ids['entry_artisan1'], 'KingdomAwardId' => $ka, 'Rank' => 1, 'Reason' => 'Fine work']));
        $this->assertSame('Fine work', $this->ok($this->call('judge1', 'GetRecContext', ['EntryId' => $ids['entry_artisan1']]))['ExistingRec']['Reason']);
        $this->assertNull($this->ok($this->call('judge1', 'GetRecContext', ['EntryId' => $second]))['ExistingRec']);
        $this->assertNull($this->ok($this->call('judge2', 'GetRecContext', ['EntryId' => $ids['entry_artisan1']]))['ExistingRec']);
    }

    // ---- visibility ---------------------------------------------------

    public function testMembersSeeTheBasicsOnceACompetitionLeavesDraft(): void
    {
        $this->assertSame('AS test', $this->ok($this->call('member', 'GetCompetition'))['Name']);
        foreach (['GetEntries', 'GetParticipants', 'GetJudges', 'GetScores', 'ComputeResults'] as $method) {
            $this->refused($this->call('member', $method));
        }
        $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => 'draft']));
        $this->refused($this->call('member', 'GetCompetition'));
    }

    // ---- scores -------------------------------------------------------

    public function testScoreSavesUpdateInPlaceAndOnlyTheNamedJudgeMaySave(): void
    {
        $ids = $this->seedJudging();
        $crit = $this->ok($this->call('officer', 'GetCriteria'))[0]['CriterionId'];
        $req = ['EntryId' => $ids['entry_artisan1'], 'JudgeId' => $ids['judge1'], 'CriterionId' => $crit, 'Feedback' => "It's good"];
        $a = $this->ok($this->call('judge1', 'SaveScore', $req + ['Score' => 4.2]));
        $b = $this->ok($this->call('judge1', 'SaveScore', $req + ['Score' => 2]));
        $this->assertSame($a, $b);
        $this->assertSame(1, (int)$this->one('SELECT COUNT(*) FROM ' . DB_PREFIX . "as_score WHERE entry_id = {$ids['entry_artisan1']}"));
        $this->assertSame(2.0, (float)$this->one('SELECT score FROM ' . DB_PREFIX . "as_score WHERE score_id = $a"));
        $this->refused($this->call('judge2', 'SaveScore', $req + ['Score' => 5]));
        $this->refused($this->call('member', 'SaveScore', $req + ['Score' => 5]));
        $this->refused($this->call('judge1', 'SaveScore', $req + ['Score' => 50]), 'range');
        $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => 'closed']));
        $this->refused($this->call('judge1', 'SaveScore', $req + ['Score' => 5]), 'closed');
        $this->ok($this->call('officer', 'SaveScore', $req + ['Score' => 5, 'Override' => 1]));
    }

    public function testJudgingWindowAllowsForTimeZones(): void
    {
        $ids = $this->seedJudging();
        $crit = $this->ok($this->call('officer', 'GetCriteria'))[0]['CriterionId'];
        $req = ['EntryId' => $ids['entry_artisan1'], 'JudgeId' => $ids['judge1'], 'CriterionId' => $crit, 'Score' => 3];
        $window = function (string $start, string $end): void {
            $this->pdo->exec('UPDATE ' . DB_PREFIX . "as_competition SET judging_starts_at = '" . date('Y-m-d H:i:s', strtotime($start)) . "', judging_ends_at = '" . date('Y-m-d H:i:s', strtotime($end)) . "' WHERE competition_id = {$this->cid}");
        };
        $window('+2 hours', '+5 hours'); // e.g. an event on Eastern time, seen from the server
        $this->ok($this->call('judge1', 'SaveScore', $req));
        $window('-5 hours', '-2 hours');
        $this->ok($this->call('judge1', 'SaveScore', $req));
        $window('+3 days', '+4 days');
        $this->refused($this->call('judge1', 'SaveScore', $req), 'not opened');
        $window('-4 days', '-3 days');
        $this->refused($this->call('judge1', 'SaveScore', $req), 'window has closed');
    }

    public function testJudgingPastMidnightEndsTheNextDay(): void
    {
        $id = $this->newCompetition(['CompetitionDate' => '2027-03-06', 'EntriesDueAt' => '21:30', 'JudgingStartsAt' => '22:00', 'JudgingEndsAt' => '01:00']);
        $c = $this->ok($this->call('officer', 'GetCompetition', ['CompetitionId' => $id]));
        $this->assertSame(['2027-03-06 21:30:00', '2027-03-06 22:00:00', '2027-03-07 01:00:00'], [$c['EntriesDueAt'], $c['JudgingStartsAt'], $c['JudgingEndsAt']]);

        $id = $this->newCompetition(['CompetitionDate' => '2027-03-06', 'EntriesDueAt' => '23:45', 'JudgingStartsAt' => '00:15', 'JudgingEndsAt' => '03:15']);
        $c = $this->ok($this->call('officer', 'GetCompetition', ['CompetitionId' => $id]));
        $this->assertSame('2027-03-05 23:45:00', $c['EntriesDueAt']);

        $this->refused($this->call('officer', 'CreateCompetition', ['KingdomId' => $this->kingdomId, 'JudgingStartsAt' => '10:00']), 'date');
    }

    // ---- results after close ------------------------------------------

    public function testEntrantsReadThePublishedScoreAndFeedback(): void
    {
        $ids = $this->seedJudging(['ShareWithEntrants' => 'scores_feedback']);
        $this->scoreAll($ids, 'judge1', 'artisan1', 4.0, 'Lovely stitching');
        $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => 'closed']));
        foreach ($this->ok($this->call('officer', 'GetCriteria')) as $c) {
            $this->ok($this->call('officer', 'SaveScore', [
                'Override' => 1, 'EntryId' => $ids['entry_artisan1'], 'JudgeId' => $ids['judge1'], 'CriterionId' => $c['CriterionId'], 'Score' => 1, 'Feedback' => 'changed',
            ]));
        }
        $published = array_column($this->ok($this->call('artisan1', 'ComputeResults'))['Entries'], 'Aggregate', 'EntryId')[$ids['entry_artisan1']];
        unset($_SESSION['is_authorized_mundane_id']);
        $mine = $this->ok($this->as->GetMyEntryResults($this->people['artisan1']['token'], $ids['entry_artisan1']));
        $this->assertEquals(4.0, $published);
        $this->assertEquals($published, $mine['Aggregate']);
        $this->assertSame('Judge 1', $mine['Feedback'][0]['Judge']);
        $this->assertSame('Lovely stitching', $mine['Feedback'][0]['Feedback'][0]['Feedback']);
        $this->assertStringNotContainsString('Hidden', json_encode($mine));
        unset($_SESSION['is_authorized_mundane_id']);
        $this->refused($this->as->GetMyEntryResults($this->people['artisan2']['token'], $ids['entry_artisan1']));
    }

    // ---- edits that used to be lost -----------------------------------

    private function mine(string $who): array
    {
        unset($_SESSION['is_authorized_mundane_id']);
        return array_column($this->ok($this->as->GetMyEntries($this->people[$who]['token'])), null, 'EntryId');
    }

    public function testEntrantSeesTheirEntryFromOpeningUntilTheResults(): void
    {
        $ids = $this->seedJudging(['Status' => 'draft', 'ShareWithEntrants' => 'feedback']);
        $this->assertSame([], $this->mine('artisan1'), 'a draft is still private');
        $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => 'open']));
        $entry = $this->mine('artisan1')[$ids['entry_artisan1']];
        $this->assertSame(['N7', 'open', false, null], [$entry['EntryNumber'], $entry['CompetitionStatus'], $entry['Shareable'], $entry['Mode']]);

        $this->ok($this->call('officer', 'SaveEntry', ['EntryId' => $ids['entry_artisan2'], 'ParticipantId' => $ids['artisan2'], 'Title' => 'Gone', 'Status' => 'withdrawn']));
        $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => 'closed']));
        $entry = $this->mine('artisan1')[$ids['entry_artisan1']];
        $this->assertSame([true, 'feedback'], [$entry['Shareable'], $entry['Mode']]);
        $this->assertFalse($this->mine('artisan2')[$ids['entry_artisan2']]['Shareable']);
    }

    public function testMembersDoNotReceiveWhatEntrantsWroteOrHowTheyScored(): void
    {
        $ids = $this->seedJudging();
        $this->ok($this->call('officer', 'SaveEntry', ['EntryId' => $ids['entry_artisan1'], 'ParticipantId' => $ids['artisan1'], 'Title' => 'Piece', 'Description' => 'my words', 'Documentation' => 'my sources']));
        $this->scoreAll($ids, 'judge1', 'artisan1', 4.0);
        $this->assertStringContainsString('my sources', json_encode($this->ok($this->call('judge1', 'GetEntries'))));
        $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => 'closed']));

        $entries = $this->ok($this->call('member', 'GetEntries'));
        $this->assertStringNotContainsString('my ', json_encode($entries));
        $this->assertTrue(array_column($entries, 'HasDocumentation', 'EntryId')[$ids['entry_artisan1']]);
        foreach ($this->ok($this->call('member', 'ComputeResults'))['Entries'] as $e) {
            $this->assertSame([], $e['CriterionAverages']);
        }
        $this->assertSame([null, null], array_column($this->ok($this->call('member', 'GetJudges')), 'JudgeId'));
        $this->assertNotContains(null, array_column($this->ok($this->call('officer', 'GetJudges')), 'JudgeId'));
    }

    public function testACompetingJudgeWaitsForTheResults(): void
    {
        $this->seedJudging();
        $this->ok($this->call('judge1', 'ComputeResults'));
        $pid = (int)$this->ok($this->call('officer', 'SaveParticipant', ['MundaneId' => $this->people['judge1']['mundane_id'], 'Persona' => 'Competing judge']));
        $this->ok($this->call('officer', 'SaveEntry', ['ParticipantId' => $pid, 'Title' => 'Own piece', 'Override' => 1]));
        $this->refused($this->call('judge1', 'ComputeResults'), 'once it closes');
        $this->ok($this->call('judge2', 'ComputeResults'));
        $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => 'closed']));
        $this->ok($this->call('judge1', 'ComputeResults'));
    }

    public function testParticipantNotesSurviveAnEditAndAreOfficerOnly(): void
    {
        $ids = $this->seedJudging();
        $row = array_column($this->ok($this->call('officer', 'GetParticipants')), null, 'ParticipantId')[$ids['artisan1']];
        $this->assertSame('note artisan1', $row['Notes']);
        $this->ok($this->call('officer', 'SaveParticipant', ['ParticipantId' => $ids['artisan1'], 'MundaneId' => $row['MundaneId'], 'Persona' => 'Renamed']));
        $row = array_column($this->ok($this->call('officer', 'GetParticipants')), null, 'ParticipantId')[$ids['artisan1']];
        $this->assertSame(['Renamed', 'note artisan1'], [$row['Persona'], $row['Notes']]);
        $this->assertArrayNotHasKey('Notes', $this->ok($this->call('judge1', 'GetParticipants'))[0]);
    }

    public function testJudgeCanBeUnlinkedFromAPlayer(): void
    {
        $ids = $this->seedJudging();
        $this->ok($this->call('officer', 'SaveJudge', ['JudgeId' => $ids['judge1'], 'MundaneId' => '', 'Persona' => 'Guest']));
        $this->assertSame(0, (int)$this->one('SELECT COALESCE(mundane_id, 0) FROM ' . DB_PREFIX . "as_judge WHERE judge_id = {$ids['judge1']}"));
        $this->refused($this->call('judge1', 'GetScores'));
    }

    public function testDuplicateEntryNumberIsRefused(): void
    {
        $ids = $this->seedJudging();
        $new = ['Override' => 1, 'ParticipantId' => $ids['artisan2'], 'Title' => 'Clash', 'EntryNumber' => 'N7'];
        $this->refused($this->call('officer', 'SaveEntry', $new), 'already used by "Piece 0"');
        $this->refused($this->call('officer', 'SaveEntry', ['EntryId' => $ids['entry_artisan2']] + $new), 'already used');
        $this->ok($this->call('officer', 'SaveEntry', ['EntryId' => $ids['entry_artisan1'], 'ParticipantId' => $ids['artisan1'], 'Title' => 'Same number', 'EntryNumber' => 'N7']));
        $this->assertSame(2, (int)$this->one('SELECT COUNT(*) FROM ' . DB_PREFIX . "as_entry WHERE competition_id = {$this->cid}"));
    }

    public function testFieldsCanBeAddedNestedAndMovedBackToTheRoot(): void
    {
        $root  = (int)$this->ok($this->call('officer', 'SaveTaxonomy', ['Name' => 'Bardic', 'ParentId' => '']));
        $child = (int)$this->ok($this->call('officer', 'SaveTaxonomy', ['Name' => 'Song', 'ParentId' => $root]));
        $node = fn (int $id): array => array_column($this->ok($this->call('officer', 'GetTaxonomy')), null, 'TaxonomyId')[$id];
        $this->assertSame([null, 0], [$node($root)['ParentId'], $node($root)['Depth']]);
        $this->assertSame([$root, 1], [$node($child)['ParentId'], $node($child)['Depth']]);
        $this->ok($this->call('officer', 'SaveTaxonomy', ['TaxonomyId' => $child, 'Name' => 'Songs']));
        $this->assertSame([$root, 'Songs'], [$node($child)['ParentId'], $node($child)['Name']]);
        $this->refused($this->call('officer', 'SaveTaxonomy', ['TaxonomyId' => $root, 'Name' => 'Bardic', 'ParentId' => $child]), 'inside itself');
        $this->ok($this->call('officer', 'SaveTaxonomy', ['TaxonomyId' => $child, 'Name' => 'Songs', 'ParentId' => '']));
        $this->assertSame([null, 0], [$node($child)['ParentId'], $node($child)['Depth']]);
    }

    public function testAnAwardMustNameAFieldThatExistsHere(): void
    {
        $rule = fn ($id): array => ['Name' => 'Champion', 'AwardType' => 'custom', 'Rules' => ['eligibility' => [['kind' => 'field', 'field_taxonomy_id' => $id]]]];
        $this->refused($this->call('officer', 'SaveAward', $rule('')), 'which field');
        $this->refused($this->call('officer', 'SaveAward', $rule(99999999)), 'which field');
        $this->refused($this->call('officer', 'SaveAward', ['Name' => 'Champion', 'AwardType' => 'best_in_field']), 'field or category');
        $this->ok($this->call('officer', 'SaveAward', $rule($this->field('Owl'))));
    }

    public function testAnAwardMarkedNoviceOnlyIgnoresEveryoneElse(): void
    {
        $this->ok($this->call('officer', 'SaveAward', ['Name' => 'Novice Owl', 'AwardType' => 'best_in_field', 'FieldTaxonomyId' => $this->field('Owl'), 'NoviceOnly' => 1]));
        $ids = $this->seedJudging();
        $this->scoreAll($ids, 'judge1', 'artisan1', 4);
        foreach ($this->ok($this->call('officer', 'ComputeResults'))['Awards'] as $award) {
            if ($award['Award']['Name'] === 'Novice Owl') {
                $this->assertSame([], $award['Winners'], 'neither entrant is a novice');
                return;
            }
        }
        $this->fail('The award is missing from the results.');
    }

    // ---- judging screen ------------------------------------------------

    public function testJudgeIsToldWhichEntriesToSitOut(): void
    {
        $ids = $this->seedJudging();
        $pid = (int)$this->ok($this->call('officer', 'SaveParticipant', ['MundaneId' => $this->people['judge1']['mundane_id'], 'Persona' => 'Competing judge']));
        $own = (int)$this->ok($this->call('officer', 'SaveEntry', ['ParticipantId' => $pid, 'TaxonomyId' => $this->field('Dragon'), 'Title' => 'Own piece', 'Override' => 1]));
        $recused = array_column($this->ok($this->call('judge1', 'GetEntries')), 'Recused', 'EntryId');
        $this->assertTrue($recused[$own]);
        $this->assertFalse($recused[$ids['entry_artisan1']], 'a different field is theirs to judge');
        $this->assertNotContains(true, array_column($this->ok($this->call('judge2', 'GetEntries')), 'Recused'));
    }

    // The A&S controllers extend a base class that changes under them; a method that clashes with it is
    // a fatal error on every request, which no service-level test would notice.
    public function testControllersLoad(): void
    {
        foreach (['ArtsSciences', 'ArtsSciencesAjax'] as $name) {
            require_once DIR_UI . "controller/controller.$name.php";
            $this->assertTrue(is_subclass_of("Controller_$name", Controller::class));
        }
    }

    // ---- entrants enter themselves --------------------------------------

    /** @return array<string, mixed> */
    private function section(string $who): array
    {
        return $this->ok($this->call($who, 'GetMyCompetitionEntries'));
    }

    private function enter(string $who, array $set = []): array
    {
        return $this->call($who, 'SaveMyEntry', $set + ['Title' => 'My piece', 'TaxonomyId' => $this->field('Owl'), 'Documentation' => 'Sources']);
    }

    public function testAMemberEntersEditsAndWithdraws(): void
    {
        $this->assertSame([true, []], [$this->section('member')['CanEnter'], $this->section('member')['Entries']]);
        $a = (int)$this->ok($this->enter('member', ['IsNovice' => 1]));
        $b = (int)$this->ok($this->enter('member', ['Title' => 'Another']));
        $this->assertSame(1, (int)$this->one('SELECT COUNT(*) FROM ' . DB_PREFIX . "as_participant WHERE competition_id = {$this->cid}"), 'one roster row for both');
        $this->ok($this->enter('member', ['EntryId' => $a, 'Title' => 'Renamed', 'TaxonomyId' => $this->field('Garber')]));
        $mine = array_column($this->section('member')['Entries'], null, 'EntryId');
        $this->assertSame(['1', 'Renamed', 'Garber', 1, true, true], [$mine[$a]['EntryNumber'], $mine[$a]['Title'], $mine[$a]['TaxonomyName'], $mine[$a]['IsNovice'], $mine[$a]['CanEdit'], $mine[$a]['CanWithdraw']]);
        $this->assertSame('2', $mine[$b]['EntryNumber']);

        $this->ok($this->call('member', 'WithdrawMyEntry', ['EntryId' => $a]));
        $this->refused($this->enter('member', ['EntryId' => $a]), 'withdrawn');
        $this->ok($this->call('member', 'WithdrawMyEntry', ['EntryId' => $a, 'Undo' => 1]));
        $this->assertSame('registered', $this->section('member')['Entries'][0]['Status']);

        // Nobody else can touch it, or is shown it.
        $this->refused($this->enter('artisan1', ['EntryId' => $a]));
        $this->refused($this->call('artisan1', 'WithdrawMyEntry', ['EntryId' => $a]));
        $this->assertSame([], $this->section('artisan1')['Entries']);
    }

    public function testAnEntryNeedsATitleAndAFieldOfThisCompetition(): void
    {
        $this->refused($this->enter('member', ['Title' => ' ']), 'title');
        $this->refused($this->enter('member', ['TaxonomyId' => 0]), 'field');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . 'as_taxonomy SET active = 0 WHERE taxonomy_id = ' . $this->field('Owl'));
        $this->refused($this->enter('member'), 'field');
        $this->assertSame(0, (int)$this->one('SELECT COUNT(*) FROM ' . DB_PREFIX . "as_participant WHERE competition_id = {$this->cid}"));
    }

    public function testSelfEntryStopsWithTheDeadlineTheStatusOrTheOfficers(): void
    {
        $entry = (int)$this->ok($this->enter('member'));
        $due = fn (string $when): int|false => $this->pdo->exec('UPDATE ' . DB_PREFIX . "as_competition SET entries_due_at = '" . date('Y-m-d H:i:s', strtotime($when)) . "' WHERE competition_id = {$this->cid}");
        $due('-2 hours'); // still before the deadline somewhere
        $this->ok($this->enter('member', ['Title' => 'Just in time']));
        $due('-3 days');
        $this->refused($this->enter('member'), 'closed');
        $this->refused($this->enter('member', ['EntryId' => $entry]), 'closed');
        $this->ok($this->call('member', 'WithdrawMyEntry', ['EntryId' => $entry]));
        $this->refused($this->call('member', 'WithdrawMyEntry', ['EntryId' => $entry, 'Undo' => 1]), 'closed');

        $due('+3 days');
        $this->ok($this->call('officer', 'UpdateCompetition', ['SelfEntry' => 0]));
        $this->refused($this->enter('member'), 'Officers add');
        $this->assertFalse($this->section('member')['CanEnter']);
        $this->ok($this->call('officer', 'UpdateCompetition', ['SelfEntry' => 1, 'Status' => 'draft']));
        $this->refused($this->enter('member'));
        $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => 'judging']));
        $this->refused($this->enter('member'), 'closed');
    }

    // ---- check-in -------------------------------------------------------

    public function testAnEntryIsCheckedInBeforeItIsScored(): void
    {
        $ids = $this->seedJudging(['Status' => 'open']);
        $entry = $ids['entry_artisan1'];
        $crit = $this->ok($this->call('officer', 'GetCriteria'))[0]['CriterionId'];
        $score = ['EntryId' => $entry, 'JudgeId' => $ids['judge1'], 'CriterionId' => $crit, 'Score' => 3];
        $this->refused($this->call('member', 'CheckInEntry', ['EntryId' => $entry]));
        $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => 'judging']));
        $this->refused($this->call('judge1', 'SaveScore', $score), 'Check this entry in');

        $this->ok($this->call('judge2', 'CheckInEntry', ['EntryId' => $entry]));
        $this->ok($this->call('judge1', 'CheckInEntry', ['EntryId' => $entry]));
        $this->ok($this->call('judge1', 'CheckInEntry', ['EntryId' => $entry, 'Undo' => 1]));
        $this->ok($this->call('judge1', 'CheckInEntry', ['EntryId' => $entry]));
        $this->refused($this->call('artisan1', 'WithdrawMyEntry', ['EntryId' => $entry]), 'checked in');
        $this->ok($this->call('judge1', 'SaveScore', $score));
        $this->refused($this->call('judge1', 'CheckInEntry', ['EntryId' => $entry, 'Undo' => 1]), 'already has scores');

        $this->ok($this->call('artisan2', 'WithdrawMyEntry', ['EntryId' => $ids['entry_artisan2']]));
        $this->refused($this->call('judge1', 'CheckInEntry', ['EntryId' => $ids['entry_artisan2']]), 'withdrawn');
        $this->refused($this->call('judge1', 'SaveScore', ['EntryId' => $ids['entry_artisan2']] + $score), 'not judged');
        $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => 'closed']));
        $this->refused($this->call('judge1', 'CheckInEntry', ['EntryId' => $entry]), 'while');
    }

    public function testAJudgeDoesNotCheckInTheirOwnEntry(): void
    {
        $this->seedJudging(['Status' => 'open']);
        $own = (int)$this->ok($this->enter('judge1'));
        $this->refused($this->call('judge1', 'CheckInEntry', ['EntryId' => $own]), 'own entry');
        $this->ok($this->call('judge2', 'CheckInEntry', ['EntryId' => $own]));
        $this->refused($this->enter('judge1', ['EntryId' => $own]), 'already checked in');
    }

    // ---- what entrants see before and after -----------------------------

    public function testMembersReadHowItIsJudgedFromTheStart(): void
    {
        foreach (['GetCriteria', 'GetTaxonomy', 'GetAwards'] as $method) {
            $this->assertNotEmpty($this->ok($this->call('member', $method)), $method);
        }
        $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => 'draft']));
        foreach (['GetCriteria', 'GetTaxonomy', 'GetAwards'] as $method) {
            $this->refused($this->call('member', $method));
        }
    }

    public function testFeedbackOnlyKeepsTheOrderAndHidesTheScores(): void
    {
        $ids = $this->seedJudging(['ShareWithEntrants' => 'feedback']);
        $this->ok($this->call('officer', 'SaveAward', ['Name' => 'Top 2', 'AwardType' => 'custom', 'Rules' => ['ranking' => ['mode' => 'top_n_per_participant', 'n' => 2]]]));
        $this->scoreAll($ids, 'judge1', 'artisan1', 3.5);
        $this->scoreAll($ids, 'judge1', 'artisan2', 4.5);
        $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => 'closed']));

        $seen = $this->ok($this->call('member', 'ComputeResults'));
        $this->assertTrue($seen['ScoresHidden']);
        $this->assertSame([[$ids['entry_artisan2'], 1, null], [$ids['entry_artisan1'], 2, null]], array_map(fn (array $e): array => [$e['EntryId'], $e['Rank'], $e['Aggregate']], $seen['Entries']));
        $this->assertSame('Secret artisan2', $seen['Awards'][0]['Winners'][0]['Persona']);
        $this->assertStringNotContainsString('4.5', json_encode($seen));
        foreach (['officer', 'judge1'] as $who) {
            $this->assertSame(4.5, max(array_column($this->ok($this->call($who, 'ComputeResults'))['Entries'], 'Aggregate')), $who);
        }
        $this->ok($this->call('officer', 'UpdateCompetition', ['ShareWithEntrants' => 'scores']));
        $this->assertSame(4.5, max(array_column($this->ok($this->call('member', 'ComputeResults'))['Entries'], 'Aggregate')));
    }

    public function testAnonymousNamesAreShownAfterTheCloseOnlyWhenTheOfficersSaySo(): void
    {
        $ids = $this->seedJudging(['AnonymousJudging' => 1, 'RevealNames' => 1]);
        $this->scoreAll($ids, 'judge1', 'artisan1', 4);
        $this->assertStringNotContainsString('Secret', json_encode($this->ok($this->call('judge1', 'GetEntries'))), 'not before the results');
        $this->assertStringNotContainsString('Secret', json_encode($this->ok($this->call('judge1', 'ComputeResults'))));
        $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => 'closed']));
        foreach (['ComputeResults', 'GetEntries', 'GetParticipants'] as $method) {
            $this->assertStringContainsString('Secret artisan1', json_encode($this->ok($this->call('member', $method))), $method);
        }
        $this->assertStringNotContainsString('Hidden judge', json_encode($this->ok($this->call('member', 'GetJudges'))), 'judges stay anonymous');
        $this->assertSame([], $this->ok($this->call('judge1', 'ComputeResults'))['Entries'][0]['JudgeScores']);
        $this->ok($this->call('officer', 'UpdateCompetition', ['RevealNames' => 0]));
        $this->assertStringNotContainsString('Secret', json_encode($this->ok($this->call('member', 'ComputeResults'))));
    }

    public function testEntrantsAreToldOnceThatResultsAreOut(): void
    {
        $ids = $this->seedJudging(['ShareWithEntrants' => 'feedback']);
        $this->ok($this->call('artisan2', 'GetMyCompetitionEntries'));
        $this->ok($this->call('officer', 'SaveEntry', ['EntryId' => $ids['entry_artisan2'], 'ParticipantId' => $ids['artisan2'], 'Title' => 'Gone', 'Status' => 'withdrawn']));
        foreach (['closed', 'judging', 'closed'] as $status) {
            $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => $status]));
        }
        $told = fn (string $who): array => Ork3::$Lib->notification->GetForUser($this->people[$who]['mundane_id']);
        $this->assertCount(1, $told('artisan1'));
        $this->assertStringContainsString("AS test are out. See how you placed and read the judges' feedback.", $told('artisan1')[0]['message']);
        $this->assertStringEndsWith('ArtsComp/' . $this->cid, $told('artisan1')[0]['link']);
        $this->assertSame([[], []], [$told('artisan2'), $told('judge1')]);
    }

    public function testPlacesAndAwardsForTheEntrantAndTheirProfile(): void
    {
        $ids = $this->seedJudging(['AnonymousJudging' => 1]);
        $this->scoreAll($ids, 'judge1', 'artisan1', 4);
        $this->scoreAll($ids, 'judge1', 'artisan2', 2);
        $profile = fn (string $viewer): array => $this->ok($this->call($viewer, 'GetPlayerResults', ['MundaneId' => $this->people['artisan1']['mundane_id']]));
        $this->assertNull($this->section('artisan1')['Entries'][0]['Place']);
        $this->assertSame([], $profile('artisan1'));

        $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => 'closed']));
        $place = $this->section('artisan1')['Entries'][0]['Place'];
        $this->assertSame([1, 2], [$place['Rank'], $place['Of']]);
        $this->assertContains(['Name' => 'Best in Show', 'Place' => 1], $place['Awards']);

        // Still anonymous: the player sees it on their own profile, marked, and nobody else does.
        $this->assertTrue($profile('artisan1')[0]['NamesHidden']);
        $this->assertSame([], $profile('member'));
        $this->ok($this->call('officer', 'UpdateCompetition', ['RevealNames' => 1]));
        $this->assertSame([false, 1], [$profile('member')[0]['NamesHidden'], $profile('member')[0]['Rank']]);
        $this->assertArrayNotHasKey('Aggregate', $profile('member')[0]);
    }

    public function testShowingResultsOnTheProfileIsOffUntilThePlayerTurnsItOn(): void
    {
        $id = $this->people['member']['mundane_id'];
        $shown = function () use ($id): int {
            unset($_SESSION['is_authorized_mundane_id']);
            return (int)Ork3::$Lib->player->GetPlayer(['Token' => $this->people['member']['token'], 'MundaneId' => $id])['Player']['ShowAsResults'];
        };
        $this->assertSame(0, $shown());
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "mundane_design (mundane_id, show_as_results) VALUES ($id, 1) ON DUPLICATE KEY UPDATE show_as_results = 1");
        $this->assertSame(1, $shown());
    }

    // ---- presets ------------------------------------------------------

    public function testFieldPresetKeepsOneSetOfSystemFieldsAndTheirReferences(): void
    {
        $ids = $this->seedJudging();
        $this->ok($this->call('officer', 'SaveTaxonomy', ['Name' => 'Leatherwork', 'ParentId' => $this->field('Owl')]));
        $name = 'AS preset ' . bin2hex(random_bytes(4));
        $preset = (int)$this->ok($this->call('officer', 'SaveTaxonomyPreset', ['KingdomId' => $this->kingdomId, 'Name' => $name]));
        $this->refused($this->call('officer', 'SaveTaxonomyPreset', ['KingdomId' => $this->kingdomId, 'Name' => $name]), 'already exists');

        // Also a payload from before the ladder link was stored: matched by name.
        $payload = json_decode((string)$this->one('SELECT payload_json FROM ' . DB_PREFIX . "as_preset_taxonomy WHERE preset_id = $preset"), true);
        foreach ([false, true] as $legacy) {
            if ($legacy) {
                foreach ($payload['nodes'] as &$n) {
                    unset($n['ladder_award_id'], $n['active']);
                }
                unset($n);
                $this->pdo->prepare('UPDATE ' . DB_PREFIX . 'as_preset_taxonomy SET payload_json = ? WHERE preset_id = ?')->execute([json_encode($payload), $preset]);
            }
            $r = $this->ok($this->call('officer', 'LoadTaxonomyPreset', ['PresetId' => $preset]));
            $this->assertSame(0, $r['Skipped']);
            $tax = $this->ok($this->call('officer', 'GetTaxonomy'));
            $this->assertCount(5, $tax);
            $this->assertSame($this->field('Owl'), array_column($tax, null, 'Name')['Leatherwork']['ParentId']);
            $this->assertSame($this->field('Owl'), (int)$this->one('SELECT taxonomy_id FROM ' . DB_PREFIX . "as_entry WHERE entry_id = {$ids['entry_artisan1']}"));
        }
    }

    public function testAwardPresetFindsFieldsAndCriteriaByName(): void
    {
        $doc = array_column($this->ok($this->call('officer', 'GetCriteria')), 'CriterionId', 'Name');
        $bardic = (int)$this->ok($this->call('officer', 'SaveTaxonomy', ['Name' => 'Bardic']));
        $rules = fn (array $elig, array $ranking): array => ['eligibility' => $elig, 'ranking' => $ranking, 'winners' => ['mode' => 'single']];
        $this->ok($this->call('officer', 'SaveAward', ['Name' => 'Crafty Owl', 'AwardType' => 'custom', 'Rules' => $rules([['kind' => 'field', 'field_taxonomy_id' => $this->field('Owl')]], ['mode' => 'criterion_only', 'criterion_id' => $doc['Craftsmanship']])]));
        $this->ok($this->call('officer', 'SaveAward', ['Name' => 'Best Bard', 'AwardType' => 'custom', 'Rules' => $rules([['kind' => 'field', 'field_taxonomy_id' => $bardic]], ['mode' => 'single_best'])]));
        $name = 'AS awards ' . bin2hex(random_bytes(4));
        $saved = $this->ok($this->call('officer', 'SaveAwardPreset', ['KingdomId' => $this->kingdomId, 'Name' => $name]));
        $this->refused($this->call('officer', 'SaveAwardPreset', ['KingdomId' => $this->kingdomId, 'Name' => $name]), 'already exists');

        $other = $this->newCompetition();
        $r = $this->ok($this->call('officer', 'LoadAwardPreset', ['CompetitionId' => $other, 'PresetId' => $saved['PresetId']]));
        $this->assertSame(['Best Bard (needs Bardic)'], $r['Unmatched']);
        $awards = array_column($this->ok($this->call('officer', 'GetAwards', ['CompetitionId' => $other])), null, 'Name');
        $here = array_column($this->ok($this->call('officer', 'GetTaxonomy', ['CompetitionId' => $other])), 'TaxonomyId', 'Name');
        $crit = array_column($this->ok($this->call('officer', 'GetCriteria', ['CompetitionId' => $other])), 'CriterionId', 'Name');
        $this->assertSame($here['Owl'], $awards['Crafty Owl']['Rules']['eligibility'][0]['field_taxonomy_id']);
        $this->assertSame($crit['Craftsmanship'], $awards['Crafty Owl']['Rules']['ranking']['criterion_id']);
        $this->assertNotSame($here['Owl'], $this->field('Owl'));
    }

    // ---- player merge -------------------------------------------------

    public function testMergedPlayerKeepsEntriesAndJudgeSeats(): void
    {
        $ids = $this->seedJudging();
        $from = $this->people['artisan1']['mundane_id'];
        $to   = $this->people['member']['mundane_id'];
        $this->fixture->insertScopedAuth($this->people['officer']['mundane_id'], 0, 0, 'admin');
        unset($_SESSION['is_authorized_mundane_id']);
        Ork3::$Lib->player->MergePlayer(['Token' => $this->people['officer']['token'], 'FromMundaneId' => $from, 'ToMundaneId' => $to]);
        $this->assertSame($to, (int)$this->one('SELECT mundane_id FROM ' . DB_PREFIX . "as_participant WHERE participant_id = {$ids['artisan1']}"));
    }
}
