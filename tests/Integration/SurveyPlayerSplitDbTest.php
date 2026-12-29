<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Survey results split by award, knighthood and kingdom, read through SurveyReport against the database. */
final class SurveyPlayerSplitDbTest extends TestCase
{
    use SurveyOrgFixture;

    /** @var list<int> */
    private array $kaIds = [];

    /** @var list<int> catalogue awards this test had to add (the synthetic sandbox has none) */
    private array $awardIds = [];

    protected function setUp(): void
    {
        $this->setUpFixture();
        foreach ([[17, 'Knight of the Flame', 0, 'Knight'], [21, 'Order of the Rose', 1, 'None']] as [$id, $name, $ladder, $peerage]) {
            $st = $this->pdo->prepare('INSERT IGNORE INTO ' . DB_PREFIX . 'award (award_id, name, is_ladder, title_class, peerage) VALUES (?, ?, ?, 0, ?)');
            $st->execute([$id, $name, $ladder, $peerage]);
            if ($st->rowCount() > 0) {
                $this->awardIds[] = $id;
            }
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            foreach ($this->fx['mundane'] as $id) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'awards WHERE mundane_id = ' . (int) $id);
            }
            foreach ($this->kaIds as $id) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'kingdomaward WHERE kingdomaward_id = ' . $id);
            }
            foreach ($this->awardIds as $id) {
                $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'award WHERE award_id = ' . $id);
            }
            $this->tearDownFixture();
        }
    }

    private function award(int $uid, int $awardId, array $set = []): void
    {
        $row = $set + ['mundane_id' => $uid, 'award_id' => $awardId, 'kingdomaward_id' => 0, 'rank' => 0, 'date' => '2020-01-01',
            'given_by_id' => 0, 'note' => '', 'at_park_id' => 0, 'at_kingdom_id' => 0, 'at_event_id' => 0, 'custom_name' => '',
            'by_whom_id' => 0, 'entered_at' => '2020-01-01 00:00:00', 'revoked' => 0, 'revocation' => '', 'revoked_by_id' => 0];
        $cols = '`' . implode('`,`', array_keys($row)) . '`';
        $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "awards ($cols) VALUES (" . rtrim(str_repeat('?,', count($row)), ',') . ')')
            ->execute(array_values($row));
    }

    /** @return array{0:int,1:list<int>} survey id, the players who answered */
    private function answeredSurvey(int $kingdomId, int $parkId, int $players): array
    {
        $officer = $this->player('officer', $parkId, $kingdomId);
        $this->officer($officer, AUTH_KINGDOM, $kingdomId);
        $sid = $this->openSurvey($officer, 'kingdom', $kingdomId);
        $p = DB_PREFIX;
        $qid = (int) $this->scalar("SELECT question_id FROM {$p}survey_question WHERE survey_id = {$sid}");
        $oid = (int) $this->scalar("SELECT option_id FROM {$p}survey_option WHERE question_id = {$qid} ORDER BY sort_order LIMIT 1");
        $uids = [];
        for ($i = 0; $i < $players; $i++) {
            $uids[] = $uid = $this->player('r' . $i, $parkId, $kingdomId);
            $r = (new SurveyResponse())->submit($sid, $uid, [$qid => $oid], 'full', 30, false, true);
            $this->assertSame(0, $r['Status'], (string) ($r['Error'] ?? ''));
        }
        return [$sid, $uids];
    }

    /** @return array<string,?int> group label => n */
    private function split(int $sid, array $split): array
    {
        $agg = (new SurveyReport())->aggregate($sid, ['player_split' => $split]);
        return array_column($agg['questions'][0]['crosstab']['groups'] ?? [], 'n', 'label');
    }

    public function testAwardSplitsReadWhatWasHeldOnTheDayTheyAnswered(): void
    {
        $kid = $this->kingdom('split');
        $pid = $this->park($kid, 'split');
        [$sid, $u] = $this->answeredSurvey($kid, $pid, 10);

        foreach (array_slice($u, 0, 5) as $i => $uid) {
            // Two of these reach rank 5 by the number of awards alone (no rank recorded).
            for ($n = 0; $n < ($i < 2 ? 5 : 1); $n++) {
                $this->award($uid, 21, ['rank' => $i < 2 ? 0 : 5, 'date' => $n ? '2020-01-0' . $n : '0000-00-00']);
            }
            $this->award($uid, 17);
        }
        // None of these may count: revoked, stripped, given after the survey.
        $this->award($u[5], 21, ['rank' => 9, 'revoked' => 1]);
        $this->award($u[6], 21, ['rank' => 9, 'stripped_from' => $u[6]]);
        $this->award($u[7], 21, ['rank' => 9, 'date' => date('Y-m-d', strtotime('+2 days'))]);

        $rose = ['by' => 'award', 'award' => 'a21', 'cuts' => [4, 8]];
        $this->assertSame(['0–3' => 5, '4–7' => 5, '8 or more' => 0], $this->split($sid, $rose));
        $this->assertSame(['0–3' => 5, '4–7' => 0, '8 or more' => 0, 'Knights' => 5], $this->split($sid, $rose + ['knights' => 'any']));
        $this->assertSame(['Knights' => 5, 'No knighthood' => 5], $this->split($sid, ['by' => 'knighthood']));
        $this->assertSame(5, $this->split($sid, ['by' => 'knighthood', 'knights' => 'each'])['Knight of the Flame']);
        $this->assertSame(['Has it' => 5, 'Does not have it' => 5], $this->split($sid, ['by' => 'award', 'award' => 'a17', 'knights' => 'any']));
        $this->assertCount(1, $this->split($sid, ['by' => 'kingdom']));
        $this->assertSame(10, array_sum($this->split($sid, ['by' => 'tenure'])));
    }

    public function testKingdomOnlyAwardsAreOfferedToTheirOwnKingdom(): void
    {
        $kid = $this->kingdom('own');
        $other = $this->kingdom('other');
        $pid = $this->park($kid, 'own');
        foreach ([$kid, $other] as $i => $k) {
            // Explicit ids: a low auto-increment one can match a real kingdom-only ladder's id.
            $this->kaIds[] = $id = 900001 + $i;
            $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "kingdomaward (kingdomaward_id, kingdom_id, award_id, name) VALUES ({$id}, {$k}, 0, 'T11 Local Honor')");
        }
        $keys = array_column((new SurveyPlayerSplit())->awardChoices('park', $pid), 'key');
        $this->assertContains('k' . $this->kaIds[0], $keys);
        $this->assertNotContains('k' . $this->kaIds[1], $keys);

        [$sid, $u] = $this->answeredSurvey($kid, $pid, 10);
        foreach (array_slice($u, 0, 5) as $uid) {
            $this->award($uid, 0, ['kingdomaward_id' => $this->kaIds[0]]);
        }
        $this->assertSame(['Has it' => 5, 'Does not have it' => 5], $this->split($sid, ['by' => 'award', 'award' => 'k' . $this->kaIds[0]]));
        $this->assertSame([], $this->split($sid, ['by' => 'award', 'award' => 'k' . $this->kaIds[1]]));
    }

    public function testExplorerNestsTwoSplits(): void
    {
        $kid = $this->kingdom('xt');
        $pid = $this->park($kid, 'xt');
        [$sid, $u] = $this->answeredSurvey($kid, $pid, 20);
        foreach (array_slice($u, 0, 10) as $i => $uid) {
            $this->award($uid, 21, ['rank' => 5]);
            if ($i < 5) {
                $this->award($uid, 17);
            }
        }
        $p = DB_PREFIX;
        $qid = (int) $this->scalar("SELECT question_id FROM {$p}survey_question WHERE survey_id = {$sid}");
        $rose = ['by' => 'award', 'award' => 'a21', 'cuts' => [4]];
        $spec = ['question_id' => $qid, 'splits' => [$rose, ['by' => 'knighthood']]];
        $t = (new SurveyReport())->crosstab($sid, $spec);
        $this->assertArrayNotHasKey('error', $t);
        $this->assertSame(20, $t['responses']);
        $this->assertSame(['0–3', '4 or more'], array_column($t['groups'], 'label'));
        $this->assertSame(['Everyone', 'All', 'Knights', 'No knighthood', 'All', 'Knights', 'No knighthood'], array_column($t['columns'], 'label'));
        $this->assertSame([20, 10, 0, 10, 10, 5, 5], array_column($t['columns'], 'n'));
        $this->assertStringContainsString('"4 or more / Knights (count)"', (new SurveyReport())->crosstabCsv($sid, $spec));

        $bad = (new SurveyReport())->crosstab($sid, ['question_id' => $qid, 'splits' => [['by' => 'award', 'award' => 'a999999']]]);
        $this->assertArrayHasKey('error', $bad);
        $few = (new SurveyReport())->crosstab($sid, ['question_id' => $qid, 'filters' => ['consent' => 'partial']]);
        $this->assertArrayHasKey('error', $few, 'too few responses under a filter');
    }

    public function testGroupSetsBelongToOnePlayer(): void
    {
        $kid = $this->kingdom('sets');
        $pid = $this->park($kid, 'sets');
        [$me, $other] = [$this->player('me', $pid, $kid), $this->player('other', $pid, $kid)];
        $x = new SurveyCrosstab();
        $tenure = [['by' => 'tenure']];
        $this->assertNotSame('', $x->saveSet($me, '  ', $tenure));
        $this->assertNotSame('', $x->saveSet($me, 'Q', [['by' => 'question', 'question_id' => 1]]), 'question splits do not travel');
        $this->assertSame('', $x->saveSet($me, "Bob's \\ set", $tenure));
        $this->assertSame('', $x->saveSet($me, "Bob's \\ set", [['by' => 'kingdom'], ['by' => 'tenure']]), 'same name replaces');
        $mine = $x->sets($me);
        $this->assertSame(["Bob's \\ set"], array_column($mine, 'name'));
        $this->assertCount(2, $mine[0]['splits']);

        $x->deleteSet($other, $mine[0]['id']);
        $this->assertCount(1, $x->sets($me), 'not theirs to delete');
        (new SurveyResponse())->mergePlayer($me, $other);
        $this->assertSame([], $x->sets($me));
        $moved = $x->sets($other);
        $this->assertCount(1, $moved);
        $x->deleteSet($other, $moved[0]['id']);
        $this->assertSame([], $x->sets($other));
    }

    public function testMergeMovesLinkedResponsesToTheSurvivor(): void
    {
        $kid = $this->kingdom('merge');
        $pid = $this->park($kid, 'merge');
        [$sid, $u] = $this->answeredSurvey($kid, $pid, 2);
        $to = $this->player('survivor', $pid, $kid);
        (new SurveyResponse())->mergePlayer($u[0], $to);
        (new SurveyResponse())->mergePlayer($u[1], $to);
        $p = DB_PREFIX;
        $this->assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM {$p}survey_response WHERE survey_id = {$sid} AND mundane_id = {$to}"));
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM {$p}survey_participation WHERE survey_id = {$sid}"));
    }
}
