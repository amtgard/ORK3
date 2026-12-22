<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Every script and stylesheet a Battle Game template loads exists on disk and is tracked by git. A new file that was never
 * staged (bgm-icons.js was once left out of a commit) works on the author's machine and 404s everywhere else; under Node the
 * renderer even fails to load. The scan reads the references the way the templates write them: literal 'script/x.js' and
 * 'style/x.css' paths, and the foreach lists that build a path from a name ('script/battlegame-map/' . $name . '.js').
 */
final class BattleGameAssetsTrackedTest extends TestCase
{
    private const TEMPLATE_DIR = __DIR__ . '/../../orkui/template/default';

    /** @return array<string, list<string>> asset path (relative to the theme directory) => templates that load it */
    private static function references(): array
    {
        $refs = [];
        foreach (glob(self::TEMPLATE_DIR . '/BattleGame*.tpl') ?: [] as $tpl) {
            $src = (string) file_get_contents($tpl);
            $name = basename($tpl);
            if (preg_match_all('~(?:[\'"/])((?:script|style)/[A-Za-z0-9_./-]+\.(?:js|css))~', $src, $m)) {
                foreach ($m[1] as $path) {
                    $refs[$path][] = $name;
                }
            }
            // foreach ([...names...] as $var) ... 'script/dir/' . $var . '.js'   or the same path with the name echoed in a short tag
            if (preg_match_all('~foreach\s*\(\s*\[([^\]]*)\]\s+as\s+\$(\w+)\s*\)~', $src, $loops, PREG_SET_ORDER)) {
                foreach ($loops as $loop) {
                    preg_match_all('~[\'"]([A-Za-z0-9_.-]+)[\'"]~', $loop[1], $names);
                    $var = preg_quote($loop[2], '~');
                    $patterns = [
                        '~[\'"]((?:script|style)/[A-Za-z0-9_./-]*)[\'"]\s*\.\s*\$' . $var . '\s*\.\s*[\'"](\.(?:js|css))[\'"]~',
                    ];
                    if (preg_match_all($patterns[0], $src, $cc, PREG_SET_ORDER)) {
                        foreach ($cc as $c) {
                            foreach ($names[1] as $nm) {
                                $refs[$c[1] . $nm . $c[2]][] = $name;
                            }
                        }
                    }
                    if (preg_match_all('~((?:script|style)/[A-Za-z0-9_./-]*)<\?=\s*\$' . $var . '\s*\?>(\.(?:js|css))~', $src, $cc, PREG_SET_ORDER)) {
                        foreach ($cc as $c) {
                            foreach ($names[1] as $nm) {
                                $refs[$c[1] . $nm . $c[2]][] = $name;
                            }
                        }
                    }
                }
            }
        }
        return array_map('array_values', array_map('array_unique', $refs));
    }

    public function testTheScanFindsTheMapScripts(): void
    {
        $refs = self::references();
        $this->assertArrayHasKey('script/battlegame-map/bgm-render.js', $refs, 'the foreach list of map scripts is read');
        $this->assertArrayHasKey('script/battlegame-map/bgm-icons.js', $refs);
        $this->assertArrayHasKey('style/battlegame-map.css', $refs);
    }

    public function testEveryReferencedAssetExistsOnDisk(): void
    {
        $missing = [];
        foreach (self::references() as $path => $templates) {
            if (!is_file(self::TEMPLATE_DIR . '/' . $path)) {
                $missing[] = $path . ' (' . implode(', ', $templates) . ')';
            }
        }
        $this->assertSame([], $missing, 'a Battle Game template names a file that is not on disk');
    }

    public function testEveryReferencedAssetIsTrackedByGit(): void
    {
        $git = trim((string) @shell_exec('git --version 2>/dev/null'));
        if ($git === '') {
            $this->markTestSkipped('git is not available, so tracked files cannot be checked.');
        }
        $root = realpath(__DIR__ . '/../..');
        $inRepo = trim((string) @shell_exec('git -C ' . escapeshellarg((string) $root) . ' rev-parse --is-inside-work-tree 2>/dev/null'));
        if ($inRepo !== 'true') {
            $this->markTestSkipped('This is not a git checkout, so tracked files cannot be checked.');
        }
        $untracked = [];
        foreach (array_keys(self::references()) as $path) {
            $full = 'orkui/template/default/' . $path;
            exec('git -C ' . escapeshellarg((string) $root) . ' ls-files --error-unmatch ' . escapeshellarg($full) . ' >/dev/null 2>&1', $out, $code);
            if ($code !== 0) {
                $untracked[] = $full;
            }
        }
        $this->assertSame([], $untracked, 'these files are loaded by a Battle Game template but are not tracked by git: stage them with the change that uses them');
    }
}
