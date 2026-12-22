<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The headcount SQL only takes a validated calendar date (phase 8 review M1). */
final class BattleGameHeadcountSqlTest extends TestCase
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
}
