<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The "through YYYY-MM-DD" text beside the dues form on Admin/player must be the
 * date Player::determine_dues_until() saves. The function is taken from the
 * template and run under node, in a time zone on each side of Greenwich.
 */
final class DuesPreviewScriptTest extends TestCase
{
    private function preview(string $type, int $period, string $from, string $terms, string $zone): string
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('node is not installed');
        }
        $template = file_get_contents(ORK3_ROOT . '/orkui/template/default/Admin_player.tpl');
        $this->assertSame(1, preg_match('/^\tfunction calculateDuesUntil\(.*?^\t}$/ms', $template, $m));

        $KingdomConfig = ['DuesPeriod' => ['Value' => (object) ['Type' => $type, 'Period' => $period]]];
        ob_start();
        eval('?>' . $m[0]);
        $script = ob_get_clean();

        $process = proc_open(
            [$node, __DIR__ . '/js/dues-preview-harness.js', $from, $terms],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            null,
            ['TZ' => $zone]
        );
        fwrite($pipes[0], $script);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($process), $err);
        return json_decode($out);
    }

    /** @return array<string, array{0: string, 1: int, 2: string, 3: string}> */
    public static function dues(): array
    {
        return [
            'months'                 => ['month', 6, '2026-02-15', '1'],
            'months into December'   => ['month', 6, '2026-06-10', '1'],
            'months into January'    => ['month', 6, '2026-07-01', '1'],
            'first day of the year'  => ['month', 6, '2026-01-01', '2'],
            'no such day that month' => ['month', 6, '2026-08-31', '1'],
            'weeks'                  => ['week', 26, '2026-02-15', '1'],
            'several terms of weeks' => ['week', 26, '2026-02-15', '3'],
        ];
    }

    #[DataProvider('dues')]
    public function testThePreviewIsTheDateThatIsSaved(string $type, int $period, string $from, string $terms): void
    {
        // The expression in Player::determine_dues_until().
        $saved = date('Y-m-d', strtotime($from . ' + ' . $period * (int) $terms . ' ' . $type));
        foreach (['America/Los_Angeles', 'UTC', 'Australia/Sydney'] as $zone) {
            $this->assertSame('through ' . $saved, $this->preview($type, $period, $from, $terms, $zone), $zone);
        }
    }

    public function testNothingIsShownWithoutADateOrATerm(): void
    {
        $this->assertSame('', $this->preview('month', 6, '', '1', 'UTC'));
        $this->assertSame('', $this->preview('month', 6, 'soon', '1', 'UTC'));
        $this->assertSame('', $this->preview('month', 6, '2026-02-15', '0', 'UTC'));
    }
}
