<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once DIR_ORK3 . 'class.WaiverNotice.php';
require_once DIR_ORK3 . 'class.Waiver.php';

final class WaiverFlagPredicateTest extends TestCase
{
    public function testActiveSqlStrings(): void
    {
        $this->assertSame(
            "(m.waivered = 1 AND (m.waiver_expires IS NULL OR m.waiver_expires >= '2026-12-21'))",
            Waiver::activeSql('m', '2026-12-21')
        );
        $this->assertSame(
            "(waivered = 1 AND (waiver_expires IS NULL OR waiver_expires >= '2026-12-21'))",
            Waiver::activeSql('', '2026-12-21')
        );
        $this->assertSame(
            "(NOT (p.waivered = 1 AND (p.waiver_expires IS NULL OR p.waiver_expires >= '2026-12-21')))",
            Waiver::inactiveSql('p', '2026-12-21')
        );
        $this->assertSame(
            "(CASE WHEN (m.waivered = 1 AND (m.waiver_expires IS NULL OR m.waiver_expires >= '2026-12-21')) THEN 1 ELSE 0 END)",
            Waiver::activeExpr('m', '2026-12-21')
        );
    }

    public function testDefaultTodayIsPhpDate(): void
    {
        $this->assertStringContainsString("'" . date('Y-m-d') . "'", Waiver::activeSql());
    }

    /** @dataProvider badAliases */
    public function testBadAliasThrows(string $alias): void
    {
        $this->expectException(InvalidArgumentException::class);
        Waiver::activeSql($alias, '2026-12-21');
    }

    public static function badAliases(): array
    {
        return [["m; DROP"], ['m.x'], ['1m'], ['m m'], ["m'"]];
    }

    public function testBadDateThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Waiver::activeSql('m', "2026-12-21' OR 1=1");
    }

    public function testIsActive(): void
    {
        $this->assertTrue(Waiver::isActive(1, null, '2026-12-21'));
        $this->assertTrue(Waiver::isActive(1, '', '2026-12-21'));
        $this->assertTrue(Waiver::isActive('1', '2026-12-21', '2026-12-21'));
        $this->assertFalse(Waiver::isActive('1', '2026-12-21', '2026-12-22'));
        $this->assertFalse(Waiver::isActive(0, null, '2026-12-21'));
        $this->assertFalse(Waiver::isActive(1, '0000-00-00', '2026-12-21'));
        $this->assertTrue(Waiver::isActive(1, '2027-01-01 00:00:00', '2026-12-21'));
    }
}
