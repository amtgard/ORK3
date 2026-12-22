<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Battle game pages use two nouns: a Field is a site, a Map is a game drawn on it (or on no field).
 * Scans the strings a person can read for the old words. Comments, identifiers, class lists, SQL and
 * activity keys are not copy.
 */
final class BattleGameWordingTest extends TestCase
{
    private const GLOBS = [
        'orkui/template/default/BattleGame*.tpl',
        'orkui/template/default/script/battlegame*.js',
        'orkui/template/default/script/battlegame-map/*.js',
        'system/lib/ork3/class.BattleGame*.php',
        'orkui/controller/controller.BattleGame*.php',
    ];

    private const OLD_NOUNS = '/\b(field (template|base)s?|playfields?|layouts?)\b/i';

    public static function files(): array
    {
        $root = dirname(__DIR__, 2);
        $out = [];
        foreach (self::GLOBS as $glob) {
            foreach (glob($root . '/' . $glob) as $path) {
                $out[basename($path)] = [$path];
            }
        }
        return $out;
    }

    #[DataProvider('files')]
    public function testNoUserFacingOldNouns(string $path): void
    {
        $source = (string) file_get_contents($path);
        $strings = str_ends_with($path, '.js') ? self::jsStrings($source) : self::phpStrings($source);
        $offenders = [];
        foreach ($strings as [$line, $text]) {
            if (self::userFacingOldNoun($text)) {
                $offenders[] = basename($path) . ':' . $line . ': ' . trim($text);
            }
        }
        $this->assertSame([], $offenders, implode("\n", $offenders));
    }

    private static function userFacingOldNoun(string $text): bool
    {
        $text = trim($text);
        // A label can be one word ("Layouts"); a lower-case one is a key or a class, not copy.
        if (preg_match('/^["\']?Layouts?\s*:?["\']?$/', $text) === 1) {
            return true;
        }
        return str_contains($text, ' ')
            && preg_match(self::OLD_NOUNS, $text) === 1
            && preg_match('/\b(SELECT|INSERT|UPDATE|DELETE|FROM|WHERE|VALUES)\b/', $text) !== 1
            && preg_match('/^[a-z0-9 _-]*(bgl|bgm|bgx|bgf)-/', $text) !== 1;
    }

    /** PHP literals plus the readable part of the inline HTML. @return list<array{int, string}> */
    private static function phpStrings(string $source): array
    {
        $out = [];
        $html = '';
        $tokens = token_get_all($source);
        foreach ($tokens as $i => $token) {
            if (is_array($token) && $token[0] === T_INLINE_HTML) {
                $html .= $token[1];
                continue;
            }
            $text = is_array($token) ? $token[1] : $token;
            $html .= str_repeat("\n", substr_count($text, "\n"));
            if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) && !self::isArrayKey($tokens, $i)) {
                $out[] = [$token[2], $text];
            }
        }
        $newlines = static fn (array $m): string => str_repeat("\n", substr_count($m[0], "\n"));
        $html = preg_replace_callback('/<!--.*?-->/s', $newlines, $html);
        $html = preg_replace_callback('/<[a-zA-Z\/!][^<>]*>/', static function (array $m) use ($newlines): string {
            preg_match_all('/\b(?:aria-label|placeholder|data-tip)\s*=\s*"([^"]*)"/', $m[0], $attrs);
            return "\x01" . implode("\x01", $attrs[1]) . "\x01" . $newlines($m);
        }, $html);
        foreach (explode("\n", $html) as $i => $line) {
            foreach (explode("\x01", $line) as $piece) {
                $out[] = [$i + 1, $piece];
            }
        }
        return $out;
    }

    /** $a['Layouts'] and ['Layouts' => ...] name data, not copy. */
    private static function isArrayKey(array $tokens, int $i): bool
    {
        $near = static function (int $step) use ($tokens, $i) {
            for ($j = $i + $step; isset($tokens[$j]); $j += $step) {
                if (!is_array($tokens[$j]) || !in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    return $tokens[$j];
                }
            }
            return null;
        };
        $next = $near(1);
        return (is_array($next) && $next[0] === T_DOUBLE_ARROW) || ($near(-1) === '[' && $next === ']');
    }

    /** Quoted strings of a script, comments and regex literals skipped. @return list<array{int, string}> */
    private static function jsStrings(string $source): array
    {
        $pattern = '~
              (?<comment> //[^\n]* | /\*.*?\*/ )
            | (?<string> \'(?:\\\\.|[^\'\\\\\n])*\' | "(?:\\\\.|[^"\\\\\n])*" | `(?:\\\\.|[^`\\\\])*` )
            | (?<regex> (?<=[=(,:\[!&|?{};]|return)\s*/(?:\\\\.|\[(?:\\\\.|[^\]\\\\\n])*\]|[^/\\\\\n\[*])(?:\\\\.|\[(?:\\\\.|[^\]\\\\\n])*\]|[^/\\\\\n\[])*/ )
        ~xs';
        preg_match_all($pattern, $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $out = [];
        foreach ($matches as $m) {
            if (($m['string'][1] ?? -1) >= 0 && $m['string'][0] !== '') {
                $out[] = [substr_count($source, "\n", 0, $m['string'][1]) + 1, substr($m['string'][0], 1, -1)];
            }
        }
        return $out;
    }

    public function testAOneWordLayoutLabelIsCaught(): void
    {
        $php = '<?php $a[\'Layouts\']; $b = [\'Layout\' => 1]; $name = \'Layout\'; ?><h2>Layouts</h2>';
        $caught = array_values(array_filter(array_column(self::phpStrings($php), 1), [self::class, 'userFacingOldNoun']));
        $this->assertSame(["'Layout'", 'Layouts'], $caught);
        foreach (['Layout', 'Layouts', "'Layouts'", 'Layout:'] as $label) {
            $this->assertTrue(self::userFacingOldNoun($label), $label);
        }
        foreach (['layout', "'layouts'", 'LayoutId', 'Map'] as $other) {
            $this->assertFalse(self::userFacingOldNoun($other), $other);
        }
    }
}
