<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Phase 8 review fixes that are pure (M1 date validation, M2 the page config key, M5 print scope). */
final class BattleGameReview8Test extends TestCase
{
    public function testHeadcountSqlRefusesAnUnvalidatedDate(): void
    {
        $this->expectException(InvalidArgumentException::class);
        BattleGame::headcountSql(1, "2026-01-01' OR '1'='1");
    }

    public function testHeadcountSqlTakesARealDateOnly(): void
    {
        $this->assertStringContainsString("a.date = '2026-02-03'", BattleGame::headcountSql(1, '2026-02-03'));
        foreach (['2026-02-30', '2026-2-3', "2026-01-01\n", '', '0000-00-00'] as $bad) {
            try {
                BattleGame::headcountSql(1, $bad);
                $this->fail('accepted ' . json_encode($bad));
            } catch (InvalidArgumentException $e) {
                $this->assertTrue(true);
            }
        }
    }

    public function testHeadcountAndClassTalliesValidateTheDateThemselves(): void
    {
        $bg = new BattleGame();
        $this->assertSame(['signed_in' => 0, 'casters' => 0], $bg->headcount(1, "2026-01-01' OR '1'='1"));
        $this->assertSame([], $bg->classTallies(1, "2026-01-01' OR '1'='1"));
        $this->assertSame(['signed_in' => 0, 'casters' => 0], $bg->headcount(1, ''));
    }

    public function testThePrintRulesLiveInTheirOwnFileLinkedByLibraryPagesOnly(): void
    {
        $dir = __DIR__ . '/../../orkui/template/default/';
        $this->assertStringNotContainsString('@media print', (string) file_get_contents($dir . 'style/battlegame.css'), 'the file the attendance panel loads has no print rules');
        $this->assertStringContainsString('@media print', (string) file_get_contents($dir . 'style/battlegame-print.css'));
        $this->assertStringNotContainsString('battlegame-print', (string) file_get_contents($dir . 'Attendance_park.tpl'));
        foreach (glob($dir . 'BattleGame_*.tpl') as $tpl) {
            $src = (string) file_get_contents($tpl);
            if (strpos($src, 'style/battlegame.css') !== false) {
                $this->assertMatchesRegularExpression('/<link rel="stylesheet" media="print".*battlegame-print\.css/', $src, basename($tpl));
            }
        }
    }
}
