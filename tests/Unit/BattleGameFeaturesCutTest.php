<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Phase 9: every creative addition can be cut. This is the cut-test scaffold: a manifest per addition (its own files and the
 * names that must not leak), a one-way dependency scan over the whole tree, and a simulated cut (the delimited blocks of the shared
 * files removed, every shared PHP file still lints). Each CA task adds its entry to ADDITIONS in the same commit.
 *
 * The files of this test and of the other frame tests are exempt from the scan (they name the additions on purpose).
 */
final class BattleGameFeaturesCutTest extends TestCase
{
    /** The shared frame: its files may name every addition (each only inside that addition's delimited block). */
    private const SHARED = [
        'system/lib/ork3/class.BattleGameFeatures.php',
        'orkui/controller/controller.BattleGameX.php',
        'orkui/controller/controller.BattleGameXAjax.php',
        'orkui/model/model.BattleGameX.php',
    ];

    /** Frame-only files that may mention the frame by name without being an addition. */
    private const FRAME_FILES = [
        'orkui/template/default/BattleGameX_notfound.tpl',
        'orkui/template/default/script/battlegame-x-slots.js',
    ];

    /**
     * name => id, own files (relative to the repo, glob allowed), and symbols that must appear nowhere outside those files and the
     * addition's own delimited blocks in the shared files.
     */
    private const ADDITIONS = [
        'card' => ['id' => 'CA-01', 'files' => [
            'system/lib/ork3/class.BattleGameCard.php', 'system/lib/ork3/class.BattleGameCardSlots.php',
            'orkui/template/default/BattleGameX_card.tpl', 'orkui/template/default/script/battlegame-x-card.js', 'orkui/template/default/style/battlegame-x-card.css',
            'orkui/template/default/script/battlegame-x-card-row.js',
            'tests/Unit/BattleGameXCardTest.php', 'tests/Integration/BattleGameXCardTest.php', 'tests/js/battlegame-x-card-row.test.js',
        ], 'symbols' => ['BattleGameCard', 'BattleGameCardSlots', 'BattleGameX_card', 'bgx-card', 'card_page']],
        'narrate' => ['id' => 'CA-02', 'files' => [
            'db-migrations/2026-12-15d-battle-game-ca-narrate.sql',
            'system/lib/ork3/class.BattleGameNarrator.php', 'system/lib/ork3/class.BattleGamePitch.php', 'system/lib/ork3/class.BattleGameNarrateSlots.php',
            'orkui/template/default/script/battlegame-x-narrate.js', 'orkui/template/default/style/battlegame-x-narrate.css',
            'tests/Unit/BattleGameXNarrateTest.php', 'tests/Integration/BattleGameXNarrateTest.php', 'tests/js/battlegame-x-narrate.test.js',
        ], 'symbols' => ['BattleGameNarrator', 'BattleGamePitch', 'BattleGameNarrateSlots', 'battlegame_pitch', 'pitch_get', 'pitch_save', 'bgx-pitch']],
        'random' => ['id' => 'CA-03', 'files' => [
            'system/lib/ork3/class.BattleGameRandom.php', 'system/lib/ork3/class.BattleGameRandomSlots.php',
            'orkui/template/default/script/battlegame-x-random.js', 'orkui/template/default/style/battlegame-x-random.css',
            'tests/Unit/BattleGameXRandomTest.php', 'tests/Integration/BattleGameXRandomTest.php', 'tests/js/battlegame-x-random.test.js',
        ], 'symbols' => ['BattleGameRandom', 'BattleGameRandomSlots', 'bgx-random']],
        'runner' => ['id' => 'CA-04', 'files' => [
            'system/lib/ork3/class.BattleGameRunner.php', 'system/lib/ork3/class.BattleGameRunnerSlots.php',
            'orkui/template/default/BattleGameX_run.tpl', 'orkui/template/default/script/battlegame-x-runner-core.js', 'orkui/template/default/script/battlegame-x-runner.js',
            'orkui/template/default/style/battlegame-x-runner.css', 'orkui/template/default/script/battlegame-x-runner-row.js',
            'tests/Unit/BattleGameXRunnerTest.php', 'tests/Integration/BattleGameXRunnerTest.php', 'tests/js/battlegame-x-runner-core.test.js',
            'tests/js/battlegame-x-runner-row.test.js',
        ], 'symbols' => ['BattleGameRunner', 'BattleGameRunnerSlots', 'BattleGameX_run', 'BglRunnerCore', 'bgl-run']],
        'plan' => ['id' => 'CA-05', 'files' => [
            'db-migrations/2026-12-15e-battle-game-ca-plan.sql',
            'system/lib/ork3/class.BattleGamePlan.php', 'system/lib/ork3/class.BattleGamePlanCheck.php', 'system/lib/ork3/class.BattleGamePlanSlots.php',
            'orkui/template/default/BattleGameX_plans.tpl', 'orkui/template/default/BattleGameX_plan.tpl',
            'orkui/template/default/script/battlegame-x-plan.js', 'orkui/template/default/style/battlegame-x-plan.css',
            'tests/Unit/BattleGameXPlanTest.php', 'tests/Integration/BattleGameXPlanTest.php', 'tests/js/battlegame-x-plan.test.js',
        ], 'symbols' => ['BattleGamePlan', 'BattleGamePlanCheck', 'BattleGamePlanSlots', 'BattleGameX_plan', 'battlegame_plan', 'bgx-plan']],
        'collections' => ['id' => 'CA-06', 'files' => [
            'db-migrations/2026-12-15f-battle-game-ca-collections.sql',
            'system/lib/ork3/class.BattleGameCollection.php', 'system/lib/ork3/class.BattleGameCollectionSlots.php',
            'orkui/template/default/BattleGameX_collections.tpl', 'orkui/template/default/BattleGameX_collection.tpl',
            'orkui/template/default/script/battlegame-x-collections.js', 'orkui/template/default/style/battlegame-x-collections.css',
            'tests/Unit/BattleGameXCollectionsTest.php', 'tests/Integration/BattleGameXCollectionsTest.php', 'tests/js/battlegame-x-collections.test.js',
        ], 'symbols' => ['BattleGameCollection', 'BattleGameCollectionSlots', 'BattleGameX_collection', 'BattleGameX_collections', 'battlegame_collection', 'bgx-col']],
        'feedback' => ['id' => 'CA-07', 'files' => [
            'db-migrations/2026-12-15g-battle-game-ca-feedback.sql',
            'system/lib/ork3/class.BattleGameFeedback.php', 'system/lib/ork3/class.BattleGameFeedbackSlots.php',
            'orkui/template/default/script/battlegame-x-feedback.js', 'orkui/template/default/style/battlegame-x-feedback.css',
            'tests/Unit/BattleGameXFeedbackTest.php', 'tests/Integration/BattleGameXFeedbackTest.php', 'tests/js/battlegame-x-feedback.test.js',
        ], 'symbols' => ['BattleGameFeedback', 'BattleGameFeedbackSlots', 'battlegame_play_feedback', 'feedback_save', 'feedback_mine', 'feedback_summary', 'bgx-fb']],
        'hints' => ['id' => 'CA-08', 'files' => [
            'system/lib/ork3/class.BattleGameHints.php', 'system/lib/ork3/class.BattleGameHintsSlots.php',
            'orkui/template/default/script/battlegame-x-hints.js', 'orkui/template/default/style/battlegame-x-hints.css',
            'tests/Unit/BattleGameXHintsTest.php', 'tests/Integration/BattleGameXHintsTest.php', 'tests/js/battlegame-x-hints.test.js',
        ], 'symbols' => ['BattleGameHints', 'BattleGameHintsSlots', 'bgx-hints']],
        'kit' => ['id' => 'CA-09', 'files' => [
            'db-migrations/2026-12-15h-battle-game-ca-kit.sql',
            'system/lib/ork3/class.BattleGameKit.php', 'system/lib/ork3/class.BattleGameKitSlots.php',
            'orkui/template/default/BattleGameX_kit.tpl',
            'orkui/template/default/script/battlegame-x-kit.js', 'orkui/template/default/style/battlegame-x-kit.css',
            'tests/Unit/BattleGameXKitTest.php', 'tests/Integration/BattleGameXKitTest.php', 'tests/js/battlegame-x-kit.test.js',
        ], 'symbols' => ['BattleGameKit', 'BattleGameKitSlots', 'battlegame_park_kit', 'kit_get', 'kit_save', 'BattleGameX_kit', 'bgx-kit']],
        'export' => ['id' => 'CA-10', 'files' => [
            'system/lib/ork3/class.BattleGameExport.php', 'system/lib/ork3/class.BattleGameExportSlots.php',
            'orkui/template/default/script/battlegame-x-export.js', 'orkui/template/default/style/battlegame-x-export.css',
            'tests/Unit/BattleGameXExportTest.php', 'tests/Integration/BattleGameXExportTest.php', 'tests/js/battlegame-x-export.test.js',
        ], 'symbols' => ['BattleGameExport', 'BattleGameExportSlots', 'export_get', 'bgx-export']],
    ];

    private static function root(): string
    {
        return dirname(__DIR__, 2) . '/';
    }

    /** @return list<string> every source file the scan covers, relative to the root */
    private static function sources(): array
    {
        $out = [];
        foreach (['system/lib/ork3', 'orkui', 'tests/Unit', 'tests/Integration', 'tests/js', 'tests/Support', 'tests/e2e'] as $dir) {
            if (!is_dir(self::root() . $dir)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::root() . $dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile() && preg_match('/\.(php|tpl|js|css|ts)$/', $f->getFilename())) {
                    $out[] = substr($f->getPathname(), strlen(self::root()));
                }
            }
        }
        sort($out);
        return $out;
    }

    private static function expand(array $patterns): array
    {
        $files = [];
        foreach ($patterns as $p) {
            foreach (glob(self::root() . $p) ?: [] as $f) {
                $files[] = substr($f, strlen(self::root()));
            }
        }
        return $files;
    }

    /** The shared file with one addition's delimited blocks removed. */
    private static function withoutBlock(string $src, string $id): string
    {
        return (string) preg_replace('~[ \t]*// ---- ' . preg_quote($id, '~') . ' [^\n]*\n.*?[ \t]*// ---- end ' . preg_quote($id, '~') . ' ----\n~s', '', $src);
    }

    private static function lints(string $code): bool
    {
        $p = proc_open([PHP_BINARY, '-l'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fwrite($pipes[0], $code);
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return proc_close($p) === 0;
    }

    private function exempt(string $rel): bool
    {
        return in_array($rel, self::SHARED, true) || in_array($rel, self::FRAME_FILES, true)
            || preg_match('#^tests/(Unit|Integration)/BattleGameFeatures[A-Za-z]*Test\.php$#', $rel)
            || preg_match('#^tests/(Unit|Integration)/BattleGameX[A-Za-z]+Test\.php$#', $rel)
            || preg_match('#^tests/js/battlegame-x-[a-z-]+\.test\.js$#', $rel);
    }

    public function testTheSharedFilesHaveBalancedDelimitedBlocks(): void
    {
        foreach (self::SHARED as $rel) {
            $src = (string) file_get_contents(self::root() . $rel);
            preg_match_all('~// ---- (CA-\d\d) [a-z]+ ----~', $src, $open);
            preg_match_all('~// ---- end (CA-\d\d) ----~', $src, $close);
            $this->assertSame($open[1], $close[1], "$rel: every block opens and closes in the same order");
        }
    }

    public function testNothingOutsideTheFrameAndAnAdditionsOwnFilesNamesTheFrame(): void
    {
        $own = [];
        foreach (self::ADDITIONS as $a) {
            $own = array_merge($own, self::expand($a['files']));
        }
        foreach (self::sources() as $rel) {
            if ($this->exempt($rel) || in_array($rel, $own, true)) {
                continue;
            }
            $src = (string) file_get_contents(self::root() . $rel);
            // Comments may explain the seam; code may not use it, except the named seams below.
            $code = preg_replace('~^\s*(//|\*|/\*).*$~m', '', $src);
            if ($rel === 'system/lib/ork3/class.BattleGame.php') {
                $lines = array_filter(explode("\n", $code), static fn ($l) => preg_match('/BattleGameFeatures|BattleGameX|BGL_CA_/', $l) === 1);
                $this->assertCount(1, $lines, 'the one seam in the core domain: addonScripts()');
                $this->assertStringContainsString("class_exists('BattleGameFeatures', false) ? BattleGameFeatures::clientAddons(\$page) : []", $code);
                continue;
            }
            if ($rel === 'system/lib/ork3/class.BattleGamePlay.php') {
                $lines = array_filter(explode("\n", $code), static fn ($l) => preg_match('/BattleGameFeatures|BattleGameX|BGL_CA_/', $l) === 1);
                $this->assertCount(1, $lines, 'the one seam in the play log: the play_undone hook');
                $this->assertStringContainsString("class_exists('BattleGameFeatures', false) && BattleGameFeatures::fire('play_undone'", $code);
                continue;
            }
            if (preg_match('#^config\.#', $rel) || preg_match('#^docs/#', $rel)) {
                continue;
            }
            // Core templates: only the two helper calls.
            if (preg_match('#^orkui/template/default/BattleGame_[a-z]+\.tpl$#', $rel)) {
                $stripped = preg_replace('/<\?php bgl_(slot|addons)\([^\n]*\) \?>\n/', '', $code);
                $this->assertDoesNotMatchRegularExpression('/BattleGameX|BGL_CA_|BattleGameFeatures|bgl_slot|bgl_addons/', $stripped, $rel);
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/BattleGameX|BGL_CA_|BattleGameFeatures|bgl_slot|bgl_addons/', $code, "$rel names the creative frame");
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('additions')]
    public function testAnAdditionCanBeCut(string $name): void
    {
        if ($name === '') {
            $this->markTestSkipped('No addition registered yet.');
        }
        $a = self::ADDITIONS[$name];
        foreach (self::expand($a['files']) as $f) {
            $this->assertFileExists(self::root() . $f);
        }
        $this->assertNotSame([], self::expand($a['files']), "$name has files");
        $own = self::expand($a['files']);
        // 1. Cutting its blocks leaves every shared PHP file valid.
        foreach (self::SHARED as $rel) {
            if (substr($rel, -4) !== '.php') {
                continue;
            }
            $cut = self::withoutBlock((string) file_get_contents(self::root() . $rel), $a['id']);
            $this->assertTrue(self::lints($cut), "$rel still lints with {$a['id']} cut");
        }
        // 2. After the cut, nothing that stays names the addition.
        $pattern = '/\b(' . implode('|', array_map('preg_quote', $a['symbols'])) . ')\b/';
        foreach (self::sources() as $rel) {
            if (in_array($rel, $own, true) || preg_match('#^tests/(Unit|Integration)/BattleGameFeatures[A-Za-z]*Test\.php$#', $rel)) {
                continue;
            }
            $src = (string) file_get_contents(self::root() . $rel);
            if (in_array($rel, self::SHARED, true)) {
                $src = self::withoutBlock($src, $a['id']);
            }
            $this->assertDoesNotMatchRegularExpression($pattern, $src, "$rel still names {$a['id']} after the cut");
        }
        // 3. Its own tests are in its own files (so deleting it deletes them).
        $this->assertNotSame([], array_filter($own, static fn ($f) => str_starts_with($f, 'tests/')), "$name has its own tests");
    }

    public static function additions(): array
    {
        $out = [];
        foreach (array_keys(self::ADDITIONS) as $n) {
            $out[$n] = [$n];
        }
        return $out ?: ['none yet' => ['']];
    }
}
