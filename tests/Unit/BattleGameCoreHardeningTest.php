<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Source-level pins for review fixes that have no cheap runtime seam: one set of DB helpers (domain-engineer-06), the reused field
 * helper in suggest (domain-engineer-16), the markdown link rel (gatekeeper-17) and the locked field caps (gatekeeper-15).
 */
final class BattleGameCoreHardeningTest extends TestCase
{
    private static function src(string $rel): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $rel);
    }

    /** The body of one method, from its signature to the next method signature. */
    private static function body(string $src, string $method): string
    {
        $start = strpos($src, 'function ' . $method . '(');
        self::assertNotFalse($start, $method . ' exists');
        if (preg_match('/\n    (?:public|private|protected)(?: static)? function /', $src, $m, PREG_OFFSET_CAPTURE, $start + 10)) {
            return substr($src, $start, $m[0][1] - $start);
        }
        return substr($src, $start);
    }

    public static function coreClasses(): array
    {
        return [
            'BattleGame' => ['system/lib/ork3/class.BattleGame.php'],
            'BattleGameField' => ['system/lib/ork3/class.BattleGameField.php'],
        ];
    }

    #[DataProvider('coreClasses')]
    public function testTheClassUsesTheSharedDbTraitAndKeepsNoCopyOfIt(string $file): void
    {
        $src = self::src($file);
        $this->assertStringContainsString("require_once __DIR__ . '/BattleGameDb.php';", $src);
        $this->assertMatchesRegularExpression('/\n    use BattleGameDb;/', $src);
        foreach (['fetchAll', 'fetchRow', 'exec', 'execAll', 'abort', 'lastInsertId', 'ok', 'fail', 'denied', 'esc'] as $m) {
            $this->assertDoesNotMatchRegularExpression('/private function ' . $m . '\(/', $src, $file . ' keeps its own ' . $m . '()');
        }
    }

    public function testSuggestReusesOneFieldHelper(): void
    {
        $src = self::src('system/lib/ork3/class.BattleGame.php');
        $this->assertStringContainsString('return $this->fieldHelper ??= new BattleGameField();', $src);
        foreach (['suggest', 'suggestCandidates', 'parkSiteRules'] as $m) {
            $this->assertStringNotContainsString('new BattleGameField(', self::body($src, $m), $m . ' builds a fresh field helper');
        }
        $this->assertStringContainsString('$this->fieldHelper()->visibleWhere(', self::body($src, 'suggest'));
    }

    public function testSafeMarkdownLinksMatchThePhpRel(): void
    {
        $rel = 'noopener nofollow noreferrer ugc';
        $this->assertStringContainsString("'rel'] = '" . $rel . "'", self::src('system/lib/ork3/class.BattleGame.php'));
        $this->assertStringContainsString("setAttribute('rel', '" . $rel . "')", self::src('orkui/template/default/script/battlegame-safe.js'));
    }

    public function testEveryCappedCreateRechecksUnderTheAuthorLock(): void
    {
        $field = self::src('system/lib/ork3/class.BattleGameField.php');
        $lock  = self::body($field, 'lockedCreateLimitRefusal');
        $this->assertLessThan(strpos($lock, "'park'"), strpos($lock, "'mundane WHERE mundane_id = ' . (int) \$uid"), 'author row first, then the org row');
        foreach (['create', 'cloneField', 'transfer'] as $m) {
            $this->assertStringContainsString('lockedCreateLimitRefusal($uid, $ownerType, $ownerId)', self::body($field, $m), $m);
        }
    }
}
