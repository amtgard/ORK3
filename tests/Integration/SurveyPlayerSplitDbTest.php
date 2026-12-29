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
        // Stored under "Custom Award": offered when it has a name of its own.
        foreach (['T11 Sharpshooter', 'Custom Award'] as $i => $name) {
            $this->kaIds[] = $id = 900003 + $i;
            $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "kingdomaward (kingdomaward_id, kingdom_id, award_id, name) VALUES ({$id}, {$kid}, 94, '{$name}')");
        }
        $keys = array_column((new SurveyPlayerSplit())->awardChoices('park', $pid), 'key');
        $this->assertContains('k' . $this->kaIds[0], $keys);
        $this->assertNotContains('k' . $this->kaIds[1], $keys);
        $this->assertContains('k' . $this->kaIds[2], $keys);
        $this->assertNotContains('k' . $this->kaIds[3], $keys);
        $this->assertContains('a17', $keys);

        $orkWide = array_column((new SurveyPlayerSplit())->awardChoices('ork', 0), 'key');
        $this->assertContains('a21', $orkWide);
        $this->assertSame([], preg_grep('/^k/', $orkWide), 'an ORK-wide survey offers only the shared ladders');
        $this->assertNotContains('a17', $orkWide);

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

    public function testAFailedMergeChangesNothing(): void
    {
        global $DB;
        $kid = $this->kingdom('mfail');
        $pid = $this->park($kid, 'mfail');
        [$sid, $u] = $this->answeredSurvey($kid, $pid, 1);
        $to = $this->player('survivor', $pid, $kid);
        $p = DB_PREFIX;
        (new SurveyCrosstab())->saveSet($u[0], 'Mine', [['by' => 'tenure']]);
        // Another connection holds the saved set, so a late step of the merge times out.
        $wait = (int) $this->scalar('SELECT @@innodb_lock_wait_timeout');
        $DB->Execute('SET SESSION innodb_lock_wait_timeout = 1');
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec("UPDATE {$p}survey_group_set SET name = 'Locked' WHERE mundane_id = {$u[0]}");
            $this->assertFalse((new SurveyResponse())->mergePlayer($u[0], $to));
        } finally {
            $this->pdo->rollBack();
            $DB->Execute('SET SESSION innodb_lock_wait_timeout = ' . $wait);
        }
        foreach (['survey_response', 'survey_participation', 'survey_group_set'] as $t) {
            $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM {$p}{$t} WHERE mundane_id = {$u[0]}"), $t);
            $this->assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM {$p}{$t} WHERE mundane_id = {$to}"), $t);
        }
        $this->pdo->exec("DELETE FROM {$p}survey_group_set WHERE mundane_id = {$u[0]}");
    }

    public function testAMergeStoppedAtTheMemoriesKeepsTheSurveyData(): void
    {
        global $DB;
        $kid = $this->kingdom('mlegend');
        $pid = $this->park($kid, 'mlegend');
        [$sid, $u] = $this->answeredSurvey($kid, $pid, 1);
        $to = $this->player('survivor', $pid, $kid);
        $admin = $this->player('merger', $pid, $kid);
        $this->officer($admin, AUTH_KINGDOM, $kid);
        $p = DB_PREFIX;
        $token = bin2hex(random_bytes(16));
        $this->pdo->exec("INSERT INTO {$p}session (mundane_id, token, expires, created, last_seen) VALUES ({$admin}, '{$token}', DATE_ADD(NOW(), INTERVAL 1 DAY), NOW(), NOW())");
        $this->pdo->exec("INSERT INTO {$p}legend_memory (mundane_id, author_id, body, created) VALUES ({$to}, {$u[0]}, 'T11', NOW())");
        $wait = (int) $this->scalar('SELECT @@innodb_lock_wait_timeout');
        $DB->Execute('SET SESSION innodb_lock_wait_timeout = 1');
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec("UPDATE {$p}legend_memory SET body = 'locked' WHERE author_id = {$u[0]}");
            $r = (new Player())->MergePlayer(['Token' => $token, 'FromMundaneId' => $u[0], 'ToMundaneId' => $to]);
        } finally {
            $this->pdo->rollBack();
            $DB->Execute('SET SESSION innodb_lock_wait_timeout = ' . $wait);
        }
        try {
            $this->assertStringContainsString('memories could not be moved', json_encode($r));
            $this->assertFalse($DB->InTrans());
            foreach (['mundane', 'survey_response', 'survey_participation'] as $t) {
                $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM {$p}{$t} WHERE mundane_id = {$u[0]}"), $t);
            }
            $r = (new Player())->MergePlayer(['Token' => $token, 'FromMundaneId' => $u[0], 'ToMundaneId' => $to]);
            $this->assertSame(0, $r['Status'], 'and it works once the database is free: ' . json_encode($r));
            $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM {$p}survey_response WHERE survey_id = {$sid} AND mundane_id = {$to}"));
        } finally {
            $this->pdo->exec("DELETE FROM {$p}legend_memory WHERE mundane_id = {$to}");
            $this->pdo->exec("DELETE FROM {$p}session WHERE mundane_id = {$admin}");
        }
    }

    /** @return array<string,array{0:int,1:float,2:float,3:float}> repeatable, allowance, already held, total after */
    public static function mergedCredits(): array
    {
        return [
            'survivor holds nothing'      => [0, 1.0, 0.0, 1.0],
            'survivor holds it all'       => [0, 1.0, 1.0, 1.0],
            'survivor holds part'         => [0, 1.0, 0.5, 1.0],
            'larger allowance has room'   => [0, 2.0, 1.0, 2.0],
            'repeatable: both count'      => [1, 1.0, 1.0, 2.0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mergedCredits')]
    public function testMergeKeepsEveryCreditTheCategoryAllows(int $repeatable, float $allowance, float $held, float $after): void
    {
        $kid = $this->kingdom('mcredit');
        $pid = $this->park($kid, 'mcredit');
        [$sid, $u] = $this->answeredSurvey($kid, $pid, 1);
        $to = $this->player('survivor', $pid, $kid);
        $p = DB_PREFIX;
        $this->pdo->exec("INSERT INTO {$p}bonus_credit_category (scope_type, scope_id, name, description, default_credits, repeatable, created_by, created_at)
                          VALUES ('kingdom', {$kid}, 'T11 merge', '', {$allowance}, {$repeatable}, 0, NOW())");
        $cat = (int) $this->pdo->lastInsertId();
        $credit = function (int $uid, float $c) use ($p, $cat): int {
            $this->pdo->exec("INSERT INTO {$p}bonus_credit (mundane_id, class_id, credits, credit_date, category_id, granted_by, granted_at)
                              VALUES ({$uid}, 1, {$c}, '2026-01-01', {$cat}, 0, NOW())");
            return (int) $this->pdo->lastInsertId();
        };
        try {
            $earned = $credit($u[0], 1.0);
            if ($held > 0) {
                $credit($to, $held);
            }
            $this->pdo->exec("INSERT INTO {$p}survey_credit_grant VALUES ({$sid}, {$u[0]}, 0, {$earned})");
            $this->assertTrue((new SurveyResponse())->mergePlayer($u[0], $to));
            $this->assertEqualsWithDelta($after, (float) $this->scalar("SELECT SUM(credits) FROM {$p}bonus_credit WHERE category_id = {$cat} AND mundane_id = {$to}"), 0.001);
            $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM {$p}survey_credit_grant g JOIN {$p}bonus_credit b USING (bonus_credit_id)
                                                      WHERE g.survey_id = {$sid} AND g.mundane_id = {$to} AND b.mundane_id = {$to}"));
        } finally {
            $this->pdo->exec("DELETE FROM {$p}bonus_credit WHERE category_id = {$cat}");
            $this->pdo->exec("DELETE FROM {$p}bonus_credit_category WHERE category_id = {$cat}");
            $this->pdo->exec("DELETE FROM {$p}survey_credit_grant WHERE survey_id = {$sid}");
        }
    }

    public function testMergeMovesLinkedResponsesToTheSurvivor(): void
    {
        $kid = $this->kingdom('merge');
        $pid = $this->park($kid, 'merge');
        [$sid, $u] = $this->answeredSurvey($kid, $pid, 2);
        $to = $this->player('survivor', $pid, $kid);
        $p = DB_PREFIX;
        // Both hold a credit in one category; the survey granted u0's.
        $cat = 900001;
        $credit = function (int $uid) use ($p, $cat): int {
            $this->pdo->exec("INSERT INTO {$p}bonus_credit (mundane_id, class_id, credit_date, category_id, granted_by, granted_at)
                              VALUES ({$uid}, 1, '2026-01-01', {$cat}, 0, NOW())");
            return (int) $this->pdo->lastInsertId();
        };
        $c0 = $credit($u[0]);
        $credit($u[1]);
        $this->pdo->exec("INSERT INTO {$p}survey_credit_grant VALUES ({$sid}, {$u[0]}, 0, {$c0})");
        $this->pdo->exec("UPDATE {$p}survey SET allow_edit = 1 WHERE survey_id = {$sid}");
        foreach ([$u[0], $u[1]] as $uid) {
            $this->pdo->exec("UPDATE {$p}survey_response SET edit_key = '" . SurveyResponse::editKey($sid, $uid) . "', edit_answers_json = '{}'
                              WHERE survey_id = {$sid} AND mundane_id = {$uid}");
        }
        $first = (int) $this->scalar("SELECT response_id FROM {$p}survey_response WHERE survey_id = {$sid} AND mundane_id = {$u[0]}");
        try {
            $this->assertTrue((new SurveyResponse())->mergePlayer($u[0], $to));
            $this->assertTrue((new SurveyResponse())->mergePlayer($u[1], $to));
            $this->assertSame((string) $to, (string) $this->scalar("SELECT mundane_id FROM {$p}survey_credit_grant WHERE survey_id = {$sid}"));
            $this->assertSame((string) $to, (string) $this->scalar("SELECT mundane_id FROM {$p}bonus_credit WHERE bonus_credit_id = {$c0}"));
            $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM {$p}bonus_credit WHERE mundane_id = {$to}"));
        } finally {
            $this->pdo->exec("DELETE FROM {$p}bonus_credit WHERE category_id = {$cat}");
            $this->pdo->exec("DELETE FROM {$p}survey_credit_grant WHERE survey_id = {$sid}");
        }
        $row = $this->pdo->query("SELECT * FROM {$p}survey WHERE survey_id = {$sid}")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame($first, (new SurveyResponse())->editableResponse($row, $to)['response_id'] ?? null);
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM {$p}survey_response WHERE survey_id = {$sid} AND edit_key IS NOT NULL"));
        $this->assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM {$p}survey_response WHERE survey_id = {$sid} AND mundane_id = {$to}"));
        $this->assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM {$p}survey_participation WHERE survey_id = {$sid}"));
    }
}
