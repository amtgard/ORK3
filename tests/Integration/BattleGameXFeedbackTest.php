<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_UI . 'controller/controller.BattleGame.php';
require_once DIR_UI . 'controller/controller.BattleGameX.php';
require_once DIR_UI . 'controller/controller.BattleGameXAjax.php';
require_once DIR_UI . 'model/model.BattleGame.php';
require_once DIR_UI . 'model/model.BattleGameX.php';

/** CA-07: who may write, notes stay private, aggregates from three plays, a taken-back play is ignored, the library is untouched. */
final class BattleGameXFeedbackTest extends TestCase
{
    use BattleGameFieldFixture;

    /** @var array<string, int> */
    private array $o;
    /** @var list<int> */
    private array $plays = [];

    protected function setUp(): void
    {
        $this->setUpBattleGameFieldFixture();
        $this->o = $this->shareOrg();
        BattleGameFeatures::override(['feedback' => true] + array_fill_keys(array_keys(BattleGameFeatures::FLAGS), false));
    }

    protected function tearDown(): void
    {
        BattleGameFeatures::override(null);
        if ($this->plays) {
            $in = implode(',', $this->plays);
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'battlegame_play_feedback WHERE play_id IN (' . $in . ')');
            $this->pdo->exec('DELETE FROM ' . DB_PREFIX . 'battlegame_play WHERE play_id IN (' . $in . ')');
        }
        $this->tearDownBattleGameFieldFixture();
    }

    private function pub(int $owner = 0): int
    {
        return $this->completeGame($owner ?: $this->o['owner'], [], ['visibility' => 'public']);
    }

    /** A logged play (through the library's own insert shape), by $by on day $n back. */
    private function play(int $game, int $by, ?int $count = null, int $daysBack = 0): int
    {
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . 'battlegame_play (battlegame_id, park_id, played_on, event_calendardetail_id, player_count, layout_id, logged_by, created_at) VALUES ('
            . $game . ', ' . $this->o['A'] . ", '" . date('Y-m-d', strtotime("-$daysBack days")) . "', 0, " . ($count ?? 'NULL') . ', NULL, ' . $by . ", '" . date('Y-m-d H:i:s') . "')");
        $id = (int) $this->pdo->lastInsertId();
        $this->plays[] = $id;
        return $id;
    }

    /** The i-th of several different people who can log a play (each one counts once toward a summary, gatekeeper-12). */
    private function person(int $i): int
    {
        $who = ['parkOfficer', 'kingOfficer', 'admin', 'owner', 'aMate', 'kMate'];
        return $this->o[$who[$i % count($who)]];
    }

    public function testOnlyTheLoggerSavesAndReadsAnEntry(): void
    {
        $x = new Model_BattleGameX();
        $g = $this->pub();
        $p = $this->play($g, $this->o['parkOfficer'], 14);
        $this->assertSame(0, $x->feedback_save($this->o['parkOfficer'], $p, ['verdict' => 'worked', 'balanced' => 'yes', 'minutes' => '25', 'note' => 'Great <b>fun</b>'])['Status']);
        $mine = $x->feedback_mine($this->o['parkOfficer'], $p);
        $this->assertSame(['verdict' => 'worked', 'balanced' => 'yes', 'minutes' => 25, 'note' => 'Great <b>fun</b>'], $mine['Feedback']);
        foreach (['kingOfficer', 'owner', 'admin'] as $who) {
            $this->assertSame(1, $x->feedback_save($this->o[$who], $p, ['verdict' => 'fine'])['Status'], "$who cannot save on my play");
            $this->assertSame(1, $x->feedback_mine($this->o[$who], $p)['Status'], "$who cannot read my entry");
        }
        $this->assertSame(3, $x->feedback_save(0, $p, ['verdict' => 'fine'])['Status']);
        $this->assertSame(1, $x->feedback_save($this->o['parkOfficer'], 99999999, ['verdict' => 'fine'])['Status']);
        $this->assertSame('worked', $x->feedback_mine($this->o['parkOfficer'], $p)['Feedback']['verdict'], 'nothing was overwritten');
    }

    public function testFieldsAreValidatedAndAnEmptyEntryDeletesTheRow(): void
    {
        $x = new Model_BattleGameX();
        $p = $this->play($this->pub(), $this->o['parkOfficer']);
        $u = $this->o['parkOfficer'];
        $this->assertSame(1, $x->feedback_save($u, $p, ['verdict' => 'great'])['Status']);
        $this->assertSame(1, $x->feedback_save($u, $p, ['balanced' => 'maybe'])['Status']);
        $this->assertSame(1, $x->feedback_save($u, $p, ['minutes' => '0'])['Status']);
        $this->assertSame(1, $x->feedback_save($u, $p, ['minutes' => '601'])['Status']);
        $this->assertSame(1, $x->feedback_save($u, $p, ['minutes' => '-5'])['Status']);
        $this->assertSame(1, $x->feedback_save($u, $p, ['minutes' => '1e3'])['Status']);
        $this->assertSame(1, $x->feedback_save($u, $p, ['note' => str_repeat('x', 201)])['Status']);
        $this->assertNull($x->feedback_mine($u, $p)['Feedback'], 'a refused save stores nothing');
        $this->assertSame(0, $x->feedback_save($u, $p, ['minutes' => '600', 'note' => str_repeat('x', 200)])['Status']);
        $this->assertSame(0, $x->feedback_save($u, $p, ['verdict' => '', 'balanced' => '', 'minutes' => '', 'note' => '  '])['Status']);
        $this->assertNull($x->feedback_mine($u, $p)['Feedback'], 'saving nothing stores nothing');
        $n = (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_play_feedback WHERE play_id = ' . $p)->fetchColumn();
        $this->assertSame(0, $n);
    }

    public function testTheSummaryIsEmptyBelowThreePlaysAndNeverHoldsANote(): void
    {
        $x = new Model_BattleGameX();
        $g = $this->pub();
        $secret = 'SECRETNOTE';
        foreach ([12, 14, 16, 18] as $i => $n) {
            $p = $this->play($g, $this->person($i), $n, $i);
            $this->assertSame(0, $x->feedback_save($this->person($i), $p, ['verdict' => 'worked', 'balanced' => 'yes', 'minutes' => 20 + $i, 'note' => $secret . $i])['Status']);
            $r = $x->feedback_summary($this->o['aMate'], $g, null);
            $this->assertSame(0, $r['Status']);
            if ($i < 2) {
                $this->assertSame([], $r['Summary'], 'fewer than three plays');
            }
            $this->assertStringNotContainsString($secret, json_encode($r));
        }
        $s = $x->feedback_summary(0, $g, null)['Summary'];
        $this->assertSame(4, $s['plays']);
        $this->assertSame([12, 16, 4], [$s['best_min'], $s['best_max'], $s['best_from']]);
        $this->assertSame(22, $s['typical_minutes'], 'median of 20 21 22 23 is 21.5, rounded half up');
        $this->assertStringContainsString('Feedback from 4 people', $s['line']);
        $this->assertStringNotContainsString($secret, json_encode($s));
        $this->assertArrayNotHasKey('note', $s);
    }

    public function testASummaryOfAGameTheViewerCannotSeeIsNotFound(): void
    {
        $g = $this->completeGame($this->o['owner']);
        $x = new Model_BattleGameX();
        $this->assertSame(1, $x->feedback_summary($this->o['aMate'], $g, null)['Status']);
        $this->assertSame(0, $x->feedback_summary($this->o['owner'], $g, null)['Status']);
        $this->assertSame(1, $x->feedback_summary(0, 999999999, null)['Status']);
    }

    public function testATakenBackPlayTakesItsFeedbackRowWithIt(): void
    {
        $x = new Model_BattleGameX();
        $g = $this->pub();
        $ids = [];
        foreach ([1, 2, 3] as $i => $d) {
            $ids[] = $p = $this->play($g, $this->person($i), 10 + $i, $i);
            $x->feedback_save($this->person($i), $p, ['verdict' => 'worked']);
        }
        $this->assertSame(3, $x->feedback_summary(0, $g, null)['Summary']['plays']);
        // The library's own undo (today's plays only; the first row is today's).
        $this->assertSame(0, (new BattleGamePlay())->undo($this->person(0), $ids[0])['Status']);
        $orphan = (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_play_feedback WHERE play_id = ' . $ids[0])->fetchColumn();
        $this->assertSame(0, $orphan, 'the play_undone hook deleted the entry (review m-2)');
        $this->assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_play_feedback WHERE play_id IN (' . implode(',', $ids) . ')')->fetchColumn(), 'the other two entries stay');
        $this->assertSame([], $x->feedback_summary(0, $g, null)['Summary'], 'now only two plays: too few');
        // An older orphan row (from before the hook) is still ignored by the reads.
        $this->pdo->exec('INSERT INTO ' . DB_PREFIX . "battlegame_play_feedback (play_id, verdict, balanced, minutes, note, created_at, updated_at) VALUES ({$ids[0]}, 'worked', 'yes', 10, '', NOW(), NOW())");
        $this->assertSame([], $x->feedback_summary(0, $g, null)['Summary'], 'an orphan is not counted');
        $this->assertSame(1, $x->feedback_mine($this->person(0), $ids[0])['Status'], 'the play is gone');
    }

    public function testNothingTouchesThePlayTable(): void
    {
        $src = (string) file_get_contents(DIR_LIB . 'ork3/class.BattleGameFeedback.php');
        $this->assertDoesNotMatchRegularExpression('/(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+\'?\s*\' \. DB_PREFIX \. \'battlegame_play\b(?!_feedback)/', $src);
        preg_match_all("/(?:INSERT INTO|UPDATE|DELETE FROM) ' \. DB_PREFIX \. '(\w+)/", $src, $m);
        $this->assertSame(['battlegame_play_feedback'], array_values(array_unique($m[1])), 'the only table written');
    }

    public function testTheSlotPrintsAnEscapedLineFromThreePlaysAndNothingWhenOff(): void
    {
        $x = new Model_BattleGameX();
        $g = $this->pub();
        $this->assertSame('', BattleGameFeatures::render('game_view_stats', ['game' => ['id' => $g], 'uid' => 0]));
        foreach ([1, 2, 3] as $i => $d) {
            $p = $this->play($g, $this->person($i), 12, $i);
            $x->feedback_save($this->person($i), $p, ['verdict' => 'worked']);
        }
        $html = BattleGameFeatures::render('game_view_stats', ['game' => ['id' => $g], 'uid' => 0]);
        $this->assertStringContainsString('Feedback from 3 people', $html);
        BattleGameFeatures::allOff();
        $this->assertSame('', BattleGameFeatures::render('game_view_stats', ['game' => ['id' => $g], 'uid' => 0]));
    }

    /** Review M4: three note-only entries are not "feedback from 3 plays"; only entries with at least one tap count toward the threshold. */
    public function testNoteOnlyEntriesDoNotCountTowardTheThreshold(): void
    {
        $x = new Model_BattleGameX();
        $g = $this->pub();
        foreach ([0, 1, 2] as $i) {
            $p = $this->play($g, $this->person($i), 12, $i);
            $this->assertSame(0, $x->feedback_save($this->person($i), $p, ['note' => 'only a note ' . $i])['Status']);
        }
        $this->assertSame([], $x->feedback_summary($this->o['aMate'], $g, null)['Summary'], 'three note-only entries say nothing');
        $p = $this->play($g, $this->person(3), 12, 3);
        $x->feedback_save($this->person(3), $p, ['verdict' => 'worked']);
        $this->assertSame([], $x->feedback_summary($this->o['aMate'], $g, null)['Summary'], 'one tapped entry is still below three');
        foreach ([4, 5] as $i) {
            $p = $this->play($g, $this->person($i), 12, $i);
            $x->feedback_save($this->person($i), $p, ['balanced' => 'yes']);
        }
        $s = $x->feedback_summary($this->o['aMate'], $g, null)['Summary'];
        $this->assertSame(3, $s['plays']);
    }

    /** gatekeeper-09: a logger keeps feedback on a play of a game that went private (they logged it, only they read it); a removed game is gone. */
    public function testFeedbackFollowsTheLoggerWhileTheGameIsActive(): void
    {
        $x = new Model_BattleGameX();
        $g = $this->pub();
        $p = $this->play($g, $this->o['parkOfficer'], 12);
        $this->assertSame(0, $x->feedback_save($this->o['parkOfficer'], $p, ['verdict' => 'worked'])['Status']);
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame SET visibility = 'private' WHERE battlegame_id = " . (int) $g);
        $this->assertSame(0, $x->feedback_save($this->o['parkOfficer'], $p, ['verdict' => 'fine'])['Status'], 'a link-holder who logged a private game keeps their feedback');
        $this->assertSame('fine', $x->feedback_mine($this->o['parkOfficer'], $p)['Feedback']['verdict']);
        $this->assertSame(1, $x->feedback_save($this->o['kingOfficer'], $p, ['verdict' => 'fine'])['Status'], 'still only the logger');
        $this->pdo->exec('UPDATE ' . DB_PREFIX . "battlegame SET status = 'deleted' WHERE battlegame_id = " . (int) $g);
        $r = $x->feedback_save($this->o['parkOfficer'], $p, ['verdict' => 'worked']);
        $this->assertSame(1, $r['Status']);
        $this->assertSame('That play is not in your log.', $r['Error']);
    }

    /** gatekeeper-12: one person logging the same game on three days is one voice, not a community verdict. */
    public function testOnePersonCannotMakeASummaryAlone(): void
    {
        $x = new Model_BattleGameX();
        $g = $this->pub();
        foreach ([0, 1, 2, 3] as $i) {
            $p = $this->play($g, $this->o['parkOfficer'], 12, $i);
            $x->feedback_save($this->o['parkOfficer'], $p, ['verdict' => 'not_again', 'balanced' => 'one_sided']);
        }
        $this->assertSame([], $x->feedback_summary($this->o['aMate'], $g, null)['Summary'], 'four plays by one person');
        foreach ([1, 2] as $i) {
            $p = $this->play($g, $this->person($i), 12, $i);
            $x->feedback_save($this->person($i), $p, ['verdict' => 'worked', 'balanced' => 'yes']);
        }
        $s = $x->feedback_summary($this->o['aMate'], $g, null)['Summary'];
        $this->assertSame(3, $s['plays'], 'three people');
        $this->assertSame(2, $s['worked']);
        $this->assertSame(1, $s['not_again']);
    }
}
