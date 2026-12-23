<?php

/**
 * The outline of a governing document (a kingdom's corpora), as pure functions:
 * read pasted text into numbered provisions, cite them, draft a change against
 * them, check the change, and apply passed changes to make the next version.
 * No database and no session: class.Corpora.php stores what this returns.
 *
 * A document is a flat list of nodes in reading order:
 *   cite   'II.2.6.a' — unique; prose with no number is '<parent> ¶n'
 *   marker 'II', '2', '6', 'a' — as printed ('' for prose)
 *   style  roman_upper | num | alpha | roman | '' (how the marker counts)
 *   depth  0 article, 1 section, 2+ items; prose sits one below its parent
 *   kind   article | section | item | para
 *   text   the words, exactly as published, typos included
 *
 * A change is ['op' => amend|strike|insert_after|insert_under, 'cite' => ...,
 * 'original' => the text quoted when it was drafted, 'text' => new words].
 */
class CorporaOutline
{
    public const OPS = ['amend', 'strike', 'insert_after', 'insert_under'];

    // -- reading -----------------------------------------------------------

    /** @return array{nodes: list<array<string, mixed>>, warnings: list<string>} */
    public static function parse(string $source): array
    {
        $nodes    = [];
        $warnings = [];
        $stack    = [];       // open item levels below the section: style, value, indent
        $article  = null;     // cite of the open article
        $section  = null;     // cite of the open section
        $blank    = true;
        $used     = [];

        $push = function (string $kind, string $cite, string $marker, string $style, int $depth, string $text) use (&$nodes, &$used, &$warnings) {
            $base = $cite;
            for ($n = 2; isset($used[$cite]); $n++) {
                $cite = $base . ' (' . $n . ')';
            }
            if ($cite !== $base && $kind !== 'para') {
                $warnings[] = 'The number ' . $base . ' appears more than once; the later one is listed as ' . $cite . '.';
            }
            $used[$cite] = true;
            $nodes[] = ['cite' => $cite, 'marker' => $marker, 'style' => $style, 'depth' => $depth, 'kind' => $kind, 'text' => $text];
        };

        $lines = preg_split('/\r\n|\r|\n/', $source);
        foreach ($lines as $at => $raw) {
            $line = str_replace("\xC2\xA0", ' ', $raw);
            if (trim($line) === '') {
                $blank = true;
                continue;
            }
            preg_match('/^[ \t]*/', $line, $m);
            $indent = strlen(str_replace("\t", '    ', $m[0]));
            $body   = trim($line);
            if (preg_match('/^(-{3,}|\*{3,}|_{3,})$/', $body)) {
                $blank = true;
                continue;
            }
            $heading = (bool) preg_match('/^#{1,6}\s+/', $body);
            $plain   = trim(preg_replace('/^#{1,6}\s+/', '', $body));
            $bare    = trim(str_replace('**', '', $plain));

            if (preg_match('/^Article\s+([IVXLC]+)\s*(?:[:.–—-]\s*)?(.*)$/iu', $bare, $m) && ($heading || self::looksLikeTitle($m[2]))) {
                $article = strtoupper($m[1]);
                $section = null;
                $stack   = [];
                $push('article', $article, $article, 'roman_upper', 0, trim($m[2]));
                $blank = true;
                continue;
            }
            if (preg_match('/^Appendix\s+([A-Z]?\d*)\s*(?:[:.–—-]\s*)?(.*)$/u', $bare, $m) && $m[1] !== '' && ($heading || self::looksLikeTitle($m[2]))) {
                $article = 'Appendix ' . $m[1];
                $section = $article;
                $stack   = [];
                $push('article', $article, '', '', 0, trim($m[2]));
                $blank = true;
                continue;
            }
            if ($article !== null && preg_match('/^Section\s+(\d+)\s*(?:[:.–—-]\s*)?(.*)$/iu', $bare, $m) && ($heading || self::looksLikeTitle($m[2]))) {
                $section = $article . '.' . (int) $m[1];
                $stack   = [];
                $push('section', $section, (string) (int) $m[1], 'num', 1, trim($m[2]));
                $blank = true;
                continue;
            }
            if ($heading) {
                // Front matter, contents, introduction: not part of the numbered text.
                if (preg_match('/^#{1,2}\s/', $body)) {
                    $article = null;
                    $section = null;
                    $stack   = [];
                }
                $blank = true;
                continue;
            }
            if ($article === null) {
                continue;
            }

            // Some sources print the whole path in front of each item.
            if (preg_match('/^(?:[-*•]\s+)?\*{0,2}((?:[IVXLC]+)(?:\.[0-9a-z]+){2,})\*{0,2}[:.]?\s*(?:[–—]\s*)?(.*)$/u', $plain, $m)
                && strpos($m[1], $article . '.') === 0) {
                $parts   = explode('.', $m[1]);
                $section = $parts[0] . '.' . $parts[1];
                $stack   = [];
                foreach (array_slice($parts, 2) as $i => $part) {
                    $style   = self::styleForLevel($part, $i);
                    $stack[] = ['style' => $style, 'value' => self::value($part, $style), 'indent' => $indent];
                }
                $push('item', $m[1], end($parts), end($stack)['style'], count($parts) - 1, self::cleanText($m[2]));
                $blank = false;
                continue;
            }

            if ($section !== null && preg_match('/^(?:[-*•]\s+)?\*{0,2}([0-9]{1,3}|[a-z]|[ivxl]{2,6})[.)]\*{0,2}(?:\s+|$)(?:[–—]\s*)?(.*)$/u', $plain, $m)) {
                $placed = self::place($stack, $m[1], $indent, $m[1] === 'i' && self::startsRoman($lines, $at));
                if ($placed !== null) {
                    [$stack, $gap] = $placed;
                    $cite = $section . '.' . implode('.', array_map(fn ($l) => self::marker($l['value'], $l['style']), $stack));
                    if ($gap) {
                        $warnings[] = 'The numbering skips ahead at ' . $cite . '.';
                    }
                    $push('item', $cite, $m[1], end($stack)['style'], count($stack) + 1, self::cleanText($m[2]));
                    $blank = false;
                    continue;
                }
            }

            $text = self::cleanText(preg_replace('/^[-*•]\s+/u', '', $plain));
            if ($text === '') {
                continue;
            }
            $last = count($nodes) - 1;
            if (!$blank && $last >= 0 && in_array($nodes[$last]['kind'], ['item', 'para'], true)) {
                // A line wrapped by the PDF it was copied from.
                $nodes[$last]['text'] = trim($nodes[$last]['text'] . ' ' . $text);
                continue;
            }
            $parent = $section ?? $article;
            $depth  = $section === null || $section === $article ? 1 : 2;
            if ($stack) {
                $parent .= '.' . implode('.', array_map(fn ($l) => self::marker($l['value'], $l['style']), $stack));
                $depth   = count($stack) + 2;
            }
            $n = 1;
            while (isset($used[$parent . ' ¶' . $n])) {
                $n++;
            }
            $push('para', $parent . ' ¶' . $n, '', '', $depth, $text);
            $blank = false;
        }

        return ['nodes' => $nodes, 'warnings' => $warnings];
    }

    /** A heading typed without a # is short and does not read as a sentence. */
    private static function looksLikeTitle(string $rest): bool
    {
        $rest = trim($rest);
        return strlen($rest) <= 110 && !preg_match('/[.;,]$/', $rest) && !preg_match('/^(of|and|or|as|in|subsection)\b/i', $rest);
    }

    /** Drops emphasis marks and an italic editor's note that is not part of the published text. */
    private static function cleanText(string $text): string
    {
        $text = preg_replace('/\s*\*\([^*]*\)\*\s*$/u', '', $text);
        $text = str_replace('**', '', $text);
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Where a marker belongs given the open levels: the next in an open list, or
     * the first of a list one deeper. 'i' is the ninth letter as well as roman one,
     * so an open lettered list that has reached h claims it unless it is indented
     * or the marker after it is 'ii' ($roman).
     *
     * @return array{0: list<array{style: string, value: int, indent: int}>, 1: bool}|null
     */
    private static function place(array $stack, string $marker, int $indent, bool $roman = false): ?array
    {
        $styles = ctype_digit($marker) ? ['num'] : [];
        if (!$roman && preg_match('/^[a-z]$/', $marker)) {
            $styles[] = 'alpha';
        }
        if (preg_match('/^[ivxl]+$/', $marker) && self::marker(self::value($marker, 'roman'), 'roman') === $marker) {
            $styles[] = 'roman';
        }

        for ($i = count($stack) - 1; $i >= 0; $i--) {
            foreach ($styles as $style) {
                if ($stack[$i]['style'] === $style && $stack[$i]['value'] + 1 === self::value($marker, $style) && $indent <= $stack[$i]['indent'] + 1) {
                    $open              = array_slice($stack, 0, $i + 1);
                    $open[$i]['value'] = self::value($marker, $style);
                    return [$open, false];
                }
            }
        }
        foreach (array_reverse($styles) as $style) {
            if (self::value($marker, $style) === 1) {
                $stack[] = ['style' => $style, 'value' => 1, 'indent' => $indent];
                return [$stack, false];
            }
        }
        for ($i = count($stack) - 1; $i >= 0; $i--) {
            foreach ($styles as $style) {
                if ($stack[$i]['style'] === $style && self::value($marker, $style) > $stack[$i]['value']) {
                    $open              = array_slice($stack, 0, $i + 1);
                    $open[$i]['value'] = self::value($marker, $style);
                    return [$open, true];
                }
            }
        }
        // A list that opens on something other than its first marker.
        if (!$stack && $styles) {
            return [[['style' => $styles[0], 'value' => self::value($marker, $styles[0]), 'indent' => $indent]], true];
        }
        return null;
    }

    /** Whether the 'i' on line $at is followed by 'ii' before any other single letter. */
    private static function startsRoman(array $lines, int $at): bool
    {
        for ($k = $at + 1; $k < count($lines); $k++) {
            if (preg_match('/^\s*(?:[-*•]\s+)?\*{0,2}([a-z]{1,4})[.)]/u', $lines[$k], $m)) {
                return $m[1] === 'ii';
            }
            if (preg_match('/^\s*#|^\s*(Article|Section|Appendix)\b/', $lines[$k])) {
                return false;
            }
        }
        return false;
    }

    private static function styleForLevel(string $part, int $level): string
    {
        if (ctype_digit($part)) {
            return 'num';
        }
        if (strlen($part) > 1) {
            return 'roman';
        }
        return $level === 1 || !preg_match('/^[ivx]$/', $part) ? 'alpha' : 'roman';
    }

    public static function value(string $marker, string $style): int
    {
        if ($style === 'num') {
            return (int) $marker;
        }
        if ($style === 'alpha') {
            return strlen($marker) === 1 ? ord($marker) - 96 : 26 + ord($marker[1]) - 96;
        }
        $map   = ['i' => 1, 'v' => 5, 'x' => 10, 'l' => 50, 'c' => 100];
        $total = 0;
        $chars = str_split(strtolower($marker));
        foreach ($chars as $i => $c) {
            $n      = $map[$c] ?? 0;
            $total += isset($chars[$i + 1]) && ($map[$chars[$i + 1]] ?? 0) > $n ? -$n : $n;
        }
        return $total;
    }

    public static function marker(int $value, string $style): string
    {
        if ($style === 'num') {
            return (string) $value;
        }
        if ($style === 'alpha') {
            return $value <= 26 ? chr(96 + $value) : 'a' . chr(96 + $value - 26);
        }
        $out = '';
        foreach ([100 => 'c', 90 => 'xc', 50 => 'l', 40 => 'xl', 10 => 'x', 9 => 'ix', 5 => 'v', 4 => 'iv', 1 => 'i'] as $n => $s) {
            while ($value >= $n) {
                $out   .= $s;
                $value -= $n;
            }
        }
        return $style === 'roman_upper' ? strtoupper($out) : $out;
    }

    // -- finding -----------------------------------------------------------

    /** @param list<array<string, mixed>> $nodes */
    public static function indexOf(array $nodes, string $cite): int
    {
        foreach ($nodes as $i => $n) {
            if ($n['cite'] === $cite) {
                return $i;
            }
        }
        return -1;
    }

    /** First index after $i that is not below it. */
    public static function endOf(array $nodes, int $i): int
    {
        $j = $i + 1;
        while ($j < count($nodes) && $nodes[$j]['depth'] > $nodes[$i]['depth']) {
            $j++;
        }
        return $j;
    }

    /** Index of the node's parent, or -1. */
    private static function parentOf(array $nodes, int $i): int
    {
        for ($j = $i - 1; $j >= 0; $j--) {
            if ($nodes[$j]['depth'] < $nodes[$i]['depth']) {
                return $j;
            }
        }
        return -1;
    }

    /** 'Article II, Section 2.6.a' from 'II.2.6.a', the way proposals introduce a citation. */
    public static function spelled(string $cite): string
    {
        if (!preg_match('/^([IVXLC]+)(?:\.(\d+))?(.*)$/u', $cite, $m)) {
            return $cite;
        }
        return 'Article ' . $m[1] . (($m[2] ?? '') !== '' ? ', Section ' . $m[2] : '') . ($m[3] ?? '');
    }

    // -- applying ----------------------------------------------------------

    /**
     * The document with the changes made and the numbering closed up. Every
     * change cites the ORIGINAL numbering, so order between them does not matter.
     *
     * @param  list<array<string, mixed>> $nodes
     * @param  list<array<string, mixed>> $changes
     * @return array{nodes: list<array<string, mixed>>, moved: array<string, string>, added: list<string>, errors: list<string>}
     */
    public static function apply(array $nodes, array $changes): array
    {
        $errors  = [];
        $drop    = [];
        $inserts = [];   // index => list of nodes to place before that index
        foreach ($changes as $c) {
            $i = self::indexOf($nodes, (string) ($c['cite'] ?? ''));
            if ($i < 0) {
                $errors[] = ($c['cite'] ?? 'A change') . ' is not in this version of the document.';
                continue;
            }
            $text = self::cleanInput((string) ($c['text'] ?? ''));
            switch ($c['op'] ?? '') {
                case 'amend':
                    $nodes[$i]['text']   = $text;
                    $nodes[$i]['change'] = 'amended';
                    break;
                case 'strike':
                    for ($j = $i, $end = self::endOf($nodes, $i); $j < $end; $j++) {
                        $drop[$j] = true;
                    }
                    break;
                case 'insert_after':
                    $inserts[self::endOf($nodes, $i)][] = ['like' => $i, 'depth' => $nodes[$i]['depth'], 'style' => $nodes[$i]['style'], 'kind' => $nodes[$i]['kind'], 'text' => $text];
                    break;
                case 'insert_under':
                    $inserts[self::endOf($nodes, $i)][] = ['under' => $i] + self::childShape($nodes, $i) + ['text' => $text];
                    break;
                default:
                    $errors[] = 'Unknown kind of change.';
            }
        }

        $out = [];
        for ($i = 0; $i <= count($nodes); $i++) {
            // A deeper insertion belongs to the item just closed, so it goes first.
            $here = $inserts[$i] ?? [];
            usort($here, fn ($a, $b) => $b['depth'] <=> $a['depth']);
            foreach ($here as $new) {
                $anchor = $new['like'] ?? $new['under'];
                if (isset($drop[$anchor]) && isset($new['under'])) {
                    $errors[] = 'Text was added under ' . $nodes[$anchor]['cite'] . ', which is also being struck.';
                    continue;
                }
                $out[] = ['cite' => '', 'marker' => '', 'style' => $new['style'], 'depth' => $new['depth'], 'kind' => $new['kind'], 'text' => $new['text'], 'change' => 'added', 'old' => ''];
            }
            if ($i < count($nodes)) {
                $out[] = $nodes[$i] + ['old' => $nodes[$i]['cite'], 'struck' => isset($drop[$i])];
            }
        }

        // Close up each list: a surviving item moves by the insertions and strikes
        // before it, so a hole the published text already had stays a hole.
        $moved = [];
        $added = [];
        $shift = [];     // depth => running shift of the list open at that depth
        $prev  = [];     // depth => number last given in it
        $path  = [];
        $final = [];
        foreach ($out as $n) {
            $d = $n['depth'];
            foreach ([&$shift, &$prev, &$path] as &$levels) {
                foreach (array_keys($levels) as $k) {
                    if ($k > $d) {
                        unset($levels[$k]);
                    }
                }
            }
            unset($levels);
            $under = '';
            for ($p = $d - 1; $p >= 0 && $under === ''; $p--) {
                $under = $path[$p] ?? '';
            }
            if ($n['struck'] ?? false) {
                if ($n['marker'] !== '' && $n['kind'] !== 'para') {
                    $shift[$d] = ($shift[$d] ?? 0) - 1;
                }
                continue;
            }
            if ($n['kind'] !== 'para' && $n['style'] !== '') {
                if (($n['change'] ?? '') === 'added') {
                    $value     = ($prev[$d] ?? 0) + 1;
                    $shift[$d] = ($shift[$d] ?? 0) + 1;
                } else {
                    $value = self::value(strtolower($n['marker']), $n['style'] === 'roman_upper' ? 'roman' : $n['style']) + ($shift[$d] ?? 0);
                }
                $prev[$d]    = $value;
                $n['marker'] = self::marker($value, $n['style']);
                $n['cite']   = $under === '' ? $n['marker'] : $under . '.' . $n['marker'];
            } elseif ($n['kind'] === 'para') {
                for ($p = 1; self::indexOf($final, $under . ' ¶' . $p) >= 0;) {
                    $p++;
                }
                $n['cite'] = $under . ' ¶' . $p;
            }
            if ($n['kind'] !== 'para') {
                $path[$d] = $n['cite'];
            }
            $old      = $n['old'];
            if (($n['change'] ?? '') === 'added') {
                $added[] = $n['cite'];
            } elseif ($old !== $n['cite'] && strpos($old, '(') === false) {
                $moved[$old] = $n['cite'];
            }
            unset($n['old'], $n['struck']);
            $final[] = $n;
        }

        return ['nodes' => $final, 'moved' => $moved, 'added' => $added, 'errors' => $errors];
    }

    /** Depth, style and kind of a new last child of node $i. */
    private static function childShape(array $nodes, int $i): array
    {
        for ($j = $i + 1, $end = self::endOf($nodes, $i); $j < $end; $j++) {
            if ($nodes[$j]['depth'] === $nodes[$i]['depth'] + 1 && $nodes[$j]['style'] !== '') {
                return ['depth' => $nodes[$j]['depth'], 'style' => $nodes[$j]['style'], 'kind' => $nodes[$j]['kind']];
            }
        }
        $styles = [0 => 'num', 1 => 'num', 2 => 'alpha', 3 => 'roman', 4 => 'num', 5 => 'alpha'];
        $depth  = $nodes[$i]['depth'];
        return ['depth' => $depth + 1, 'style' => $styles[$depth] ?? 'num', 'kind' => $depth === 0 ? 'section' : 'item'];
    }

    /** Typed text on one line: a provision is one paragraph. */
    public static function cleanInput(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    // -- describing --------------------------------------------------------

    /**
     * Each change as the agenda prints it: the current text, the editorial
     * instruction, the replacement, and a word-level comparison.
     *
     * @return list<array<string, mixed>>
     */
    public static function describe(array $nodes, array $changes): array
    {
        $out = [];
        foreach ($changes as $c) {
            $cite = (string) ($c['cite'] ?? '');
            $i    = self::indexOf($nodes, $cite);
            $node = $i >= 0 ? $nodes[$i] : null;
            $text = self::cleanInput((string) ($c['text'] ?? ''));
            $row  = [
                'op' => $c['op'] ?? '', 'cite' => $cite, 'spelled' => self::spelled($cite), 'marker' => $node['marker'] ?? '',
                'current' => $node['text'] ?? (string) ($c['original'] ?? ''), 'text' => $text, 'children' => [], 'new_cite' => '', 'diff' => [], 'instruction' => '',
            ];
            if ($node !== null) {
                $alone  = self::apply($nodes, [$c]);
                $parent = self::parentOf($nodes, $i);
                $sibs   = [];
                foreach ($alone['moved'] as $old => $new) {
                    $o = self::indexOf($nodes, $old);
                    if ($o >= 0 && $nodes[$o]['kind'] !== 'para' && $nodes[$o]['depth'] === ($c['op'] === 'insert_under' ? $node['depth'] + 1 : $node['depth']) && self::parentOf($nodes, $o) === $parent) {
                        $sibs[] = $nodes[$o]['marker'];
                    }
                }
                $range = $sibs ? (count($sibs) === 1 ? $sibs[0] : $sibs[0] . ' through ' . end($sibs)) : '';
                switch ($row['op']) {
                    case 'amend':
                        $row['instruction'] = 'Strike and replace ' . $cite . ' with:';
                        $row['diff']        = self::diff($node['text'], $text);
                        break;
                    case 'strike':
                        $row['instruction'] = 'STRIKE ' . $cite . ($range !== '' ? ' and RENUMBER the current ' . $range : '') . '.';
                        for ($j = $i + 1, $end = self::endOf($nodes, $i); $j < $end; $j++) {
                            $row['children'][] = ['cite' => $nodes[$j]['cite'], 'marker' => $nodes[$j]['marker'], 'depth' => $nodes[$j]['depth'] - $node['depth'], 'text' => $nodes[$j]['text']];
                        }
                        break;
                    default:
                        $row['new_cite']    = $alone['added'][0] ?? '';
                        $row['instruction'] = 'Add a new ' . $row['new_cite'] . ($range !== '' ? ' and RENUMBER the current ' . $range : '') . ':';
                }
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Word-level comparison: runs of ['t' => '=' | '-' | '+', 's' => words].
     *
     * @return list<array{t: string, s: string}>
     */
    public static function diff(string $a, string $b): array
    {
        $split = fn (string $s) => preg_split('/(\s+)/u', trim($s), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $x     = $split($a);
        $y     = $split($b);
        $head  = [];
        while ($x && $y && $x[0] === $y[0]) {
            $head[] = array_shift($x);
            array_shift($y);
        }
        $tail = [];
        while ($x && $y && end($x) === end($y)) {
            array_unshift($tail, array_pop($x));
            array_pop($y);
        }
        $ops = array_map(fn ($s) => ['=', $s], $head);
        $n   = count($x);
        $m   = count($y);
        if ($n * $m > 600000) {
            $ops[] = ['-', implode('', $x)];
            $ops[] = ['+', implode('', $y)];
        } else {
            $lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
            for ($i = $n - 1; $i >= 0; $i--) {
                for ($j = $m - 1; $j >= 0; $j--) {
                    $lcs[$i][$j] = $x[$i] === $y[$j] ? $lcs[$i + 1][$j + 1] + 1 : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
                }
            }
            for ($i = 0, $j = 0; $i < $n || $j < $m;) {
                if ($i < $n && $j < $m && $x[$i] === $y[$j]) {
                    $ops[] = ['=', $x[$i++]];
                    $j++;
                } elseif ($i < $n && ($j >= $m || $lcs[$i + 1][$j] >= $lcs[$i][$j + 1])) {
                    $ops[] = ['-', $x[$i++]];
                } else {
                    $ops[] = ['+', $y[$j++]];
                }
            }
        }
        foreach ($tail as $s) {
            $ops[] = ['=', $s];
        }

        // Only a space survives between two changed words: fold it in, so a reader
        // sees one phrase replaced by another instead of alternating words.
        $del  = '';
        $ins  = '';
        $runs = [];
        $add  = function (string $t, string $s) use (&$runs) {
            if ($s === '') {
                return;
            }
            $k = count($runs) - 1;
            if ($k >= 0 && $runs[$k]['t'] === $t) {
                $runs[$k]['s'] .= $s;
            } else {
                $runs[] = ['t' => $t, 's' => $s];
            }
        };
        $count = count($ops);
        foreach ($ops as $k => [$t, $s]) {
            if ($t === '-') {
                $del .= $s;
            } elseif ($t === '+') {
                $ins .= $s;
            } elseif (trim($s) === '' && ($del !== '' || $ins !== '') && $k + 1 < $count && $ops[$k + 1][0] !== '=') {
                $del .= $del !== '' ? $s : '';
                $ins .= $ins !== '' ? $s : '';
                if ($del === '' || $ins === '') {
                    // One-sided run: the space itself did not change.
                    $add('-', rtrim($del));
                    $add('+', rtrim($ins));
                    $add('=', $s);
                    $del = $ins = '';
                }
            } else {
                $add('-', $del);
                $add('+', $ins);
                $del = $ins = '';
                $add('=', $s);
            }
        }
        $add('-', $del);
        $add('+', $ins);
        return $runs;
    }

    // -- checking ----------------------------------------------------------

    /**
     * What a reviewer would raise. 'block' stops submission; 'warn' asks the
     * author to look; 'info' is worth knowing.
     *
     * @param  array<string, mixed> $meta title, rationale, impact
     * @return list<array{level: string, text: string}>
     */
    public static function check(array $nodes, array $changes, array $meta): array
    {
        $out = [];
        $say = function (string $level, string $text) use (&$out) {
            $out[] = ['level' => $level, 'text' => $text];
        };

        $title = trim((string) ($meta['title'] ?? ''));
        if ($title === '') {
            $say('block', 'Give the proposal a title.');
        } elseif (preg_match('/^(amend|change|update|revise)\s+(article|section|[IVX]+\.\d)|^[IVX]+\.\d/i', $title)) {
            $say('warn', 'The title names a citation. Say what will be true if it passes, so a voter knows what they are voting on.');
        }
        if (trim((string) ($meta['rationale'] ?? '')) === '') {
            $say('block', 'Explain why the change is needed.');
        }
        if (!in_array($meta['impact'] ?? '', ['low', 'medium', 'high'], true)) {
            $say('block', 'Choose an impact: low, medium or high.');
        }
        if (!$changes) {
            $say('block', 'Choose at least one provision to change.');
            return $out;
        }

        $articles = [];
        $seen     = [];
        $words    = '';
        foreach ($changes as $c) {
            $cite = (string) ($c['cite'] ?? '');
            $op   = (string) ($c['op'] ?? '');
            $i    = self::indexOf($nodes, $cite);
            if ($i < 0) {
                $say('block', $cite . ' is not in the current corpora. It may have been renumbered.');
                continue;
            }
            $node                                = $nodes[$i];
            $articles[strtok($cite, '. ')] = true;
            if (in_array($op, ['amend', 'strike'], true)) {
                if (isset($seen[$cite])) {
                    $say('block', $cite . ' is changed twice in this proposal.');
                }
                $seen[$cite] = true;
                if (self::cleanInput((string) ($c['original'] ?? '')) !== self::cleanInput($node['text'])) {
                    $say('block', $cite . ' has changed since this was drafted. Refresh the quote and check your wording still fits.');
                }
            }
            if ($op === 'strike') {
                $under = self::endOf($nodes, $i) - $i - 1;
                if ($under > 0) {
                    $say('warn', 'Striking ' . $cite . ' also removes the ' . $under . ' item' . ($under === 1 ? '' : 's') . ' under it.');
                }
                continue;
            }
            $text = self::cleanInput((string) ($c['text'] ?? ''));
            if ($text === '') {
                $say('block', $op === 'amend' ? 'Write the replacement for ' . $cite . ', or strike it instead.' : 'Write the text to add at ' . $cite . '.');
                continue;
            }
            $words .= ' ' . $text;
            if ($op === 'amend') {
                if ($text === self::cleanInput($node['text'])) {
                    $say('block', 'The replacement for ' . $cite . ' is the same as the current text.');
                    continue;
                }
                $flat = fn (string $s) => preg_replace('/[^a-z0-9]+/', '', strtolower($s));
                if ($flat($text) === $flat($node['text'])) {
                    $say('info', $cite . ' only changes punctuation, spacing or capitals. The committee may be able to correct that without a vote.');
                }
                $modal = self::modalShift($node['text'], $text);
                if ($modal !== '') {
                    $say('warn', $cite . ' ' . $modal . ' That changes how binding the rule is, so say so in the rationale.');
                }
                foreach (self::lookalikes($nodes, $i) as $twin) {
                    $say('warn', $twin . ' has nearly the same wording as ' . $cite . '. Should it change too?');
                }
            }
        }
        if (count($articles) > 1) {
            $say('warn', 'This touches ' . count($articles) . ' articles. If a voter could want one change and not another, split it: each proposal gets a single vote.');
        }
        if (preg_match_all('/\bwithin\s+(?:one|two|three|four|six)\s+(?:week|month|day)s?\b(?!\s*\()/i', $words, $m)) {
            $say('info', 'Write deadlines both ways, such as "within one week (7 calendar days)".');
        }

        $applied = self::apply($nodes, $changes);
        foreach ($applied['errors'] as $e) {
            $say('block', $e);
        }
        foreach (self::brokenReferences($nodes, $applied['moved'], array_keys($seen)) as $ref) {
            $say('warn', $ref);
        }
        return array_values(array_unique($out, SORT_REGULAR));
    }

    /** 'moves from "should" to "shall".' or ''. */
    private static function modalShift(string $old, string $new): string
    {
        $force = ['must' => 3, 'shall' => 3, 'required' => 3, 'should' => 2, 'encouraged' => 1, 'may' => 1];
        $count = function (string $s) use ($force) {
            preg_match_all('/\b(' . implode('|', array_keys($force)) . ')\b/i', $s, $m);
            return array_count_values(array_map('strtolower', $m[1]));
        };
        $a    = $count($old);
        $b    = $count($new);
        $lost = array_keys(array_filter($a, fn ($n, $w) => ($b[$w] ?? 0) < $n, ARRAY_FILTER_USE_BOTH));
        $won  = array_keys(array_filter($b, fn ($n, $w) => ($a[$w] ?? 0) < $n, ARRAY_FILTER_USE_BOTH));
        foreach ($lost as $l) {
            foreach ($won as $w) {
                if ($force[$l] !== $force[$w]) {
                    return 'moves from "' . $l . '" to "' . $w . '".';
                }
            }
        }
        return '';
    }

    /** Citations of up to three provisions worded almost like node $i. */
    private static function lookalikes(array $nodes, int $i): array
    {
        $text = strtolower($nodes[$i]['text']);
        $len  = strlen($text);
        if ($len < 40 || $len > 1500) {
            return [];
        }
        $found = [];
        foreach ($nodes as $j => $n) {
            $l = strlen($n['text']);
            if ($j === $i || $l < $len * 0.75 || $l > $len * 1.33) {
                continue;
            }
            similar_text($text, strtolower($n['text']), $pct);
            if ($pct >= 82) {
                $found[$n['cite']] = $pct;
            }
        }
        arsort($found);
        return array_slice(array_keys($found), 0, 3);
    }

    /** Citations written in a provision, as dotted paths: 'Article II Section 3' => 'II.3'. */
    public static function references(string $text): array
    {
        $refs = [];
        preg_match_all('/\bArticle\s+([IVXLC]+)\b(?:,?\s*(?:Section|§)\s*(\d+(?:\.\w+)*))?/', $text, $m, PREG_SET_ORDER);
        foreach ($m as $r) {
            $refs[] = $r[1] . (isset($r[2]) ? '.' . $r[2] : '');
        }
        preg_match_all('/\b([IVXLC]+(?:\.[0-9a-z]+){1,5})\b/', $text, $m);
        return array_values(array_unique(array_merge($refs, $m[1])));
    }

    /**
     * Provisions elsewhere that cite something this change renumbers or strikes.
     *
     * @param array<string, string> $moved old => new
     * @param list<string>          $touched
     */
    private static function brokenReferences(array $nodes, array $moved, array $touched): array
    {
        $out = [];
        foreach ($nodes as $n) {
            foreach (self::references($n['text']) as $ref) {
                if (isset($moved[$ref])) {
                    $out[] = $n['cite'] . ' refers to ' . $ref . ', which becomes ' . $moved[$ref] . '. Add a change to keep that reference right.';
                }
            }
            if (preg_match_all('/\bsubsections?\s+(\d+)\b/i', $n['text'], $m)) {
                $home = implode('.', array_slice(explode('.', $n['cite']), 0, 2));
                foreach ($m[1] as $num) {
                    if (isset($moved[$home . '.' . $num])) {
                        $out[] = $n['cite'] . ' refers to "subsection ' . $num . '", which becomes ' . $moved[$home . '.' . $num] . '. Add a change to keep that reference right.';
                    }
                }
            }
        }
        return array_slice(array_values(array_unique($out)), 0, 12);
    }
}
