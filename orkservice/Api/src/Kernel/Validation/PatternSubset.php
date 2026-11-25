<?php

declare(strict_types=1);

namespace Ork\Api\Kernel\Validation;

/**
 * The subset of regular-expression syntax on which PCRE (the server) and
 * ECMA-262 (browser clients, generated SDKs) agree. Request schemas may only
 * use `pattern` values that pass violation(); the spec linter (F-19) calls the
 * same method. No I/O, no framework dependencies.
 *
 * Rejected: \\d \\w \\s \\b (and negations) and "." (Unicode-aware under /u, ASCII in ECMA-262: write
 * [0-9], [A-Za-z0-9_] ...), nested unbounded quantifiers such as (a+)+, lookbehind, possessive quantifiers, atomic groups, inline flags,
 * named groups, \A \z \Z \G, \K \R \X \h \H \N \V \v \e \a \Q \E \p \P \u \g \k,
 * POSIX classes, a leading "]" inside a class and the "{,n}" quantifier.
 */
final class PatternSubset
{
    private const DELIMITER = "\x01";

    /** @return string|null null when the pattern is inside the subset, else the reason */
    public static function violation(string $pattern): ?string
    {
        if ($pattern === '') {
            return null;
        }
        if (strpos($pattern, self::DELIMITER) !== false) {
            return 'contains a control character';
        }
        if (preg_match('//u', $pattern) !== 1) {
            return 'is not valid UTF-8';
        }
        $n = strlen($pattern);
        $inClass = false;
        $lastQuant = false;
        $groups = []; // stack: does the open group's body contain a quantifier
        $closedHadQuant = false; // the group just closed contained a quantifier
        $i = 0;
        while ($i < $n) {
            $c = $pattern[$i];
            if ($c === '\\') {
                if ($i + 1 >= $n) {
                    return 'ends with a lone backslash';
                }
                $e = $pattern[$i + 1];
                if (ctype_alpha($e)) {
                    if (strpos('dDwWsSbB', $e) !== false) {
                        return 'uses \\' . $e . ', which is Unicode-aware under PCRE /u but ASCII in ECMA-262; write an explicit class such as [0-9] or [A-Za-z0-9_]';
                    }
                    if (strpos('tnrf', $e) !== false) {
                        $i += 2;
                    } elseif ($e === 'x') {
                        if (preg_match('/\G[0-9A-Fa-f]{2}/', $pattern, $m, 0, $i + 2) !== 1) {
                            return 'uses \\x without two hex digits';
                        }
                        $i += 4;
                    } elseif ($e === 'c') {
                        if ($i + 2 >= $n || !ctype_alpha($pattern[$i + 2])) {
                            return 'uses \\c without a letter';
                        }
                        $i += 3;
                    } else {
                        return 'uses the escape \\' . $e . ', which PCRE and ECMA-262 treat differently';
                    }
                } else {
                    $i += 2;
                }
                $lastQuant = false;
                $closedHadQuant = false;
                continue;
            }
            if ($inClass) {
                if ($c === '[' && $i + 1 < $n && $pattern[$i + 1] === ':') {
                    return 'uses a POSIX character class';
                }
                if ($c === ']') {
                    $inClass = false;
                    $closedHadQuant = false;
                }
                $i++;
                continue;
            }
            if ($c === '[') {
                $inClass = true;
                $closedHadQuant = false;
                $i++;
                if ($i < $n && $pattern[$i] === '^') {
                    $i++;
                }
                if ($i < $n && $pattern[$i] === ']') {
                    return 'has an empty or "]"-leading character class';
                }
                $lastQuant = false;
                continue;
            }
            if ($c === '(') {
                if ($i + 1 < $n && $pattern[$i + 1] === '?') {
                    $rest = substr($pattern, $i + 2, 2);
                    if (strncmp($rest, '<=', 2) === 0 || strncmp($rest, '<!', 2) === 0) {
                        return 'uses lookbehind';
                    }
                    $k = $rest[0] ?? '';
                    if ($k === ':' || $k === '=' || $k === '!') {
                        $i += 3;
                        $lastQuant = false;
                        $closedHadQuant = false;
                        $groups[] = false;
                        continue;
                    }
                    return 'uses a group form other than (?: (?= (?!';
                }
                $i++;
                $lastQuant = false;
                $closedHadQuant = false;
                $groups[] = false;
                continue;
            }
            if ($c === ')') {
                $closedHadQuant = $groups !== [] ? array_pop($groups) : false;
                if ($closedHadQuant && $groups !== []) {
                    $groups[count($groups) - 1] = true;
                }
                $lastQuant = false;
                $i++;
                continue;
            }
            if ($c === '.') {
                return 'uses ".", whose line-terminator and Unicode behaviour differs between PCRE and ECMA-262; use [^\\n] or an explicit class';
            }
            if ($c === '*' || $c === '+' || $c === '?') {
                if ($lastQuant) {
                    if ($c === '+') {
                        return 'uses a possessive quantifier';
                    }
                    if ($c === '?') {
                        $lastQuant = false; // lazy
                        $i++;
                        continue;
                    }
                }
                if ($closedHadQuant && $c !== '?') {
                    return 'quantifies a group that already contains a quantifier (nested quantifiers)';
                }
                $closedHadQuant = false;
                if ($groups !== []) {
                    $groups[count($groups) - 1] = true;
                }
                $lastQuant = true;
                $i++;
                continue;
            }
            if ($c === '{') {
                if (preg_match('/\G\{(\d+)(,(\d*))?\}/', $pattern, $m, 0, $i) === 1) {
                    $i += strlen($m[0]);
                    if ($closedHadQuant && isset($m[2]) && ($m[3] ?? '') === '') {
                        return 'quantifies a group that already contains a quantifier (nested quantifiers)';
                    }
                    $closedHadQuant = false;
                    if ($groups !== []) {
                        $groups[count($groups) - 1] = true;
                    }
                    $lastQuant = true;
                    continue;
                }
                if (preg_match('/\G\{,/', $pattern, $m, 0, $i) === 1) {
                    return 'uses the {,n} quantifier';
                }
            }
            $lastQuant = false;
            $closedHadQuant = false;
            $i++;
        }
        if ($inClass) {
            return 'has an unterminated character class';
        }
        if (@preg_match(self::toPcre($pattern), '') === false) {
            return 'does not compile';
        }
        return null;
    }

    public static function isSubset(string $pattern): bool
    {
        return self::violation($pattern) === null;
    }

    /** ECMA semantics: unanchored search, "$" never matches before a trailing newline, code-point aware. */
    public static function toPcre(string $pattern): string
    {
        return self::DELIMITER . $pattern . self::DELIMITER . 'uD';
    }

    /** True when $value matches. A value that is not valid UTF-8 never matches. */
    public static function matches(string $pattern, string $value): bool
    {
        return @preg_match(self::toPcre($pattern), $value) === 1;
    }
}
