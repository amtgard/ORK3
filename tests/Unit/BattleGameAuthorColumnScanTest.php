<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Phase 11's top risk (R1): owner_mundane_id now means the AUTHOR, never the owner. Every line of game code that
 * names the column must say why it may: `// author` (the author payload, the daily limit, inserts) or
 * `// legacy owner` (the D90 rule in ownerRef / personalOwnerSql). Anything else is the old "owner is me" test
 * coming back, which would hand an org game to its author. Plans and collections have their own
 * owner_mundane_id columns and are not scanned.
 */
final class BattleGameAuthorColumnScanTest extends TestCase
{
    private const FILES = ['class.BattleGame.php', 'class.BattleGameLayout.php'];

    /** @return list<string> "file:line: text" of every unmarked mention */
    private static function offenders(string $dir): array
    {
        $bad = [];
        foreach (self::FILES as $f) {
            $lines = file($dir . '/' . $f, FILE_IGNORE_NEW_LINES) ?: [];
            foreach ($lines as $i => $line) {
                if (strpos($line, 'owner_mundane_id') === false) {
                    continue;
                }
                $t = ltrim($line);
                if ($t === '' || $t[0] === '*' || strncmp($t, '//', 2) === 0 || strncmp($t, '/*', 2) === 0 || strncmp($t, '#', 1) === 0) {
                    continue;   // a docblock or comment line
                }
                if (strpos($line, '// author') !== false || strpos($line, '// legacy owner') !== false) {
                    continue;
                }
                $bad[] = $f . ':' . ($i + 1) . ': ' . trim($line);
            }
        }
        return $bad;
    }

    public function testNoUnmarkedAuthorColumnInGameCode(): void
    {
        $this->markTestSkipped('until Task 7');
        $this->assertSame([], self::offenders(dirname(__DIR__, 2) . '/system/lib/ork3'), "owner_mundane_id is the AUTHOR; mark the line `// author` or `// legacy owner`, or use manages()/ownerSql()");
    }

    public function testTheScanCatchesAnUnmarkedLine(): void
    {
        $dir = sys_get_temp_dir() . '/bgl-scan-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/class.BattleGame.php', "<?php\n\$a = \$row['owner_mundane_id']; // author\n\$b = \$row['owner_mundane_id'] === \$uid;\n    * docs mention owner_mundane_id\n");
        file_put_contents($dir . '/class.BattleGameLayout.php', "<?php\n\$c = 'g.owner_mundane_id = 1'; // legacy owner\n");
        try {
            $bad = self::offenders($dir);
        } finally {
            unlink($dir . '/class.BattleGame.php');
            unlink($dir . '/class.BattleGameLayout.php');
            rmdir($dir);
        }
        $this->assertCount(1, $bad);
        $this->assertStringContainsString('class.BattleGame.php:3', $bad[0]);
    }
}
