<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Arts & Sciences competition tool: who may see what under anonymous judging, score saving, the
 * results frozen at close, how winners are suggested and confirmed, and who may change what.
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
        if (!$this->pdo->query("SHOW TABLES LIKE '" . DB_PREFIX . "as_award_decision'")->fetchColumn()) {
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
                foreach (['entry', 'judge', 'participant', 'taxonomy', 'criterion', 'award', 'award_decision', 'winner', 'result_snapshot', 'division', 'competition'] as $t) {
                    $this->pdo->exec("DELETE FROM {$p}as_$t WHERE competition_id = $cid");
                }
            }
            foreach ($this->people as $m) {
                $id = $m['mundane_id'];
                $this->pdo->exec("DELETE FROM {$p}awards WHERE mundane_id = $id");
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

    /** Call a lib method that takes the player's token first and works out the rest. */
    private function asPlayer(string $who, string $method, mixed ...$args): array
    {
        unset($_SESSION['is_authorized_mundane_id']);
        return $this->as->$method($this->people[$who]['token'], ...$args);
    }

    /** The library remembers ladder histories for one request; carry on as in the next one. */
    private function nextRequest(): void
    {
        $this->as = new ArtsSciences();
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

    /** @return array<string, int> criterion name => id */
    private function criterionIds(?int $cid = null): array
    {
        return array_column($this->ok($this->call('officer', 'GetCriteria', ['CompetitionId' => $cid ?? $this->cid])), 'CriterionId', 'Name');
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

    /** @return array<string, array<string, mixed>> award name => its results, as $who sees them */
    private function awards(string $who = 'officer'): array
    {
        $out = [];
        foreach ($this->ok($this->call($who, 'ComputeResults'))['Awards'] as $a) {
            $out[$a['Award']['Name']] = $a;
        }
        return $out;
    }

    /** Confirm an award as suggested, or for the given key => place. */
    private function confirm(string $award, ?array $picks = null, string $note = '', string $who = 'officer'): array
    {
        $a = $this->awards()[$award];
        $winners = [];
        foreach ($picks ?? array_column($a['Suggested'], 'Place', 'Key') as $key => $place) {
            $winners[] = ['Key' => $key, 'Place' => $place];
        }
        return $this->call($who, 'ConfirmAward', ['AwardId' => $a['Award']['AwardId'], 'Winners' => json_encode($winners), 'Note' => $note, 'Basis' => $a['Decision']['Basis']]);
    }

    /** Confirm whatever is still open, as suggested, and close. */
    private function publish(): void
    {
        foreach ($this->awards() as $name => $a) {
            if ($a['Decision']['Status'] !== 'confirmed') {
                $this->ok($this->confirm($name));
            }
        }
        $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => 'closed']));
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

        $this->publish();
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
        $this->publish();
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
        $this->publish();
        foreach ($this->ok($this->call('officer', 'GetCriteria')) as $c) {
            $this->ok($this->call('officer', 'SaveScore', [
                'Override' => 1, 'EntryId' => $ids['entry_artisan1'], 'JudgeId' => $ids['judge1'], 'CriterionId' => $c['CriterionId'], 'Score' => 1, 'Feedback' => 'changed',
            ]));
        }
        $published = array_column($this->ok($this->call('artisan1', 'ComputeResults'))['Entries'], 'Aggregate', 'EntryId')[$ids['entry_artisan1']];
        $mine = $this->ok($this->asPlayer('artisan1', 'GetMyEntryResults', $ids['entry_artisan1']));
        $this->assertEquals(4.0, $published);
        $this->assertEquals($published, $mine['Aggregate']);
        $this->assertSame('Judge 1', $mine['Feedback'][0]['Judge']);
        $this->assertSame('Lovely stitching', $mine['Feedback'][0]['Feedback'][0]['Feedback']);
        $this->assertStringNotContainsString('Hidden', json_encode($mine));
        $this->refused($this->asPlayer('artisan2', 'GetMyEntryResults', $ids['entry_artisan1']));
    }

    // ---- what entrants and competing judges see ------------------------

    private function mine(string $who): array
    {
        return array_column($this->ok($this->asPlayer($who, 'GetMyEntries')), null, 'EntryId');
    }

    public function testEntrantSeesTheirEntryFromOpeningUntilTheResults(): void
    {
        $ids = $this->seedJudging(['Status' => 'draft', 'ShareWithEntrants' => 'feedback']);
        $this->assertSame([], $this->mine('artisan1'), 'a draft is still private');
        $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => 'open']));
        $entry = $this->mine('artisan1')[$ids['entry_artisan1']];
        $this->assertSame(['N7', 'open', false, null], [$entry['EntryNumber'], $entry['CompetitionStatus'], $entry['Shareable'], $entry['Mode']]);

        $this->ok($this->call('officer', 'SaveEntry', ['EntryId' => $ids['entry_artisan2'], 'ParticipantId' => $ids['artisan2'], 'Title' => 'Gone', 'Status' => 'withdrawn']));
        $this->publish();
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
        $this->publish();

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
        $this->publish();
        $this->ok($this->call('judge1', 'ComputeResults'));
    }

    // ---- edits are kept, and refused when they cannot be ----------------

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
        $a = (int)$this->ok($this->enter('member'));
        $b = (int)$this->ok($this->enter('member', ['Title' => 'Another']));
        $this->assertSame(1, (int)$this->one('SELECT COUNT(*) FROM ' . DB_PREFIX . "as_participant WHERE competition_id = {$this->cid}"), 'one roster row for both');
        $this->ok($this->enter('member', ['EntryId' => $a, 'Title' => 'Renamed', 'TaxonomyId' => $this->field('Garber')]));
        $mine = array_column($this->section('member')['Entries'], null, 'EntryId');
        $this->assertSame(['1', 'Renamed', 'Garber', true, true], [$mine[$a]['EntryNumber'], $mine[$a]['Title'], $mine[$a]['TaxonomyName'], $mine[$a]['CanEdit'], $mine[$a]['CanWithdraw']]);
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
        $this->publish();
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
        $this->publish();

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
        $this->publish();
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
        $this->publish();
        $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => 'judging']));
        $this->publish();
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

        $this->publish();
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

    /** Save Design My Profile as its owner. Null leaves a setting alone. */
    private function saveDesign(string $who, array $set): void
    {
        unset($_SESSION['is_authorized_mundane_id']);
        $keys = ['GivenName', 'Surname', 'OtherName', 'UserName', 'Persona', 'PronounId', 'PronounCustom', 'Email', 'Password',
            'Restricted', 'BasicFonts', 'DyslexiaFonts', 'Active', 'ParkMemberSince', 'Heraldry', 'DuesDate', 'DuesSemesters',
            'Waivered', 'ReeveQualified', 'ReeveQualifiedUntil', 'CorporaQualified', 'CorporaQualifiedUntil', 'AboutPersona',
            'AboutStory', 'NamePrefix', 'NameSuffix', 'PronunciationGuide', 'ColorPrimary', 'ColorAccent', 'ColorSecondary',
            'HeroOverlay', 'SuffixComma', 'PhotoFocusX', 'PhotoFocusY', 'PhotoFocusSize', 'ShowBeltline', 'ShowFeastPrefs',
            'ShowMundaneFirst', 'ShowMundaneLast', 'ShowEmail', 'MilestoneConfig', 'NameFont', 'BeltDisplay', 'RemoveDues'];
        $r = Ork3::$Lib->player->UpdatePlayer(['Token' => $this->people[$who]['token'], 'MundaneId' => $this->people[$who]['mundane_id']] + $set + array_fill_keys($keys, null));
        $this->assertSame(0, $r['Status'], json_encode($r));
    }

    public function testShowingResultsOnTheProfileIsOffUntilThePlayerTurnsItOn(): void
    {
        $id = $this->people['member']['mundane_id'];
        $shown = function () use ($id): int {
            unset($_SESSION['is_authorized_mundane_id']);
            return (int)Ork3::$Lib->player->GetPlayer(['Token' => $this->people['member']['token'], 'MundaneId' => $id])['Player']['ShowAsResults'];
        };
        $this->assertSame(0, $shown());
        $this->saveDesign('member', ['ShowAsResults' => 1]);
        $this->assertSame(1, $shown());
        $this->saveDesign('member', ['NamePrefix' => 'Artisan']);
        $this->assertSame(1, $shown(), 'not mentioned, not changed');
        $this->saveDesign('member', ['ShowAsResults' => 0]);
        $this->assertSame(0, $shown());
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
        $doc = $this->criterionIds();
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
        $crit = $this->criterionIds($other);
        $this->assertSame($here['Owl'], $awards['Crafty Owl']['Rules']['eligibility'][0]['field_taxonomy_id']);
        $this->assertSame($crit['Craftsmanship'], $awards['Crafty Owl']['Rules']['ranking']['criterion_id']);
        $this->assertNotSame($here['Owl'], $this->field('Owl'));
    }

    // ---- player merge -------------------------------------------------

    public function testMergedPlayerKeepsEntriesJudgeSeatsAndWins(): void
    {
        $ids = $this->seedJudging();
        $from = $this->people['artisan1']['mundane_id'];
        $to   = $this->people['member']['mundane_id'];
        $this->ok($this->call('officer', 'SaveJudge', ['MundaneId' => $from, 'Persona' => 'Also judges']));
        $this->scoreAll($ids, 'judge1', 'artisan1', 5);
        $this->publish();
        $rows = fn (int $mundane): array => array_map(
            fn (string $table): int => (int)$this->one('SELECT COUNT(*) FROM ' . DB_PREFIX . "$table WHERE competition_id = {$this->cid} AND mundane_id = $mundane"),
            ['as_participant', 'as_judge', 'as_winner'],
        );
        $had = $rows($from);
        $this->assertNotContains(0, $had);
        $this->fixture->insertScopedAuth($this->people['officer']['mundane_id'], 0, 0, 'admin');
        unset($_SESSION['is_authorized_mundane_id']);
        Ork3::$Lib->player->MergePlayer(['Token' => $this->people['officer']['token'], 'FromMundaneId' => $from, 'ToMundaneId' => $to]);
        $this->assertSame([$had, [0, 0, 0]], [$rows($to), $rows($from)]);
    }

    // ---- scoring ---------------------------------------------------------

    /** @param array<string, float|int> $scores criterion name => score */
    private function ballot(array $ids, string $judge, string $entry, array $scores): void
    {
        $criteria = $this->criterionIds();
        foreach ($scores as $name => $score) {
            $this->ok($this->call($judge, 'SaveScore', ['EntryId' => $ids["entry_$entry"], 'JudgeId' => $ids[$judge], 'CriterionId' => $criteria[$name], 'Score' => $score]));
        }
    }

    /** Replace the criteria: name => weight. */
    private function criteria(array $weights): void
    {
        $old = array_column($this->ok($this->call('officer', 'GetCriteria')), 'CriterionId');
        foreach ($weights as $name => $weight) {
            $this->ok($this->call('officer', 'SaveCriterion', ['Name' => $name, 'Weight' => $weight]));
        }
        if (!preg_grep('/documentation/i', array_keys($weights))) { // the award that needs it is in the way
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . "as_award WHERE competition_id = {$this->cid} AND award_type = 'best_documentation'");
        }
        foreach ($old as $id) {
            $this->ok($this->call('officer', 'DeleteCriterion', ['CriterionId' => $id]));
        }
    }

    /** A further entry, added to the ids from seedJudging. Returns the key it wins under. */
    private function addEntry(array &$ids, string $name, string $artisan, string $field): string
    {
        $ids["entry_$name"] = (int)$this->ok($this->call('officer', 'SaveEntry', ['Override' => 1, 'ParticipantId' => $ids[$artisan], 'TaxonomyId' => $this->field($field), 'Title' => $name, 'Status' => 'checked_in']));
        return 'e' . $ids["entry_$name"];
    }

    /** @return array<string, mixed> */
    private function scored(array $ids, string $entry): array
    {
        return array_column($this->ok($this->call('officer', 'ComputeResults'))['Entries'], null, 'EntryId')[$ids["entry_$entry"]];
    }

    private function award(string $name, array $rules): void
    {
        $this->ok($this->call('officer', 'SaveAward', ['Name' => $name, 'AwardType' => 'custom', 'Rules' => $rules]));
    }

    private function engine(string $method, mixed ...$args): mixed
    {
        return (new ReflectionMethod(ArtsSciences::class, $method))->invoke($this->as, ...$args);
    }

    public function testScoresAreCombinedAsTheSettingSays(): void
    {
        $five = [1 => 1.0, 2 => 5.0, 3 => 3.0, 4 => 4.0, 5 => 4.0];
        foreach ([
            ['average', $five, 3.4, []], ['median', $five, 4.0, []], ['drop_both', $five, 3.666667, [1, 2]],
            ['median', [7 => 2.0, 8 => 3.0], 2.5, []],
            ['drop_both', [7 => 2.0, 8 => 4.0], 3.0, []], // nothing to drop with two judges
            ['drop_both', [7 => 4.0, 8 => 4.0, 9 => 4.0], 4.0, [7, 9]],
            ['sum', $five, 17.0, []], ['drop_high', $five, 3.0, [2]], ['drop_low', $five, 4.0, [1]],
            ['average', [], null, []],
        ] as [$method, $scores, $expected, $dropped]) {
            $this->assertSame([$expected, $dropped], $this->engine('combine_scores', $scores, $method), "$method of " . json_encode($scores));
        }
    }

    public function testAnUnfinishedBallotDoesNotCount(): void
    {
        $this->criteria(['Craft' => 1, 'Research' => 1]);
        $ids = $this->seedJudging();
        $this->ballot($ids, 'judge1', 'artisan1', ['Craft' => 3, 'Research' => 3]);
        $this->ballot($ids, 'judge2', 'artisan1', ['Craft' => 5]);
        $this->ballot($ids, 'judge1', 'artisan2', ['Craft' => 5]);
        $one = $this->scored($ids, 'artisan1');
        $this->assertSame([3.0, 1, 1, [$ids['judge2']]], [$one['Aggregate'], $one['JudgeCount'], $one['IncompleteBallots'], $one['PartialJudgeIds']]);
        $this->assertSame([3.0, 3.0], array_values($one['CriterionAverages']));
        $this->assertNull($this->scored($ids, 'artisan2')['Aggregate']);
        $checks = implode("\n", array_column($this->ok($this->call('officer', 'ComputeResults'))['Checks'], 'Message'));
        $this->assertStringContainsString('Hidden judge2 has not scored every criterion', $checks);
        $this->assertStringContainsString('1 entry has no finished ballot', $checks);
        $this->assertArrayNotHasKey('Checks', $this->ok($this->call('judge1', 'ComputeResults')), 'it names judges');
    }

    public function testWeightsAreSharesAndZeroMeansNotCounted(): void
    {
        $this->criteria(['Craft' => 3, 'Research' => 1, 'Just for fun' => 0]);
        $ids = $this->seedJudging();
        $this->ballot($ids, 'judge1', 'artisan1', ['Craft' => 4, 'Research' => 2]); // the zero one is not needed
        $this->ballot($ids, 'judge1', 'artisan2', ['Craft' => 4, 'Research' => 2, 'Just for fun' => 5]);
        $this->assertSame(3.5, $this->scored($ids, 'artisan1')['Aggregate']);
        $this->assertSame(3.5, $this->scored($ids, 'artisan2')['Aggregate']);

        $c = $this->criterionIds();
        foreach ([-1, 'lots', 101] as $bad) {
            $this->refused($this->call('officer', 'SaveCriterion', ['CriterionId' => $c['Craft'], 'Name' => 'Craft', 'Weight' => $bad]), 'weight');
        }
        $this->ok($this->call('officer', 'SaveCriterion', ['CriterionId' => $c['Craft'], 'Name' => 'Craft', 'Weight' => 0]));
        $this->refused($this->call('officer', 'SaveCriterion', ['CriterionId' => $c['Research'], 'Name' => 'Research', 'Weight' => 0]), 'At least one');
    }

    public function testCriterionScoresAddUpToTheFinalScore(): void
    {
        $this->criteria(['Craft' => 2, 'Research' => 1]);
        $ids = $this->seedJudging(['AggregationMethod' => 'drop_both']);
        $this->people['judge3'] = $this->people['member'];
        $ids['judge3'] = (int)$this->ok($this->call('officer', 'SaveJudge', ['MundaneId' => $this->people['member']['mundane_id'], 'Persona' => 'Hidden judge3']));
        $this->ballot($ids, 'judge1', 'artisan1', ['Craft' => 1, 'Research' => 5]);
        $this->ballot($ids, 'judge2', 'artisan1', ['Craft' => 3, 'Research' => 4]);
        $this->ballot($ids, 'judge3', 'artisan1', ['Craft' => 5, 'Research' => 5]);
        $e = $this->scored($ids, 'artisan1');
        $this->assertSame([3.333333, 1], [$e['Aggregate'], $e['EffectiveCount']]);
        $this->assertSame([3.0, 4.0], array_values($e['CriterionAverages']), 'from the judge who counted');
    }

    public function testEqualScoresTieHoweverTheyWereAddedUp(): void
    {
        $this->criteria(['A' => 0.1, 'B' => 0.2, 'C' => 0.3]);
        $ids = $this->seedJudging(['ScoringIncrement' => 0.1]);
        $this->ballot($ids, 'judge1', 'artisan1', ['A' => 3.3, 'B' => 3.3, 'C' => 3.3]);
        $this->ballot($ids, 'judge1', 'artisan2', ['A' => 3.6, 'B' => 3.6, 'C' => 3]); // 3.3, by another route
        $this->award('Best', ['ranking' => ['mode' => 'single_best']]);
        $detail = $this->ok($this->call('officer', 'ComputeResults'));
        $this->assertSame([1, 1], array_column($detail['Entries'], 'Rank'));
        $best = $this->awards()['Best'];
        $this->assertSame([1, 1], array_column($best['Suggested'], 'Place'));
        $this->assertTrue($best['Decision']['NeedsChoice']);
        $this->assertStringContainsString('2 are tied for 1st', $best['Warnings'][0]['message']);
    }

    public function testATiebreakerSettlesPlacesAndJointWinners(): void
    {
        $this->criteria(['Craft' => 1, 'Research' => 1]);
        $ids = $this->seedJudging();
        $this->addEntry($ids, 'third', 'artisan1', 'Dragon');
        $this->ballot($ids, 'judge1', 'artisan1', ['Craft' => 5, 'Research' => 3]);
        $this->ballot($ids, 'judge1', 'artisan2', ['Craft' => 3, 'Research' => 5]);
        $this->ballot($ids, 'judge1', 'third', ['Craft' => 3, 'Research' => 5]);
        $research = $this->criterionIds()['Research'];
        $by = [['kind' => 'higher_in_criterion', 'criterion_id' => $research]];
        $this->award('Joint', ['tiebreakers' => $by, 'allow_co_winners' => 1]);
        $this->award('Podium', ['tiebreakers' => $by, 'winners' => ['mode' => 'top_n', 'n' => 3]]);
        $this->award('One', ['tiebreakers' => $by]);
        $this->award('Drawn', ['tiebreakers' => array_merge($by, [['kind' => 'random']])]);
        $a = $this->awards();
        $this->assertSame([1, 1], array_column($a['Joint']['Suggested'], 'Place'), 'level after the tiebreaker, not just on score');
        $this->assertFalse($a['Joint']['Decision']['NeedsChoice']);
        $this->assertSame([1, 1, 3], array_column($a['Podium']['Suggested'], 'Place'));
        $this->assertFalse($a['Podium']['Decision']['NeedsChoice']);
        $this->assertTrue($a['One']['Decision']['NeedsChoice']);
        $this->assertCount(1, $a['Drawn']['Suggested']);
        $this->assertSame('random_draw', $a['Drawn']['Warnings'][0]['kind']);

        $this->refused($this->call('officer', 'SaveAward', ['Name' => 'X', 'AwardType' => 'custom', 'Rules' => ['tiebreakers' => [['kind' => 'higher_in_criterion']]]]), 'breaks a tie');
    }

    public function testATieAcrossTheLastPlaceIsLeftToThePerson(): void
    {
        $ids = $this->seedJudging();
        $this->addEntry($ids, 'third', 'artisan1', 'Dragon');
        $this->scoreAll($ids, 'judge1', 'artisan1', 5);
        $this->scoreAll($ids, 'judge1', 'artisan2', 4);
        $this->scoreAll($ids, 'judge1', 'third', 4);
        $this->award('Top two', ['winners' => ['mode' => 'top_n', 'n' => 2]]);
        $two = $this->awards()['Top two'];
        $this->assertSame([1, 2, 2], array_column($two['Suggested'], 'Place'));
        $this->assertTrue($two['Decision']['NeedsChoice']);
        $this->assertStringContainsString('tied for 2nd', $two['Warnings'][0]['message']);
    }

    public function testBestEntriesOfAnArtisanCoverTheVarietyAskedFor(): void
    {
        $ids = $this->seedJudging();
        $this->addEntry($ids, 'a', 'artisan1', 'Garber');
        $this->addEntry($ids, 'b', 'artisan1', 'Garber');
        $this->scoreAll($ids, 'judge1', 'a', 5);
        $this->scoreAll($ids, 'judge1', 'b', 4.5);
        $this->scoreAll($ids, 'judge1', 'artisan1', 4); // Owl
        $this->scoreAll($ids, 'judge1', 'artisan2', 5);
        $rules = ['ranking' => ['mode' => 'top_n_per_participant', 'n' => 2], 'diversity' => ['min_fields' => 2]];
        $this->award('Champion', $rules);
        $won = $this->awards()['Champion']['Suggested'];
        $this->assertSame([9.0], array_column($won, 'Aggregate'));
        $this->assertSame([$ids['entry_a'], $ids['entry_artisan1']], array_column($won[0]['TopEntries'], 'EntryId'));

        $rules['diversity']['min_fields'] = 3;
        $this->refused($this->call('officer', 'SaveAward', ['Name' => 'X', 'AwardType' => 'custom', 'Rules' => $rules]), 'cannot cover 3 different fields');
        $rules = ['ranking' => ['mode' => 'top_n_per_participant', 'n' => 9], 'diversity' => ['min_fields' => 9]];
        $this->refused($this->call('officer', 'SaveAward', ['Name' => 'X', 'AwardType' => 'custom', 'Rules' => $rules]), 'does not have 9');
    }

    /** The search for an artisan's best entries, against trying every combination. */
    public function testBestEntriesMatchesTryingEveryCombination(): void
    {
        mt_srand(7);
        for ($round = 0; $round < 300; $round++) {
            $items = [];
            for ($i = 0, $many = mt_rand(1, 8); $i < $many; $i++) {
                $field = mt_rand(0, 3);
                $category = $field && mt_rand(0, 3) ? $field * 10 + mt_rand(1, 2) : 0;
                $sub = $category && mt_rand(0, 1) ? $category * 10 + mt_rand(1, 2) : 0;
                $items[] = ['EntryId' => $i, 'FieldId' => $field ?: null, 'CategoryId' => $category ?: null, 'TaxonomyId' => $sub ?: $category ?: $field, 'Aggregate' => mt_rand(0, 10) / 2];
            }
            usort($items, fn (array $a, array $b): int => $b['Aggregate'] <=> $a['Aggregate']);
            $n = mt_rand(1, 5);
            $need = ['min_fields' => mt_rand(0, 3), 'min_categories' => mt_rand(0, 3), 'min_subcategories' => mt_rand(0, 2)];
            $fits = function (array $set) use ($need): bool {
                $sub = array_filter($set, fn (array $e): bool => $e['TaxonomyId'] && $e['TaxonomyId'] !== $e['FieldId'] && $e['TaxonomyId'] !== $e['CategoryId']);
                $count = fn (array $rows, string $k): int => count(array_unique(array_filter(array_column($rows, $k))));
                return $count($set, 'FieldId') >= $need['min_fields'] && $count($set, 'CategoryId') >= $need['min_categories'] && $count($sub, 'TaxonomyId') >= $need['min_subcategories'];
            };
            $best = null;
            for ($mask = 1; $mask < 1 << $many; $mask++) {
                $set = array_filter($items, fn (int $i): bool => (bool)($mask >> $i & 1), ARRAY_FILTER_USE_KEY);
                if (count($set) <= $n && $fits($set)) {
                    $best = max($best ?? -1.0, (float)array_sum(array_column($set, 'Aggregate')));
                }
            }
            $got = $this->engine('best_entries', $items, $n, $need);
            $label = json_encode([$n, $need, $items]);
            $this->assertSame($best, $got ? (float)array_sum(array_column($got, 'Aggregate')) : null, $label);
            $this->assertTrue(!$got || (count($got) <= $n && $fits($got)), $label);
        }
    }

    public function testEntriesNeedEnoughJudgesToBeSuggested(): void
    {
        $ids = $this->seedJudging(['MinJudges' => 2]);
        $this->scoreAll($ids, 'judge1', 'artisan1', 5);
        $this->scoreAll($ids, 'judge1', 'artisan2', 4);
        $this->scoreAll($ids, 'judge2', 'artisan2', 4);
        $this->award('Best', ['ranking' => ['mode' => 'single_best']]);
        $best = $this->awards()['Best'];
        $this->assertSame(['e' . $ids['entry_artisan2']], array_column($best['Suggested'], 'Key'));
        $this->assertSame('insufficient_judges', $best['Warnings'][0]['kind']);
        $this->ok($this->confirm('Best', ['e' . $ids['entry_artisan1'] => 1]));
        $this->assertSame(['e' . $ids['entry_artisan1']], array_column($this->awards()['Best']['Winners'], 'Key'), 'an officer may still choose it');
        $this->refused($this->call('officer', 'UpdateCompetition', ['MinJudges' => 0]), 'from 1 to 20');
    }

    public function testScoringSettingsHaveToWork(): void
    {
        $scale = fn (float $min, float $max, float $default, float $step): array => ['ScoringMin' => $min, 'ScoringMax' => $max, 'ScoringDefault' => $default, 'ScoringIncrement' => $step];
        $this->refused($this->call('officer', 'UpdateCompetition', $scale(0, 5, 4, 2)), 'maximum score of 5');
        $this->refused($this->call('officer', 'UpdateCompetition', $scale(0, 6, 3, 2)), 'default score of 3');
        $this->refused($this->call('officer', 'UpdateCompetition', $scale(0, 5, 3, 0.125)), 'two decimals');
        $this->refused($this->call('officer', 'UpdateCompetition', ['ScoringMax' => 'ten']), 'numbers');
        $this->refused($this->call('officer', 'UpdateCompetition', ['AggregationMethod' => 'sum']), 'no longer offered');
        $this->ok($this->call('officer', 'UpdateCompetition', $scale(1, 10, 5.5, 0.1)));
        $this->ok($this->call('officer', 'UpdateCompetition', $scale(0, 5, 3, 0.5)));

        // One set up before these rules can still be saved as it is.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "as_competition SET aggregation_method = 'sum', scoring_increment = 2 WHERE competition_id = {$this->cid}");
        $this->ok($this->call('officer', 'UpdateCompetition', ['Name' => 'Renamed', 'AggregationMethod' => 'sum'] + $scale(0, 5, 3, 2)));
        $this->ok($this->call('officer', 'UpdateCompetition', ['AggregationMethod' => 'median'] + $scale(0, 5, 3, 0.5)));

        $ids = $this->seedJudging();
        $this->scoreAll($ids, 'judge1', 'artisan1', 4);
        $this->refused($this->call('officer', 'UpdateCompetition', ['ScoringMax' => 10]), 'already entered scores');
        $crit = $this->ok($this->call('officer', 'GetCriteria'))[0]['CriterionId'];
        $this->refused($this->call('judge1', 'SaveScore', ['EntryId' => $ids['entry_artisan1'], 'JudgeId' => $ids['judge1'], 'CriterionId' => $crit, 'Score' => '']), 'number');
    }

    // ---- an officer confirms the winners -----------------------------------

    public function testNothingIsPublishedUntilEveryAwardIsConfirmed(): void
    {
        $ids = $this->seedJudging();
        $this->scoreAll($ids, 'judge1', 'artisan1', 5);
        $this->scoreAll($ids, 'judge1', 'artisan2', 4);
        $all = count($this->awards());
        $this->refused($this->call('officer', 'UpdateCompetition', ['Status' => 'closed']), "$all awards left");
        $this->refused($this->call('officer', 'CreateCompetition', ['KingdomId' => $this->kingdomId, 'Status' => 'closed']));
        $this->refused($this->confirm(array_key_first($this->awards()), null, '', 'judge1'));
        $this->refused($this->confirm(array_key_first($this->awards()), null, '', 'member'));

        // A judge sees the same suggestion, and cannot act on it.
        $this->assertSame(['e' . $ids['entry_artisan1']], array_column($this->awards('judge1')['Best in Show']['Suggested'], 'Key'));
        foreach (array_keys($this->awards()) as $name) {
            $this->ok($this->confirm($name));
        }
        $this->refused($this->call('officer', 'UpdateCompetition', ['Status' => 'closed', 'AggregationMethod' => 'median']), 'Save the scoring settings first');
        $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => 'closed']));
        $this->refused($this->confirm('Best in Show', []), 'Reopen judging');
    }

    public function testAnOfficerCanOverruleTheSuggestion(): void
    {
        $ids = $this->seedJudging();
        $this->scoreAll($ids, 'judge1', 'artisan1', 5);
        [$one, $two] = ['e' . $ids['entry_artisan1'], 'e' . $ids['entry_artisan2']]; // the second was never scored
        $this->award('Podium', ['winners' => ['mode' => 'top_n', 'n' => 3]]);
        $this->award('Withheld', []);
        $this->ok($this->confirm('Best in Show', [$two => 1], 'Judges conferred'));
        $this->ok($this->confirm('Podium', [$one => 4, $two => 4]));
        $this->ok($this->confirm('Withheld', []));
        $this->refused($this->confirm('Withheld', ['e99999999' => 1]), 'no longer in the competition');
        $this->refused($this->confirm('Withheld', ['p' . $ids['artisan1'] => 1]), 'no longer in the competition');

        $a = $this->awards();
        $best = $a['Best in Show'];
        $this->assertSame([[$two], [$one], true, 'Judges conferred'], [array_column($best['Winners'], 'Key'), array_column($best['Suggested'], 'Key'), $best['Decision']['Changed'], $best['Decision']['Note']]);
        $this->assertSame([1, 1], array_column($a['Podium']['Winners'], 'Place'));
        $this->assertSame([[], 'confirmed'], [$a['Withheld']['Winners'], $a['Withheld']['Decision']['Status']]);

        // What everyone reads afterwards is the decision, without the working.
        $this->publish();
        $seen = $this->awards('member')['Best in Show'];
        $this->assertSame([$two], array_column($seen['Winners'], 'Key'));
        $this->assertSame([], array_intersect_key($seen, ['Decision' => 1, 'Suggested' => 1, 'Candidates' => 1]) + $seen['Warnings']);
        $this->assertStringNotContainsString('conferred', json_encode($this->ok($this->call('member', 'ComputeResults'))));
        $this->assertStringNotContainsString('OutsideRules', json_encode($this->ok($this->call('member', 'ComputeResults'))));
        $this->assertSame('Judges conferred', $this->awards()['Best in Show']['Decision']['Note']);
        $p = DB_PREFIX;
        $this->assertSame($ids['entry_artisan2'], (int)$this->one("SELECT entry_id FROM {$p}as_winner WHERE award_id = {$best['Award']['AwardId']}"));
        $this->assertSame('1st,1st', $this->one("SELECT GROUP_CONCAT(place_label) FROM {$p}as_winner WHERE award_id = {$a['Podium']['Award']['AwardId']}"));
    }

    public function testAChangedScoreAsksForTheDecisionAgain(): void
    {
        $ids = $this->seedJudging();
        $third = $this->addEntry($ids, 'third', 'artisan1', 'Dragon');
        $this->scoreAll($ids, 'judge1', 'artisan1', 5);
        $this->scoreAll($ids, 'judge1', 'artisan2', 4);
        $this->scoreAll($ids, 'judge1', 'third', 1);
        $old = $this->awards()['Best in Show'];
        $this->ok($this->confirm('Best in Show'));
        $status = fn (): string => $this->awards()['Best in Show']['Decision']['Status'];

        $this->scoreAll($ids, 'judge1', 'third', 2);
        $this->assertSame('confirmed', $status(), 'nothing it rests on has changed');
        $this->scoreAll($ids, 'judge2', 'artisan1', 4);
        $this->assertSame('stale', $status());
        $this->refused($this->call('officer', 'ConfirmAward', ['AwardId' => $old['Award']['AwardId'], 'Winners' => '[]', 'Basis' => $old['Decision']['Basis']]), 'scores have changed');

        // A winner of the officer's own choosing is checked too, and one who withdraws is dropped.
        $this->ok($this->confirm('Best in Show', [$third => 1]));
        $this->assertSame('confirmed', $status());
        $this->ok($this->call('officer', 'SaveEntry', ['EntryId' => $ids['entry_third'], 'ParticipantId' => $ids['artisan1'], 'Title' => 'third', 'Status' => 'withdrawn']));
        $this->assertSame('stale', $status());

        $this->ok($this->confirm('Best in Show'));
        $this->ok($this->call('officer', 'UnconfirmAward', ['AwardId' => $old['Award']['AwardId']]));
        $this->assertSame('open', $status());
    }

    public function testBlindJudgesSeeSuggestionsWithoutNames(): void
    {
        $ids = $this->seedJudging(['AnonymousJudging' => 1]);
        $this->award('Top 2', ['ranking' => ['mode' => 'top_n_per_participant', 'n' => 2]]);
        $this->scoreAll($ids, 'judge1', 'artisan1', 5);
        $this->scoreAll($ids, 'judge1', 'artisan2', 4);
        $seen = $this->awards('judge1');
        $this->assertSame(['Entry #N7', 'Entry #N8'], array_column($seen['Best in Show']['Candidates'], 'Persona'));
        $this->assertStringNotContainsString('Secret', json_encode($seen));
    }

    // ---- divisions -----------------------------------------------------

    /** Give somebody a ladder award: Owl 24, Dragon 25, Smith 22, Garber 26, or a masterhood (Dragon 5). */
    private function hold(string $who, int $awardId, int $rank, string $date = '2020-01-01'): void
    {
        $p = DB_PREFIX;
        $m = $this->people[$who];
        $ka = $this->one("SELECT kingdomaward_id FROM {$p}kingdomaward WHERE award_id = $awardId ORDER BY kingdom_id = {$this->kingdomId} DESC LIMIT 1");
        if (!$ka) {
            $this->pdo->exec("INSERT INTO {$p}kingdomaward SET kingdom_id = {$this->kingdomId}, award_id = $awardId, name = 'AS test award'");
            $ka = $this->pdo->lastInsertId();
        }
        $this->pdo->exec("INSERT INTO {$p}awards (kingdomaward_id, award_id, mundane_id, `rank`, date, given_by_id, park_id, kingdom_id, at_park_id, at_kingdom_id, at_event_id, note, custom_name, by_whom_id, entered_at)
            VALUES ($ka, $awardId, {$m['mundane_id']}, $rank, '$date', 0, {$m['park_id']}, {$m['kingdom_id']}, 0, 0, 0, '', '', 0, NOW())");
    }

    private function division(string $name, array $caps = [], array $more = []): int
    {
        return (int)$this->ok($this->call('officer', 'SaveDivision', $more + ['Name' => $name, 'Caps' => $caps]))['DivisionId'];
    }

    public function testOfficersAndJudgesSetUpDivisions(): void
    {
        $this->refused($this->call('member', 'SaveDivision', ['Name' => 'Novice']));
        $this->refused($this->call('officer', 'SaveDivision', ['Name' => ' ']), 'name');
        foreach ([[25 => 11], [25 => -1], [25 => 1.5], [25 => 'x'], [999 => 3]] as $caps) {
            $this->refused($this->call('officer', 'SaveDivision', ['Name' => 'Novice', 'Caps' => $caps]), 'whole numbers');
        }
        $id = $this->division('Novice', [25 => 5, 24 => '', 26 => 0]);
        $this->assertSame([25 => 5, 26 => 0], $this->ok($this->call('member', 'GetDivisions'))[0]['Caps'], 'a blank ladder has no limit, 0 is a limit');
        $this->refused($this->call('officer', 'SaveDivision', ['Name' => 'novice']), 'already');

        $this->ok($this->call('officer', 'SaveJudge', ['MundaneId' => $this->people['judge1']['mundane_id'], 'Persona' => 'J']));
        $made = $this->ok($this->call('judge1', 'SaveDivision', ['Name' => 'Dragonmaster', 'Caps' => '{}', 'AddAward' => 1]));
        $this->assertSame('', $made['Award'], 'awards stay with the officers');
        $this->ok($this->call('judge1', 'SaveDivision', ['DivisionId' => $id, 'Name' => 'Novice', 'Caps' => [25 => 4]]));
        $this->ok($this->call('judge1', 'DeleteDivision', ['DivisionId' => $made['DivisionId']]));
        $this->assertSame([[$id, [25 => 4]]], array_map(fn ($d) => [$d['DivisionId'], $d['Caps']], $this->ok($this->call('judge1', 'GetDivisions'))));

        // Nobody draws the line they are measured against, or moves it once the results are out.
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "as_participant (competition_id, mundane_id, persona) VALUES ({$this->cid}, {$this->people['judge1']['mundane_id']}, 'J')");
        $pid = (int)$this->pdo->lastInsertId();
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "as_entry (competition_id, participant_id, title, status) VALUES ({$this->cid}, $pid, 'Mine', 'registered')");
        $this->refused($this->call('judge1', 'SaveDivision', ['Name' => 'Mine']));
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "as_competition SET status = 'closed' WHERE competition_id = {$this->cid}");
        $this->refused($this->call('officer', 'SaveDivision', ['Name' => 'Late']), 'Reopen');
        $this->refused($this->call('officer', 'DeleteDivision', ['DivisionId' => $id]), 'Reopen');
    }

    public function testAnEntrantPicksADivisionTheyQualifyFor(): void
    {
        $this->hold('member', 25, 6);
        $this->hold('member', 24, 2);
        $this->ok($this->enter('member')); // no divisions, nothing to pick
        $novice = $this->division('Novice', [24 => 5, 25 => 5]);
        $this->assertStringContainsString('every division', $this->section('member')['WhyNot'], 'nowhere to enter');
        $open = $this->division('Open');

        $offered = array_column($this->section('member')['Divisions'], 'Over', 'Name');
        $this->assertSame(['Novice' => 'Dragon 6, limit 5', 'Open' => ''], $offered);
        $this->assertSame('', $this->section('artisan1')['Divisions'][0]['Over'], 'nothing held is under every limit');
        $this->refused($this->enter('member'), 'Pick a division');
        $this->refused($this->enter('member', ['DivisionId' => $novice]), 'Dragon 6, limit 5');
        $this->refused($this->enter('member', ['DivisionId' => 99999999]), 'Pick a division');
        $id = (int)$this->ok($this->enter('member', ['DivisionId' => $open]));

        // An officer may place them anyway, and then they can still edit the entry.
        $pid = (int)$this->one('SELECT participant_id FROM ' . DB_PREFIX . "as_entry WHERE entry_id = $id");
        $this->ok($this->call('officer', 'SaveEntry', ['EntryId' => $id, 'ParticipantId' => $pid, 'Title' => 'My piece', 'TaxonomyId' => $this->field('Owl'), 'DivisionId' => $novice]));
        $this->ok($this->enter('member', ['EntryId' => $id, 'Title' => 'Renamed', 'DivisionId' => $novice]));
        $mine = array_column($this->section('member')['Entries'], 'DivisionName', 'EntryId');
        $this->assertSame('Novice', $mine[$id]);
        $this->ok($this->call('officer', 'SaveEntry', ['EntryId' => $id, 'ParticipantId' => $pid, 'Title' => 'My piece', 'TaxonomyId' => $this->field('Owl')]));
        $this->assertSame($novice, (int)$this->one('SELECT division_id FROM ' . DB_PREFIX . "as_entry WHERE entry_id = $id"), 'not mentioned, not changed');
        $this->ok($this->call('officer', 'SaveEntry', ['EntryId' => $id, 'ParticipantId' => $pid, 'Title' => 'My piece', 'TaxonomyId' => $this->field('Owl'), 'DivisionId' => '']));
        $this->assertNull($this->one('SELECT division_id FROM ' . DB_PREFIX . "as_entry WHERE entry_id = $id"));
    }

    public function testMastersArePastEveryLimitAndOrdersGivenAtTheEventDoNotCount(): void
    {
        $this->ok($this->call('officer', 'UpdateCompetition', ['CompetitionDate' => date('Y-m-d', strtotime('+5 days'))]));
        $this->division('Novice', [25 => 10]);
        $this->hold('artisan1', 5, 0);
        $this->assertSame('Master Dragon, limit 10', $this->section('artisan1')['Divisions'][0]['Over']);

        $this->division('Low', [25 => 5]);
        $this->hold('member', 25, 5);
        $this->hold('member', 25, 6, date('Y-m-d', strtotime('+5 days')));
        $this->assertSame('', $this->section('member')['Divisions'][1]['Over'], 'the sixth came on the day');
        $this->ok($this->call('officer', 'UpdateCompetition', ['CompetitionDate' => date('Y-m-d', strtotime('+6 days'))]));
        $this->nextRequest();
        $this->assertSame('Dragon 6, limit 5', $this->section('member')['Divisions'][1]['Over']);
    }

    public function testALadderLimitSuggestsTheBestNoviceInASingleDivision(): void
    {
        $this->hold('artisan1', 25, 7); // the best entry, an Owl, by somebody well up the Dragon ladder
        $this->award('Newcomer', ['eligibility' => [['kind' => 'ladder_caps', 'caps' => [24 => 5, 25 => 5, 26 => 5]]]]);
        $this->refused($this->call('officer', 'SaveAward', ['Name' => 'X', 'AwardType' => 'custom', 'Rules' => ['eligibility' => [['kind' => 'ladder_caps', 'caps' => []]]]]), 'at least one ladder');
        $ids = $this->seedJudging();
        $this->scoreAll($ids, 'judge1', 'artisan1', 5);
        $this->scoreAll($ids, 'judge1', 'artisan2', 3);
        $this->assertSame($ids['entry_artisan1'], $this->awards()['Best in Show']['Suggested'][0]['EntryId']);
        foreach (['Newcomer', 'Best Novice Entry'] as $award) {
            $a = $this->awards()[$award];
            $this->assertSame([$ids['entry_artisan2']], array_column($a['Candidates'], 'EntryId'), $award);
            $this->assertSame([], $a['Warnings']);
        }
        // Without an ORK account there is nothing to check, and the officer is told, not the judge.
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "as_participant SET mundane_id = NULL WHERE participant_id = {$ids['artisan2']}");
        $this->nextRequest();
        $this->assertSame(['unknown_ladder'], array_column($this->awards()['Newcomer']['Warnings'], 'kind'));
        $this->nextRequest();
        $judge = $this->awards('judge1')['Newcomer'];
        $this->assertSame([], $judge['Warnings']);
        $this->assertArrayNotHasKey('LadderCounts', $judge['Suggested'][0]);
    }

    public function testAnAwardForADivisionLooksOnlyInsideIt(): void
    {
        $novice = $this->division('Novice', [25 => 5], ['AddAward' => 1]);
        $this->assertSame(1, (int)$this->one('SELECT COUNT(*) FROM ' . DB_PREFIX . "as_award WHERE competition_id = {$this->cid} AND name LIKE 'Best Novice%'"), 'the starting award is taken over, not doubled');
        $open   = $this->division('Open');
        $this->refused($this->call('officer', 'SaveAward', ['Name' => 'X', 'AwardType' => 'custom', 'Rules' => ['eligibility' => [['kind' => 'division', 'division_id' => 99999999]]]]), 'which division');
        $this->hold('artisan2', 25, 7);
        $ids = $this->seedJudging();
        $place = function (string $who, int $division) use ($ids): void {
            $this->ok($this->call('officer', 'SaveEntry', ['EntryId' => $ids["entry_$who"], 'ParticipantId' => $ids[$who], 'Title' => "Piece $who", 'TaxonomyId' => $this->field('Owl'), 'DivisionId' => $division]));
        };
        $place('artisan1', $open);
        $this->scoreAll($ids, 'judge1', 'artisan1', 5);
        $this->scoreAll($ids, 'judge1', 'artisan2', 3);
        $this->assertSame([], $this->awards()['Best Novice Entry']['Suggested'], 'an entry in no division is in none');
        $checks = json_encode($this->ok($this->call('officer', 'ComputeResults'))['Checks'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('in no division', $checks);

        $place('artisan2', $novice);
        $bundle = $this->ok($this->call('officer', 'ComputeResults'));
        $this->assertStringContainsString('Dragon 7, limit 5', json_encode($bundle['Checks'], JSON_UNESCAPED_UNICODE));
        $a = $this->awards()['Best Novice Entry'];
        $this->assertSame([[$ids['entry_artisan2']], ['past_division']], [array_column($a['Suggested'], 'EntryId'), array_column($a['Warnings'], 'kind')]);
        $rows = array_column($bundle['Entries'], null, 'EntryId');
        $this->assertSame([2, 1, 'Novice'], [$rows[$ids['entry_artisan2']]['Rank'], $rows[$ids['entry_artisan2']]['DivisionRank'], $rows[$ids['entry_artisan2']]['DivisionName']]);
        $judge = array_column($this->ok($this->call('judge1', 'ComputeResults'))['Entries'], null, 'EntryId');
        $this->assertArrayNotHasKey('DivisionOver', $judge[$ids['entry_artisan2']], 'would say who it is under blind judging');

        $this->refused($this->call('officer', 'DeleteDivision', ['DivisionId' => $novice]), 'Best Novice Entry');
        $this->ok($this->call('officer', 'DeleteDivision', ['DivisionId' => $open]));
        $this->assertNull($this->one('SELECT division_id FROM ' . DB_PREFIX . "as_entry WHERE entry_id = {$ids['entry_artisan1']}"));
    }

    public function testAnAwardPresetBringsItsDivisionsAlong(): void
    {
        $this->division('Master', [], ['AddAward' => 1]);
        $this->division('Novice', [25 => 5]);
        $preset = (int)$this->ok($this->call('officer', 'SaveAwardPreset', ['KingdomId' => $this->kingdomId, 'Name' => 'AS test preset']))['PresetId'];
        $this->cid = $this->newCompetition();
        foreach ([1, 2] as $round) {
            $this->assertSame([], $this->ok($this->call('officer', 'LoadAwardPreset', ['PresetId' => $preset]))['Unmatched']);
            $divisions = array_column($this->ok($this->call('officer', 'GetDivisions')), 'DivisionId', 'Name');
            $this->assertSame(['Master'], array_keys($divisions), "round $round: only the division an award needs, once");
            $awards = array_column($this->ok($this->call('officer', 'GetAwards')), null, 'Name');
            $this->assertStringContainsString('"division_id":' . $divisions['Master'], str_replace(' ', '', json_encode($awards['Best Master Entry']['Rules'])));
            $this->assertArrayHasKey('Best Novice Entry', $awards);
        }
    }

    // ---- saves and deletes that are refused -----------------------------

    public function testWhatAnAwardNeedsCannotBeDeleted(): void
    {
        $brewing = (int)$this->ok($this->call('officer', 'SaveTaxonomy', ['Name' => 'Brewing']));
        $mead    = (int)$this->ok($this->call('officer', 'SaveTaxonomy', ['Name' => 'Mead', 'ParentId' => $brewing]));
        $award   = fn (array $rules): int => (int)$this->ok($this->call('officer', 'SaveAward', ['Name' => 'Needs it', 'AwardType' => 'custom', 'Rules' => $rules]));
        $id = $award(['eligibility' => [['kind' => 'category', 'category_taxonomy_id' => $mead]]]);
        $this->refused($this->call('officer', 'DeleteTaxonomy', ['TaxonomyId' => $mead]), 'Needs it');
        $this->refused($this->call('officer', 'DeleteTaxonomy', ['TaxonomyId' => $brewing]), 'something inside it');
        $preset = (int)$this->ok($this->call('officer', 'SaveTaxonomyPreset', ['KingdomId' => $this->kingdomId, 'Name' => 'AS test tax']));
        $this->refused($this->call('officer', 'PreviewLoadPreset', ['PresetId' => $preset, 'Type' => 'taxonomy']), 'Needs it');
        $this->refused($this->call('officer', 'LoadTaxonomyPreset', ['PresetId' => $preset]), 'Needs it');
        $this->assertSame($mead, $this->field('Mead'));
        $this->ok($this->call('officer', 'DeleteAward', ['AwardId' => $id]));
        $this->ok($this->call('officer', 'DeleteTaxonomy', ['TaxonomyId' => $brewing]));

        $crit = $this->criterionIds();
        $this->refused($this->call('officer', 'DeleteCriterion', ['CriterionId' => $crit['Documentation']]), 'Best Documentation');
        foreach ([
            ['eligibility' => [['kind' => 'min_criterion', 'criterion_id' => $crit['Complexity'], 'threshold' => 3]]],
            ['tiebreakers' => [['kind' => 'higher_in_criterion', 'criterion_id' => $crit['Complexity']]]],
            ['ranking' => ['mode' => 'criterion_only', 'criterion_id' => $crit['Complexity']]],
            ['ranking' => ['mode' => 'weighted', 'weights' => [$crit['Complexity'] => 2, $crit['Craftsmanship'] => 0]]],
        ] as $rules) {
            $id = $award($rules);
            $this->refused($this->call('officer', 'DeleteCriterion', ['CriterionId' => $crit['Complexity']]), 'Needs it');
            $this->ok($this->call('officer', 'DeleteAward', ['AwardId' => $id]));
        }
        $award(['ranking' => ['mode' => 'weighted', 'weights' => [$crit['Complexity'] => 2, $crit['Craftsmanship'] => 1]]]);
        $this->ok($this->call('officer', 'DeleteCriterion', ['CriterionId' => $crit['Complexity']]));
    }

    public function testARuleWithoutItsNumberIsRefused(): void
    {
        $crit = $this->ok($this->call('officer', 'GetCriteria'))[0]['CriterionId'];
        foreach ([['kind' => 'min_judges'], ['kind' => 'min_judges', 'value' => ''], ['kind' => 'min_criterion', 'criterion_id' => $crit], ['kind' => 'max_ladder_count', 'threshold' => '']] as $rule) {
            $this->refused($this->call('officer', 'SaveAward', ['Name' => 'X', 'AwardType' => 'custom', 'Rules' => ['eligibility' => [$rule]]]), 'Enter');
        }
    }

    // ---- what stays hidden or unchanged ---------------------------------

    public function testACompetingJudgeCannotPreviewTheStandings(): void
    {
        $ids = $this->seedJudging();
        $this->scoreAll($ids, 'judge1', 'artisan1', 4);
        $ask = ['Rules' => ['ranking' => ['mode' => 'single_best']]];
        $this->ok($this->call('judge2', 'PreviewAward', $ask));
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "as_participant SET mundane_id = {$this->people['judge2']['mundane_id']} WHERE participant_id = {$ids['artisan2']}");
        $this->refused($this->call('judge2', 'PreviewAward', $ask), 'once it closes');
        $this->ok($this->call('officer', 'PreviewAward', $ask));
    }

    public function testHiddenNamesAreNotGivenAwayByTheirOrder(): void
    {
        $ids = $this->seedJudging(['AnonymousJudging' => 1]);
        foreach (['artisan1' => 'Zed', 'artisan2' => 'Abe'] as $who => $name) {
            $this->pdo->exec('UPDATE ' . DB_PREFIX . "as_participant SET persona = '$name' WHERE participant_id = {$ids[$who]}");
        }
        $order = [$ids['artisan1'], $ids['artisan2']];
        $this->assertSame($order, array_column($this->ok($this->call('judge1', 'GetParticipants')), 'ParticipantId'));
        $this->assertSame($order, array_column($this->ok($this->call('judge1', 'ComputeResults'))['Participants'], 'ParticipantId'));
        $this->assertSame(array_reverse($order), array_column($this->ok($this->call('officer', 'GetParticipants')), 'ParticipantId'), 'officers still get them by name');

        $this->pdo->exec('UPDATE ' . DB_PREFIX . "as_judge SET persona = 'Aaa', field_taxonomy_ids = '[" . $this->field('Smith') . "]' WHERE judge_id = {$ids['judge1']}");
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "as_judge SET persona = 'Zzz', field_taxonomy_ids = '[" . $this->field('Dragon') . "]' WHERE judge_id = {$ids['judge2']}");
        $this->ok($this->call('officer', 'UpdateCompetition', ['Status' => 'open']));
        foreach ($this->ok($this->call('judge1', 'GetJudges')) as $n => $j) {
            $this->assertSame($n ? ['Judge (name hidden)', null, 'Dragon'] : ['Aaa', $ids['judge1'], 'Smith'], [$j['Persona'], $j['JudgeId'], $j['FieldName']]);
        }
    }

    public function testNamesTooLongForTheirColumnAreRefused(): void
    {
        $long = str_repeat('é', 121);
        foreach (['SaveTaxonomy' => 'Name', 'SaveCriterion' => 'Name', 'SaveParticipant' => 'Persona', 'SaveJudge' => 'Persona', 'SaveAward' => 'Name'] as $method => $key) {
            $this->refused($this->call('officer', $method, [$key => $long]), 'too long');
        }
        $this->refused($this->call('officer', 'UpdateCompetition', ['Name' => str_repeat('x', 256)]), 'too long');
        $this->ok($this->call('officer', 'SaveCriterion', ['Name' => str_repeat('é', 120)]));
    }

    public function testTheExportedScoresStayAsPublished(): void
    {
        $ids = $this->seedJudging();
        $this->scoreAll($ids, 'judge1', 'artisan1', 4, 'Lovely');
        $before = $this->ok($this->call('officer', 'GetResultScores'));
        $this->assertSame([4.0, 'Lovely'], [$before[0]['Score'], $before[0]['Feedback']]);
        $this->publish();
        $this->ok($this->call('officer', 'SaveScore', ['EntryId' => $ids['entry_artisan1'], 'JudgeId' => $ids['judge1'], 'CriterionId' => $before[0]['CriterionId'], 'Score' => 1, 'Feedback' => 'Changed', 'Override' => 1]));
        $this->nextRequest();
        $this->assertEquals($before, $this->ok($this->call('officer', 'GetResultScores')));
        $this->refused($this->call('judge1', 'GetResultScores'));
    }
}
