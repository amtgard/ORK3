<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The print rules live in their own stylesheet, linked by library pages only (phase 8 review M5). */
final class BattleGamePrintStylesheetTest extends TestCase
{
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
