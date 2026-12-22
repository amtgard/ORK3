<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Phase 8: the battle game panel on the park attendance page must not slow sign-in. Static checks on source files:
 * the attendance code never touches battle game classes, and the panel in the template is closed markup plus one
 * handler that fetches only after it is opened.
 */
final class AttendanceParkLazyPanelTest extends TestCase
{
    private function src(string $rel): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel);
    }

    public function testTheAttendanceCodeMakesNoBattleGameQuery(): void
    {
        foreach (['orkui/controller/controller.Attendance.php', 'orkui/controller/controller.AttendanceAjax.php', 'system/lib/ork3/class.Attendance.php', 'orkui/model/model.Attendance.php'] as $f) {
            $this->assertStringNotContainsStringIgnoringCase('battlegame', $this->src($f), $f);
        }
    }

    private function block(): string
    {
        $t = $this->src('orkui/template/default/Attendance_park.tpl');
        $a = strpos($t, '<details class="bgl-suggest"');
        $b = strpos($t, '</script>', (int) $a);
        $this->assertNotFalse($a);
        $this->assertNotFalse($b);
        return substr($t, $a, $b - $a);
    }

    public function testThePanelUsesOnlyAllowedPhpAndFetchesInsideTheToggleHandler(): void
    {
        $block = $this->block();
        preg_match_all('/<\?=(.*?)\?>/s', $block, $m);
        $allowed = ['(int)$Id', 'htmlspecialchars($AttendanceDate)', '(int)$total', 'UIR', 'HTTP_TEMPLATE', "filemtime(__DIR__ . '/style/battlegame.css')", "filemtime(__DIR__ . '/script/battlegame-suggest.js')"];
        foreach ($m[1] as $expr) {
            $this->assertContains(trim($expr), $allowed, 'unexpected PHP in the panel: ' . $expr);
        }
        $this->assertStringNotContainsString('<?php', preg_replace('/<\?php \/\*.*?\*\/ \?>/s', '', $block));
        // The only network or script work sits after the toggle handler opens.
        $h = strpos($block, "addEventListener('toggle'");
        $this->assertNotFalse($h);
        foreach (['fetch(', 'XMLHttpRequest', 'createElement(\'script\')', '$.ajax', '$.post', '$.get'] as $needle) {
            $pos = strpos($block, $needle);
            $this->assertTrue($pos === false || $pos > $h, $needle . ' runs before the toggle handler');
        }
        $this->assertStringContainsString('if (!d.open || loaded) return;', $block);
    }

    public function testTheSuggestScriptIsNotIncludedInThePageHead(): void
    {
        $t = $this->src('orkui/template/default/Attendance_park.tpl');
        $this->assertSame(1, substr_count($t, 'default/script/battlegame-suggest.js'));
        $this->assertSame(1, substr_count($t, 'default/style/battlegame.css'));
        $this->assertDoesNotMatchRegularExpression('/<script[^>]+battlegame-suggest\.js/', $t);
        $this->assertDoesNotMatchRegularExpression('/<link[^>]+battlegame\.css/', $t);
    }

    public function testTheWrapperLineIsExactlyTheKillSwitchGuard(): void
    {
        // Review phase 8 N7: nothing else may be evaluated in the line that wraps the panel (a PHP call there would run on every sign-in page).
        $t = $this->src('orkui/template/default/Attendance_park.tpl');
        $a = strpos($t, '<details class="bgl-suggest"');
        $before = substr($t, 0, (int) $a);
        $lines = array_values(array_filter(array_map('trim', explode("\n", $before)), static fn ($l) => strpos($l, 'bgl_enabled()') !== false || strpos($l, 'BGL_ENABLED') !== false));
        // The shared helper is the only thing called there: a constant check, no DB, no session.
        $this->assertSame(['<?php if ((int)$Id > 0 && bgl_enabled()) : ?>'], $lines);
        $after = substr($t, (int) strpos($t, '</script>', (int) $a));
        $this->assertSame("</script>\n<?php endif; ?>", substr($after, 0, strlen("</script>\n<?php endif; ?>")));
    }
}
