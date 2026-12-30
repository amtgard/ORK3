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
 *   kind   article | section | item | para | table
 *   text   the words, exactly as published, typos included. One line, with
 *          **bold**, *italic* and [text](https://...) as its only markup. A
 *          table is its rows in pipes, so it is quoted and changed like any text
 *   was    only in a draft: the cite this had before it was renumbered, while
 *          references to the old number may still be waiting to follow it
 *
 * A change is ['op' => amend|strike|insert_after|insert_under, 'cite' => ...,
 * 'original' => the text quoted when it was drafted, 'text' => new words], plus an
 * optional 'by' naming its source when several proposals are applied together.
 */
class CorporaOutline
{
    public const OPS = ['amend', 'strike', 'insert_after', 'insert_under'];

    /** The marks text may carry: [words](address), **bold**, *italic*, in the order to read them. $1 is the words. */
    public const MARKUP = ['/\[([^\]]+)\]\((https?:[^)\s]+)\)/u', '/\*\*(?=\S)(.+?)(?<=\S)\*\*(?!\*)/u', '/(?<!\*)\*(?=[^\s*])([^*]+?)(?<=\S)\*(?!\*)/u'];

    /** Text without a number of its own. */
    public static function isLoose(string $kind): bool
    {
        return $kind === 'para' || $kind === 'table';
    }

    /** The published text can use a number twice; the later one is told apart as "I.2 (2)". */
    private static function unusedCite(string $base, array $used): string
    {
        $cite = $base;
        for ($n = 2; isset($used[$cite]); $n++) {
            $cite = $base . ' (' . $n . ')';
        }
        return $cite;
    }

    /** The first free "I.2 ¶1" or "I.2 Table 1" under a provision. */
    private static function looseCite(string $under, string $kind, array $used): string
    {
        $label = $under . ($kind === 'table' ? ' Table ' : ' ¶');
        $n     = 1;
        while (isset($used[$label . $n])) {
            $n++;
        }
        return $label . $n;
    }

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
            $cite = self::unusedCite($base, $used);
            if ($cite !== $base && $kind !== 'para') {
                $warnings[] = 'The number ' . $base . ' appears more than once; the later one is listed as ' . $cite . '.';
            }
            $used[$cite] = true;
            $nodes[] = ['cite' => $cite, 'marker' => $marker, 'style' => $style, 'depth' => $depth, 'kind' => $kind, 'text' => $text];
        };

        $lines = self::tidyLines(preg_split('/\r\n|\r|\n/', $source), $warnings);
        $cut   = [];          // editor's notes left out
        $rank  = 1;           // heading level the open article was typed at
        $left  = 0;           // lines passed over because no article was open
        $skip  = 0;           // last line of a table already read
        foreach ($lines as $at => $raw) {
            if ($at < $skip) {
                continue;
            }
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
            $level   = $heading ? strspn($body, '#') : 1;

            if ($article !== null && ($rows = self::tableAt($lines, $at)) !== null) {
                [$table, $skip] = $rows;
                [$parent, $depth] = self::openParent($article, $section, $stack);
                $push('table', self::looseCite($parent, 'table', $used), '', '', $depth, $table);
                $blank = true;
                continue;
            }

            if (preg_match('/^Article\s+([IVXLC]+)\s*(?:[:.–—-]\s*)?(.*)$/iu', $bare, $m) && ($heading || self::looksLikeTitle($m[2]))) {
                $article = strtoupper($m[1]);
                $section = null;
                $stack   = [];
                $rank    = $level;
                $push('article', $article, $article, 'roman_upper', 0, trim($m[2]));
                $blank = true;
                continue;
            }
            if (preg_match('/^Appendix\s+([A-Z]?\d*)\s*(?:[:.–—-]\s*)?(.*)$/u', $bare, $m) && $m[1] !== '' && ($heading || self::looksLikeTitle($m[2]))) {
                $article = 'Appendix ' . $m[1];
                $section = $article;
                $stack   = [];
                $rank    = $level;
                $push('article', $article, '', '', 0, trim($m[2]));
                $blank = true;
                continue;
            }
            if ($heading && preg_match('/^(Introduction|Preamble|Foreword|Front matter|Definitions|Glossary|Amendments)$/i', $bare)) {
                $article = ucfirst(strtolower($bare));
                $section = $article;
                $stack   = [];
                $rank    = $level;
                $push('article', $article, '', '', 0, '');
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
                // A heading of the article's own rank ends it: contents, a title page.
                if ($article === null || $level <= $rank) {
                    $article = null;
                    $section = null;
                    $stack   = [];
                    $blank   = true;
                    continue;
                }
                // A smaller one is a caption inside it.
                $plain = '**' . $bare . '**';
                $blank = true;
            }
            if ($article === null) {
                $left++;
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
                $push('item', $m[1], end($parts), end($stack)['style'], count($parts) - 1, self::cleanText($m[2], $cut));
                $blank = false;
                continue;
            }

            if ($section !== null && preg_match('/^(?:[-*•]\s+)?\*{0,2}([0-9]{1,3}|[a-z]{1,2}|[ivxl]{2,6})[.)]\*{0,2}(?:\s+|$)(?:[–—]\s*)?(.*)$/u', $plain, $m)) {
                $placed = self::place($stack, $m[1], $indent, $m[1] === 'i' && self::startsRoman($lines, $at));
                if ($placed !== null) {
                    [$stack, $gap] = $placed;
                    $cite = $section . '.' . implode('.', array_map(fn ($l) => self::marker($l['value'], $l['style']), $stack));
                    if (strlen($m[1]) === 2 && end($stack)['style'] === 'alpha' && !preg_match('/\.' . $m[1] . '$/', $cite)) {
                        $warnings[] = 'The item numbered ' . $m[1] . '. is listed as ' . $cite . '.';
                    }
                    if ($gap) {
                        $warnings[] = 'The numbering skips ahead at ' . $cite . '.';
                    }
                    $push('item', $cite, self::marker(end($stack)['value'], end($stack)['style']), end($stack)['style'], count($stack) + 1, self::cleanText($m[2], $cut));
                    $blank = false;
                    continue;
                }
            }

            $text = self::cleanText(preg_replace('/^[-*•]\s+/u', '', $plain), $cut);
            if ($text === '') {
                continue;
            }
            $last = count($nodes) - 1;
            if (!$blank && $last >= 0 && in_array($nodes[$last]['kind'], ['item', 'para'], true)) {
                // A line wrapped by the PDF it was copied from.
                $nodes[$last]['text'] = trim($nodes[$last]['text'] . ' ' . $text);
                continue;
            }
            [$parent, $depth] = self::openParent($article, $section, $stack);
            $push('para', self::looseCite($parent, 'para', $used), '', '', $depth, $text);
            $blank = $heading;
        }
        if ($cut) {
            array_unshift($warnings, 'Left out as editor\'s notes, being in italics and brackets at the end of a line: ' . implode(' ', array_unique($cut)) . ' Put back any that are part of the text.');
        }
        if ($left > 0 && $nodes) {
            $warnings[] = $left . ($left === 1 ? ' line' : ' lines') . ' outside any article, such as a title page or contents, ' . ($left === 1 ? 'was' : 'were') . ' left out.';
        }

        return ['nodes' => $nodes, 'warnings' => $warnings];
    }

    /**
     * Pasted text that may be only part of a document: some items, a section, a table.
     *
     * @return array{nodes: list<array<string, mixed>>, warnings: list<string>}
     */
    public static function fragment(string $source): array
    {
        $r = self::parse($source);
        if ($r['nodes']) {
            return $r;
        }
        // Borrow the headings it would sit under, then drop them again.
        preg_match('/^\W*([IVXLC]+)\.(\d+)\.\w/m', $source, $m);
        $article = '# Article ' . ($m[1] ?? 'I') . ": x\n";
        $has     = (bool) preg_match('/^\W*Section\s+\d+/mi', $source);
        $r       = self::parse($article . ($has ? '' : '## Section ' . ($m[2] ?? '1') . ": x\n") . "\n" . $source);
        return ['nodes' => array_slice($r['nodes'], $has ? 1 : 2), 'warnings' => $r['warnings']];
    }

    /** What unnumbered text or a table met now belongs to: its cite, and the depth just below it. */
    private static function openParent(string $article, ?string $section, array $stack): array
    {
        $parent = $section ?? $article;
        if (!$stack) {
            return [$parent, $section === null || $section === $article ? 1 : 2];
        }
        return [$parent . '.' . implode('.', array_map(fn ($l) => self::marker($l['value'], $l['style']), $stack)), count($stack) + 2];
    }

    /** Takes out what a PDF or a contents page leaves behind in copied text. */
    private static function tidyLines(array $lines, array &$warnings): array
    {
        $seen   = [];
        $starts = [];
        foreach ($lines as $i => $l) {
            $l = $lines[$i] = preg_replace('/^\s*(>\s*)+(?=\S)/', '', $l);
            $t = trim(str_replace("\xC2\xA0", ' ', $l));
            if (preg_match('/^(page\s+)?\d{1,4}(\s*(of|\/)\s*\d{1,4})?$/i', $t)) {
                $lines[$i] = null;
                continue;
            }
            if (preg_match('/^(?:#{1,6}\s+)?\**Article\s+I\b(?![VXLC])\W*(.*)$/i', $t, $m) && self::looksLikeTitle($m[1])) {
                $starts[] = $i;
            }
            if (strlen($t) > 8 && strlen($t) < 100 && substr_count($t, ' ') >= 2 && !preg_match('/^(\W*(Article|Section|Appendix)\b|\W{0,4}(\w{1,4}[.)]|[IVXLC]+\.\d)|\|)/i', $t)) {
                $seen[$t][] = $i;
            }
        }
        foreach ($seen as $t => $at) {
            if (count($at) >= 6) {
                foreach ($at as $i) {
                    $lines[$i] = null;
                }
                $warnings[] = 'Left out "' . $t . '", which repeats ' . count($at) . ' times like a page header.';
            }
        }
        // A contents page lists every article before the first item appears.
        if (count($starts) > 1) {
            $last = end($starts);
            $body = false;
            for ($i = $starts[0]; $i < $last; $i++) {
                $body = $body || preg_match('/^\W*(1|a|i)[.)]\s+\S/', (string) $lines[$i]);
            }
            if (!$body) {
                for ($i = $starts[0]; $i < $last; $i++) {
                    $lines[$i] = null;
                }
                $warnings[] = 'The contents page was left out.';
            }
        }
        return array_values(array_filter($lines, fn ($l) => $l !== null));
    }

    // -- tables ------------------------------------------------------------

    /**
     * A table starting at line $at, piped or tab-separated: its text, and the line after it.
     *
     * @return array{0: string, 1: int}|null
     */
    private static function tableAt(array $lines, int $at): ?array
    {
        $rows = [];
        $tabs = 0;
        for ($i = $at; $i < count($lines); $i++) {
            $t = trim(str_replace("\xC2\xA0", ' ', $lines[$i]), " \r\n");
            if ($t !== '' && $t[0] === '|') {
                $rows[] = $t;
                continue;
            }
            $n = substr_count(trim($t), "\t");
            if ($n < 1 || ($tabs && $n !== $tabs) || ($rows && !$tabs) || preg_match('/^\W{0,2}\w{1,4}[.)]\s*\t/', trim($t))) {
                break;
            }
            $tabs   = $n;
            $rows[] = '|' . implode('|', array_map(fn ($c) => str_replace('|', '\\|', trim($c)), explode("\t", trim($t)))) . '|';
        }
        $table = count($rows) > 1 ? self::table(implode("\n", $rows)) : null;
        return $table === null ? null : [self::tableText($table), $i];
    }

    /** @return array{head: list<string>, rows: list<list<string>>}|null null when the text is not a table */
    public static function table(string $text): ?array
    {
        $rows = [];
        foreach (preg_split('/\r\n|\r|\n/', trim($text)) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] !== '|') {
                return null;
            }
            $line  = preg_replace('/^\||(?<!\\\\)\|$/', '', $line);
            $cells = array_map(fn ($c) => trim(preg_replace('/\s+/u', ' ', str_replace('\\|', '|', $c))), preg_split('/(?<!\\\\)\|/', $line));
            if (!array_filter($cells, fn ($c) => !preg_match('/^:?-{2,}:?$/', $c))) {
                continue;
            }
            $rows[] = $cells;
        }
        if (!$rows) {
            return null;
        }
        $wide = max(array_map('count', $rows));
        $rows = array_map(fn ($r) => array_pad($r, $wide, ''), $rows);
        return ['head' => $rows[0], 'rows' => array_slice($rows, 1)];
    }

    /** @param array{head: list<string>, rows: list<list<string>>} $table */
    public static function tableText(array $table): string
    {
        $line = fn (array $cells) => '| ' . implode(' | ', array_map(fn ($c) => str_replace('|', '\\|', $c), $cells)) . ' |';
        return implode("\n", array_merge([$line($table['head']), '|' . str_repeat('---|', count($table['head']))], array_map($line, $table['rows'])));
    }

    /**
     * Two versions of a table, cell by cell. Rows are matched by their first cell.
     *
     * @return array{head: list<array>, rows: list<array{t: string, cells: list<array>}>}|null null when the columns differ in number
     */
    public static function tableDiff(string $a, string $b): ?array
    {
        $x = self::table($a);
        $y = self::table($b);
        if ($x === null || $y === null || count($x['head']) !== count($y['head'])) {
            return null;
        }
        $pair = fn (array $p, array $q) => array_map(fn ($c, $d) => self::diff($c, $d), $p, $q);
        $all  = fn (array $cells, string $t) => array_map(fn ($c) => $c === '' ? [] : [['t' => $t, 's' => $c]], $cells);
        $old  = [];
        foreach ($x['rows'] as $i => $row) {
            $old[$row[0]][] = $i;
        }
        $out  = [];
        $next = 0;
        foreach ($y['rows'] as $j => $row) {
            $i = null;
            foreach ($old[$row[0]] ?? [] as $k) {
                if ($k >= $next) {
                    $i = $k;
                    break;
                }
            }
            if ($i === null && isset($x['rows'][$next]) && count($x['rows']) === count($y['rows']) && $next === $j) {
                $i = $next;      // same place, first cell reworded
            }
            if ($i === null) {
                $out[] = ['t' => '+', 'cells' => $all($row, '+')];
                continue;
            }
            for (; $next < $i; $next++) {
                $out[] = ['t' => '-', 'cells' => $all($x['rows'][$next], '-')];
            }
            $out[] = ['t' => $x['rows'][$i] === $row ? '=' : '~', 'cells' => $pair($x['rows'][$i], $row)];
            $next  = $i + 1;
        }
        for (; $next < count($x['rows']); $next++) {
            $out[] = ['t' => '-', 'cells' => $all($x['rows'][$next], '-')];
        }
        return ['head' => $pair($x['head'], $y['head']), 'rows' => $out];
    }

    // -- text --------------------------------------------------------------

    /** The words alone, without bold, italic or link marks. */
    public static function plain(string $text): string
    {
        return preg_replace(self::MARKUP, '$1', $text) ?? '';
    }

    /** A heading typed without a # is short and does not read as a sentence. */
    private static function looksLikeTitle(string $rest): bool
    {
        $rest = trim($rest);
        return strlen($rest) <= 110 && !preg_match('/[.;,]$/', $rest) && !preg_match('/^(of|and|or|as|in|subsection)\b/i', $rest);
    }

    /** Drops emphasis marks and an italic editor's note that is not part of the published text. */
    private static function cleanText(string $text, array &$cut): string
    {
        if (preg_match('/\s*\*(\([^*]*\))\*\s*$/u', $text, $m)) {
            $cut[] = $m[1];
            $text  = substr($text, 0, -strlen($m[0]));
        }
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        // An odd mark is the other half of one that was around the number.
        return substr_count($text, '**') % 2 ? trim(str_replace('**', '', $text)) : $text;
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
        // Past z: aa, then bb or ab. Only right after the letter before it, so a short word is not taken for one.
        if (preg_match('/^(?:a[a-z]|([a-z])\1)$/', $marker) && array_filter($stack, fn ($l) => $l['style'] === 'alpha' && $l['value'] >= 26 && $l['value'] + 1 === self::value($marker, 'alpha'))) {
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

    /**
     * Indexes of everything under node $i. A list goes on past unnumbered text that
     * belongs higher up, so that text is passed over; nothing is under it.
     *
     * @return list<int>
     */
    public static function under(array $nodes, int $i): array
    {
        $out = [];
        if ($i < 0 || self::isLoose($nodes[$i]['kind'])) {
            return $out;
        }
        for ($j = $i + 1; $j < count($nodes); $j++) {
            if ($nodes[$j]['depth'] > $nodes[$i]['depth']) {
                $out[] = $j;
            } elseif (!self::isLoose($nodes[$j]['kind'])) {
                break;
            }
        }
        return $out;
    }

    /** The index just past node $i and everything under it. */
    private static function endOf(array $nodes, int $i): int
    {
        return max([$i, ...self::under($nodes, $i)]) + 1;
    }

    /** Index of the node's parent, or -1. */
    private static function parentOf(array $nodes, int $i): int
    {
        for ($j = $i - 1; $j >= 0; $j--) {
            if ($nodes[$j]['depth'] < $nodes[$i]['depth'] && !self::isLoose($nodes[$j]['kind'])) {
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

    // -- numbering and editing ---------------------------------------------

    /**
     * Provisions as an editor holds them, numbered and cited. Each gives kind,
     * depth, style and text; an item may pin its number with 'num', an unnumbered
     * part gives its name as 'label', and 'was' is carried through.
     * script/corpora-outline.js number() is the live twin of this.
     *
     * @return list<array<string, mixed>>
     */
    public static function number(array $blocks): array
    {
        $nodes = [];
        $path  = [];       // depth => cite of the last numbered node there
        $prev  = [];       // depth => its number
        $used  = [];
        $last  = -1;       // depth of the last numbered node
        foreach ($blocks as $b) {
            $kind  = in_array($b['kind'] ?? '', ['article', 'section', 'item', 'para', 'table'], true) ? $b['kind'] : 'para';
            $loose = self::isLoose($kind);
            $depth = $kind === 'article' ? 0 : ($kind === 'section' ? 1 : max($loose ? 1 : 2, min((int) ($b['depth'] ?? 2), max($last, $loose ? 0 : 1) + 1)));
            $under = '';
            for ($p = $depth - 1; $p >= 0 && $under === ''; $p--) {
                $under = $path[$p] ?? '';
            }
            $marker = $style = '';
            if ($loose) {
                $cite = self::looseCite($under, $kind, $used);
            } else {
                foreach (array_keys($path + $prev) as $k) {
                    if ($k > $depth) {
                        unset($path[$k], $prev[$k]);
                    }
                }
                $label = $kind === 'article' ? self::cleanInput((string) ($b['label'] ?? '')) : '';
                if ($label !== '') {
                    $cite = $label;
                } else {
                    $style        = $kind === 'article' ? 'roman_upper' : ($kind === 'section' ? 'num' : (in_array($b['style'] ?? '', ['num', 'alpha', 'roman'], true) ? $b['style'] : self::styleAt($depth)));
                    $value        = isset($b['num']) && (int) $b['num'] > 0 ? min(999, (int) $b['num']) : ($prev[$depth] ?? 0) + 1;
                    $prev[$depth] = $value;
                    $marker       = self::marker($value, $style);
                    $cite         = $under === '' ? $marker : $under . '.' . $marker;
                }
                $cite         = self::unusedCite($cite, $used);
                $path[$depth] = $cite;
                $last         = $depth;
            }
            $used[$cite] = true;
            $node        = ['cite' => $cite, 'marker' => $marker, 'style' => $style, 'depth' => $depth, 'kind' => $kind, 'text' => self::cleanInput((string) ($b['text'] ?? ''))];
            $was         = (string) ($b['was'] ?? '');
            if ($was !== '' && $was !== $cite) {
                $node['was'] = $was;
            }
            $nodes[] = $node;
        }
        return $nodes;
    }

    /** How lists are usually marked at a depth: 1. a. i. 1. a. */
    private static function styleAt(int $depth): string
    {
        return ['num', 'alpha', 'roman'][max(0, $depth - 2) % 3];
    }

    /** @return array<string, string> old cite => new cite, for what is still marked as renumbered */
    public static function renumbered(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $n) {
            if (isset($n['was'])) {
                $out[$n['was']] = $n['cite'];
            }
        }
        return $out;
    }

    /**
     * Rewrites written references so they follow provisions that moved.
     *
     * @param  array<string, string> $moved old => new
     * @param  list<int>             $keep  indexes of provisions to leave alone
     * @return array{nodes: list<array<string, mixed>>, changed: list<int>} indexes of the provisions rewritten
     */
    public static function followMoves(array $nodes, array $moved, array $keep = []): array
    {
        $changed = [];
        foreach ($moved ? array_diff_key($nodes, array_flip($keep)) : [] as $i => $n) {
            $home = self::home($n);
            $to   = array_diff_key($moved, array_flip(self::unsettled($n)));
            $text = preg_replace_callback('/\b(Article\s+)([IVXLC]+)(,?\s*(?:Section|§)\s*)(\d+(?:\.[0-9a-z]+)*)/u', function ($m) use ($to) {
                $new = $to[$m[2] . '.' . $m[4]] ?? '';
                if (strpos($new, '.') === false) {
                    return $m[0];
                }
                [$article, $rest] = explode('.', $new, 2);
                return $m[1] . $article . $m[3] . $rest;
            }, $n['text']);
            $text = preg_replace_callback('/\b(Article\s+)([IVXLC]+)\b(?!\.\d|,?\s*(?:Section|§)\s*\d)/u', fn ($m) => $m[1] . ($to[$m[2]] ?? $m[2]), $text);
            $text = preg_replace_callback('/(?<![\w.])[IVXLC]+\.\d+(?:\.[0-9a-z]+)*\b/u', fn ($m) => $to[$m[0]] ?? $m[0], $text);
            $text = preg_replace_callback('/\b(subsections?\s+)(\d+)\b/i', function ($m) use ($to, $home) {
                $new = $to[$home . '.' . $m[2]] ?? '';
                return $new === '' ? $m[0] : $m[1] . substr($new, strrpos($new, '.') + 1);
            }, $text);
            if ($text !== $n['text']) {
                $nodes[$i]['text'] = $text;
                $changed[]         = $i;
            }
        }
        return ['nodes' => $nodes, 'changed' => $changed];
    }

    /**
     * What an officer entering the document should look at, in reading order.
     *
     * @return list<array{index: int, cite: string, level: string, text: string}>
     */
    public static function problems(array $nodes): array
    {
        $out   = [];
        $say   = function (int $i, string $level, string $text) use (&$out, $nodes) {
            $out[] = ['index' => $i, 'cite' => $nodes[$i]['cite'], 'level' => $level, 'text' => $text];
        };
        $cites = array_flip(array_column($nodes, 'cite'));
        $moved = self::renumbered($nodes);
        $prev  = [];
        foreach ($nodes as $i => $n) {
            $d     = $n['depth'];
            $loose = self::isLoose($n['kind']);
            $text  = $n['text'];
            if (!$loose) {
                foreach (array_keys($prev) as $k) {
                    if ($k > $d) {
                        unset($prev[$k]);
                    }
                }
                if ($n['style'] !== '') {
                    $value = self::value(strtolower($n['marker']), $n['style'] === 'roman_upper' ? 'roman' : $n['style']);
                    [$style, $before] = $prev[$d] ?? [$n['style'], 0];
                    if (preg_match('/ \(\d+\)$/', $n['cite'])) {
                        $say($i, 'warn', 'This number is already used.');
                    } elseif ($style !== $n['style']) {
                        $say($i, 'warn', 'This list switches from one kind of numbering to another.');
                    } elseif ($value !== $before + 1) {
                        $say($i, 'info', $value > $before ? 'The numbering skips ahead here.' : 'The numbering goes back here.');
                    }
                    $prev[$d] = [$n['style'], $value];
                }
            }
            if ($text === '') {
                if ($n['kind'] !== 'article' || $n['marker'] !== '') {
                    $say($i, 'block', in_array($n['kind'], ['article', 'section'], true) ? 'Give this a title.' : 'This has no text.');
                }
                continue;
            }
            if (in_array($n['kind'], ['article', 'section'], true) && !self::under($nodes, $i)) {
                $say($i, 'info', 'Nothing is under this heading.');
            }
            $words = self::plain($text);
            if (preg_match('/\b(\w{2,})\s+\1\b/iu', $words, $m) && !in_array(strtolower($m[1]), ['that', 'had'], true)) {
                $say($i, 'info', 'It says "' . $m[0] . '".');
            }
            if ($n['kind'] !== 'table' && (preg_match('/(?<!\.)\.\.(?!\.)|,,|\s[,;.](?=\s|$)/', $words, $m))) {
                $say($i, 'info', 'Check the punctuation near "' . trim($m[0]) . '".');
            }
            if (substr_count($words, '(') > substr_count($words, ')')) {
                $say($i, 'info', 'A bracket is opened and not closed.');
            }
            foreach (self::references($text) as $ref) {
                if (isset($moved[$ref])) {
                    $say($i, 'moved', 'Refers to ' . $ref . ', which is now ' . $moved[$ref] . '.');
                } elseif (!isset($cites[$ref])) {
                    $say($i, 'warn', 'Refers to ' . $ref . ', which does not exist.');
                }
            }
            if (preg_match_all('/\bsubsections?\s+(\d+)\b/i', $text, $m)) {
                $home = self::home($n);
                foreach ($m[1] as $num) {
                    if (isset($moved[$home . '.' . $num])) {
                        $say($i, 'moved', 'Refers to subsection ' . $num . ', which is now ' . $moved[$home . '.' . $num] . '.');
                    }
                }
            }
        }
        return $out;
    }

    /**
     * How one version differs from an earlier one, in reading order. Provisions
     * that only moved or were renumbered are counted, not listed.
     *
     * @return array{changes: list<array<string, mixed>>, renumbered: int}
     */
    public static function compare(array $old, array $new): array
    {
        $byText = $byCite = [];
        foreach ($old as $i => $n) {
            $byText[$n['kind'] . "\n" . $n['text']][] = $i;
            $byCite[$n['cite']] = $i;
        }
        $match = [];
        $free  = array_fill_keys(array_keys($old), true);
        // Same words first, preferring the same number; then the same number; then close wording.
        foreach ([true, false] as $exact) {
            foreach ($new as $j => $n) {
                if (isset($match[$j])) {
                    continue;
                }
                foreach ($byText[$n['kind'] . "\n" . $n['text']] ?? [] as $i) {
                    if (isset($free[$i]) && (!$exact || $old[$i]['cite'] === $n['cite'])) {
                        $match[$j] = $i;
                        unset($free[$i]);
                        break;
                    }
                }
            }
        }
        $near = function (string $a, string $b): float {
            similar_text(substr($a, 0, 600), substr($b, 0, 600), $pct);
            return $pct;
        };
        foreach ($new as $j => $n) {
            $i = $byCite[$n['was'] ?? $n['cite']] ?? $byCite[$n['cite']] ?? -1;
            if (!isset($match[$j]) && $i >= 0 && isset($free[$i]) && $old[$i]['kind'] === $n['kind'] && $near($old[$i]['text'], $n['text']) >= 45) {
                $match[$j] = $i;
                unset($free[$i]);
            }
        }
        foreach ($new as $j => $n) {
            if (isset($match[$j]) || count($free) > 80) {
                continue;
            }
            foreach (array_keys($free) as $i) {
                if ($old[$i]['kind'] === $n['kind'] && $near($old[$i]['text'], $n['text']) >= 70) {
                    $match[$j] = $i;
                    unset($free[$i]);
                    break;
                }
            }
        }
        $out  = [];
        $away = 0;
        $gone = array_keys($free);
        $flush = function (int $before) use (&$gone, &$out, $old) {
            while ($gone && $gone[0] < $before) {
                $n     = $old[array_shift($gone)];
                $out[] = ['type' => 'removed', 'cite' => $n['cite'], 'text' => $n['text']];
            }
        };
        foreach ($new as $j => $n) {
            if (!isset($match[$j])) {
                $out[] = ['type' => 'added', 'cite' => $n['cite'], 'text' => $n['text']];
                continue;
            }
            $o = $old[$match[$j]];
            $flush($match[$j]);
            $away += $o['cite'] !== $n['cite'] ? 1 : 0;
            if ($o['text'] !== $n['text']) {
                $out[] = ['type' => 'changed', 'cite' => $n['cite'], 'was' => $o['cite']] + self::difference($o['text'], $n['text']);
            }
        }
        $flush(PHP_INT_MAX);
        return ['changes' => $out, 'renumbered' => $away];
    }

    /**
     * Whether an edit is one the committee may make without a vote. 'stop' says why
     * it is not; 'ask' says why it needs a reason on the record. Both '' for a typo.
     *
     * @return array{stop: string, ask: string}
     */
    public static function correction(string $old, string $new): array
    {
        $a = self::table($old);
        $b = self::table($new);
        if (($a === null) !== ($b === null) || ($a !== null && (count($a['head']) !== count($b['head']) || count($a['rows']) !== count($b['rows'])))) {
            return ['stop' => 'Adding or removing rows, columns or a table needs a proposal and a vote.', 'ask' => ''];
        }
        if ($a !== null) {
            $ask = '';
            foreach (array_merge([$a['head']], $a['rows']) as $r => $cells) {
                foreach ($cells as $c => $cell) {
                    $one = self::correction($cell, ($r === 0 ? $b['head'] : $b['rows'][$r - 1])[$c]);
                    if ($one['stop'] !== '') {
                        return $one;
                    }
                    $ask = $ask ?: $one['ask'];
                }
            }
            return ['stop' => '', 'ask' => $ask];
        }
        $words = function (string $s): array {
            preg_match_all("/[\\p{L}\\p{N}]+(?:['’][\\p{L}]+)*/u", mb_strtolower(self::plain($s)), $m);
            return $m[0];
        };
        $x = $words($old);
        $y = $words($new);
        // 'ineligible' is one or two letters from 'eligible'.
        foreach (array_diff($y, $x) as $v) {
            foreach (array_diff($x, $y) as $w) {
                foreach ([[$v, $w], [$w, $v]] as [$long, $short]) {
                    if (preg_match('/^(?:un|in|im|il|ir|non|dis|ex)(\p{L}{4,})$/u', $long, $m) && strlen($m[1]) < 200 && strlen($short) < 200 && levenshtein($m[1], $short) < min(2, levenshtein($long, $short))) {
                        return ['stop' => 'This changes "' . $w . '" to "' . $v . '", which reverses it. That needs a proposal and a vote.', 'ask' => ''];
                    }
                }
            }
        }
        if ($y === [] && $x !== []) {
            return ['stop' => 'Removing a provision needs a proposal and a vote.', 'ask' => ''];
        }
        // Words that carry the rule. The same ones must remain, the same number of times.
        $weight = '/^(\d.*|shall|must|may|should|will|can|cannot|required?|requires|encouraged|optional|not|no|non|never|none|nor|without|unless|except|only|all|any|each|every|both|either|or|and|more|less|least|most|minimum|maximum|before|after|until|within'
            . '|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|twenty|thirty|half|third|quarter|majority|unanimous|once|twice|first|second|days?|weeks?|months?|years?|terms?|reigns?'
            . '|monarch|regent|prime|minister|champion|reeves?|guildmasters?|senator|committee|althing|kingdom|provinces?|provincial|shire|barony|duchy|principality|baronet|baron|viscount|marquis|count|duke|archduke|lord|esquire|\w+n[\x27’]t)$/u';
        $carry  = fn (array $w) => array_count_values(array_values(preg_grep($weight, $w)));
        $p      = $carry($x);
        $q      = $carry($y);
        foreach ($p + $q as $w => $_) {
            $w = (string) $w;
            if (($p[$w] ?? 0) === ($q[$w] ?? 0)) {
                continue;
            }
            // "the the" said twice, or a misspelling of the word itself put right, is still a typo.
            $lost = ($p[$w] ?? 0) > ($q[$w] ?? 0);
            if ($lost && preg_match('/\b' . preg_quote($w, '/') . '\s+' . preg_quote($w, '/') . '\b/iu', self::plain($old))) {
                continue;
            }
            if (!$lost && !ctype_digit($w) && strlen($w) > 3) {
                foreach (array_diff($x, $y) as $bad) {
                    if (!preg_match($weight, $bad) && levenshtein((string) $bad, $w) <= 2) {
                        continue 2;
                    }
                }
            }
            return ['stop' => 'This changes "' . $w . '", which can change what the rule means. That needs a proposal and a vote.', 'ask' => ''];
        }
        // The same words in another order: "the Monarch appoints the Regent" turned round.
        $kept  = fn (array $w) => array_values(array_filter($w, fn ($s) => (array_count_values($x)[$s] ?? 0) === (array_count_values($y)[$s] ?? 0)));
        $orderX = $kept($x);
        $orderY = $kept($y);
        if (array_values(preg_grep($weight, $orderX)) !== array_values(preg_grep($weight, $orderY))) {
            return ['stop' => 'This puts words that carry the rule in a different order, which can change what it means. That needs a proposal and a vote.', 'ask' => ''];
        }
        if ($orderX !== $orderY) {
            return ['stop' => '', 'ask' => 'This changes the order of the words, not just a typo. Say why the meaning stays the same.'];
        }
        $gone = array_values(array_diff($x, $y));
        $came = array_values(array_diff($y, $x));
        foreach ($gone as $g => $w) {
            foreach ($came as $c => $v) {
                if (levenshtein(substr($w, 0, 200), substr($v, 0, 200)) <= max(1, min(3, intdiv(max(strlen($w), strlen($v)), 3)))) {
                    unset($gone[$g], $came[$c]);
                    break;
                }
            }
        }
        $small = ['a', 'an', 'the', 'of', 'to', 'in', 'on', 'is', 'are', 'be', 'by', 'for', 'at', 'as', 's'];
        if (array_diff($gone, $small) || array_diff($came, $small)) {
            return ['stop' => '', 'ask' => 'This changes the wording, not just a typo. Say why the meaning stays the same.'];
        }
        return ['stop' => '', 'ask' => ''];
    }

    // -- applying ----------------------------------------------------------

    /**
     * The document with the changes made and the numbering closed up. Every
     * change cites the ORIGINAL numbering, so order between them does not matter.
     *
     * With $track the result is the marked-up document: struck provisions stay in
     * place, and each changed node carries 'change', 'by', and what it 'was' and
     * said 'before'.
     *
     * @param  list<array<string, mixed>> $nodes
     * @param  list<array<string, mixed>> $changes
     * @return array{nodes: list<array<string, mixed>>, moved: array<string, string>, added: list<string>, errors: list<string>, struck: list<string>}
     */
    public static function apply(array $nodes, array $changes, bool $track = false): array
    {
        $by      = [];
        $errors  = [];
        $drop    = [];
        $inserts = [];   // index => list of nodes to place before that index
        foreach ($changes as $c) {
            $i = self::indexOf($nodes, (string) ($c['cite'] ?? ''));
            if ($i < 0) {
                $errors[] = ($c['cite'] ?? 'A change') . ' is not in this version of the document.';
                continue;
            }
            $text  = self::cleanInput((string) ($c['text'] ?? ''));
            $table = self::table($text) !== null;
            $loose = self::isLoose($nodes[$i]['kind']);
            $from  = ['by' => $c['by'] ?? null];
            switch ($c['op'] ?? '') {
                case 'amend':
                    if ($table && !$loose) {
                        $errors[] = $nodes[$i]['cite'] . ' cannot become a table. Add the table under it instead.';
                        break;
                    }
                    $nodes[$i]['before'] = $nodes[$i]['text'];
                    $nodes[$i]['text']   = $text;
                    $nodes[$i]['change'] = 'amended';
                    $nodes[$i]['by']     = $from['by'];
                    if ($loose) {
                        $nodes[$i]['kind'] = $table ? 'table' : 'para';
                    }
                    break;
                case 'strike':
                    foreach ([$i, ...self::under($nodes, $i)] as $j) {
                        $drop[$j] = true;
                        $by[$j]   = $from['by'];
                    }
                    break;
                case 'insert_after':
                    if ($nodes[$i]['kind'] === 'article' && $nodes[$i]['style'] === '' && !$table) {
                        $errors[] = 'A new article cannot follow ' . $nodes[$i]['cite'] . ', which has no number of its own. Add it after a numbered article.';
                        break;
                    }
                    if ($table && !$loose) {
                        // Directly below the words it follows, ahead of any items there.
                        $inserts[$i + 1][] = $from + ['under' => $i, 'depth' => $nodes[$i]['depth'] + 1, 'style' => '', 'kind' => 'table', 'text' => $text];
                        break;
                    }
                    $inserts[self::endOf($nodes, $i)][] = $from + ['like' => $i, 'depth' => $nodes[$i]['depth'], 'style' => $nodes[$i]['style'], 'kind' => $table ? 'table' : ($loose ? 'para' : $nodes[$i]['kind']), 'text' => $text];
                    break;
                case 'insert_under':
                    $inserts[self::endOf($nodes, $i)][] = $from + ['under' => $i, 'text' => $text] + ($table ? ['depth' => $nodes[$i]['depth'] + 1, 'style' => '', 'kind' => 'table'] : self::childShape($nodes, $i));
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
                if (isset($drop[self::parentOf($nodes, $anchor)])) {
                    $errors[] = 'Text was added after ' . $nodes[$anchor]['cite'] . ', inside ' . $nodes[self::parentOf($nodes, $anchor)]['cite'] . ', which is also being struck.';
                    continue;
                }
                $out[] = ['cite' => '', 'marker' => '', 'style' => $new['style'], 'depth' => $new['depth'], 'kind' => $new['kind'], 'text' => $new['text'], 'change' => 'added', 'by' => $new['by'], 'old' => ''];
            }
            if ($i < count($nodes)) {
                $out[] = $nodes[$i] + ['old' => $nodes[$i]['cite'], 'struck' => isset($drop[$i]), 'by' => $by[$i] ?? null];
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
        $gone  = [];
        $used  = [];
        $loose = [];     // parent => how much unnumbered text and how many tables it has
        foreach ($out as $n) {
            $d = $n['depth'];
            if (!self::isLoose($n['kind'])) {
                foreach ([&$shift, &$prev, &$path] as &$levels) {
                    foreach (array_keys($levels) as $k) {
                        if ($k > $d) {
                            unset($levels[$k]);
                        }
                    }
                }
                unset($levels);
            }
            $under = '';
            for ($p = $d - 1; $p >= 0 && $under === ''; $p--) {
                $under = $path[$p] ?? '';
            }
            if ($n['struck'] ?? false) {
                if ($n['marker'] !== '') {
                    $shift[$d] = ($shift[$d] ?? 0) - 1;
                }
                $gone[] = $n['old'];
                if ($track) {
                    $final[] = ['cite' => '', 'was' => $n['old'], 'change' => 'struck', 'text' => $n['before'] ?? $n['text']] + array_diff_key($n, ['old' => 1, 'struck' => 1]);
                }
                continue;
            }
            if ($n['style'] !== '') {
                if (($n['change'] ?? '') === 'added') {
                    $value     = ($prev[$d] ?? 0) + 1;
                    $shift[$d] = ($shift[$d] ?? 0) + 1;
                } else {
                    $value = self::value(strtolower($n['marker']), $n['style'] === 'roman_upper' ? 'roman' : $n['style']) + ($shift[$d] ?? 0);
                }
                $prev[$d]    = $value;
                $n['marker'] = self::marker($value, $n['style']);
                $n['cite']   = $under === '' ? $n['marker'] : $under . '.' . $n['marker'];
            } elseif (self::isLoose($n['kind'])) {
                $label     = $under . ($n['kind'] === 'table' ? ' Table ' : ' ¶');
                $n['cite'] = $label . ($loose[$label] = ($loose[$label] ?? 0) + 1);
            }
            if (!self::isLoose($n['kind'])) {
                $n['cite']        = self::unusedCite($n['cite'], $used);
                $used[$n['cite']] = true;
                $path[$d]         = $n['cite'];
            }
            $old      = $n['old'];
            if (($n['change'] ?? '') === 'added') {
                $added[] = $n['cite'];
            } elseif ($old !== $n['cite'] && strpos($old, '(') === false) {
                $moved[$old] = $n['cite'];
            }
            if ($track) {
                $n['was'] = $old;
            } else {
                unset($n['by'], $n['before']);
            }
            unset($n['old'], $n['struck']);
            $final[] = $n;
        }

        return ['nodes' => $final, 'moved' => $moved, 'added' => $added, 'errors' => $errors, 'struck' => $gone];
    }

    /** Depth, style and kind of a new last child of node $i. */
    private static function childShape(array $nodes, int $i): array
    {
        foreach (self::under($nodes, $i) as $j) {
            if ($nodes[$j]['depth'] === $nodes[$i]['depth'] + 1 && $nodes[$j]['style'] !== '') {
                return ['depth' => $nodes[$j]['depth'], 'style' => $nodes[$j]['style'], 'kind' => $nodes[$j]['kind']];
            }
        }
        $depth = $nodes[$i]['depth'];
        return ['depth' => $depth + 1, 'style' => self::styleAt($depth + 1), 'kind' => $depth === 0 ? 'section' : 'item'];
    }

    /** Typed text on one line, or a table with its rows squared up. */
    public static function cleanInput(string $text): string
    {
        $table = strpos(ltrim($text), '|') === 0 ? self::table($text) : null;
        if ($table !== null && (count($table['head']) > 1 || $table['rows'])) {
            return self::tableText($table);
        }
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
        if (!$nodes) {
            return array_map([self::class, 'describeQuoted'], array_values($changes));
        }
        $out = [];
        foreach ($changes as $c) {
            $cite = (string) ($c['cite'] ?? '');
            $i    = self::indexOf($nodes, $cite);
            $node = $i >= 0 ? $nodes[$i] : null;
            $text = self::cleanInput((string) ($c['text'] ?? ''));
            $row  = [
                'op' => $c['op'] ?? '', 'cite' => $cite, 'spelled' => self::spelled($cite), 'marker' => $node['marker'] ?? '',
                'current' => $node['text'] ?? (string) ($c['original'] ?? ''), 'text' => $text, 'children' => [], 'new_cite' => '', 'diff' => [], 'table' => null, 'instruction' => '',
            ];
            if ($node !== null) {
                $alone  = self::apply($nodes, [$c]);
                $parent = self::parentOf($nodes, $i);
                $sibs   = [];
                foreach ($alone['moved'] as $old => $new) {
                    $o = self::indexOf($nodes, $old);
                    if ($o >= 0 && $nodes[$o]['marker'] !== '' && $nodes[$o]['depth'] === ($c['op'] === 'insert_under' ? $node['depth'] + 1 : $node['depth']) && self::parentOf($nodes, $o) === $parent) {
                        $sibs[] = $nodes[$o]['marker'];
                    }
                }
                $range = $sibs ? (count($sibs) === 1 ? $sibs[0] : $sibs[0] . ' through ' . end($sibs)) : '';
                switch ($row['op']) {
                    case 'amend':
                        $row['instruction'] = 'Strike and replace ' . $cite . ' with:';
                        $row                = array_merge($row, self::difference($node['text'], $text));
                        break;
                    case 'strike':
                        $row['instruction'] = 'STRIKE ' . $cite . ($range !== '' ? ' and RENUMBER the current ' . $range : '') . '.';
                        foreach (self::under($nodes, $i) as $j) {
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

    /** A change described from the wording quoted in it, for a kingdom with no corpora on file. */
    private static function describeQuoted(array $c): array
    {
        $cite = trim((string) ($c['cite'] ?? ''));
        $old  = self::cleanInput((string) ($c['original'] ?? ''));
        $text = self::cleanInput((string) ($c['text'] ?? ''));
        $at   = $cite === '' ? '' : ' ' . $cite;
        $row  = ['op' => $c['op'] ?? '', 'cite' => $cite, 'spelled' => self::spelled($cite), 'marker' => '', 'current' => $old, 'text' => $text, 'children' => [], 'new_cite' => '', 'diff' => [], 'table' => null];
        if ($row['op'] === 'amend') {
            return self::difference($old, $text) + ['instruction' => 'Strike and replace' . $at . ' with:'] + $row;
        }
        return $row + ['instruction' => $row['op'] === 'strike' ? 'STRIKE' . $at . ':' : 'Add' . $at . ':'];
    }

    /**
     * Two texts compared for display: words, or cells when both are tables. Bold and
     * italic are left out unless they are all that changed.
     *
     * @return array{diff: list<array{t: string, s: string}>, table: array|null}
     */
    public static function difference(string $a, string $b): array
    {
        if (self::table($a) !== null || self::table($b) !== null) {
            $table = self::tableDiff($a, $b);
            return ['diff' => $table === null ? [['t' => '-', 's' => $a], ['t' => '+', 's' => $b]] : [], 'table' => $table];
        }
        $p = self::plain($a);
        $q = self::plain($b);
        return ['diff' => $p === $q ? self::diff($a, $b) : self::diff($p, $q), 'table' => null];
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
            if (!$nodes) {
                $old = self::cleanInput((string) ($c['original'] ?? ''));
                $new = self::cleanInput((string) ($c['text'] ?? ''));
                if (trim($cite) === '') {
                    $say('block', 'Say where in the corpora each change goes, such as Article II, Section 6.');
                }
                if ($old === '' && in_array($op, ['amend', 'strike'], true)) {
                    $say('block', 'Paste the current wording of ' . ($cite ?: 'the provision') . '.');
                } elseif ($new === '' && $op !== 'strike') {
                    $say('block', 'Write the new wording for ' . ($cite ?: 'the change') . '.');
                } elseif ($op === 'amend' && $old === $new) {
                    $say('block', 'The new wording for ' . $cite . ' is the same as the current wording.');
                } elseif ($op === 'amend' && ($modal = self::modalShift($old, $new)) !== '') {
                    $say('warn', $cite . ' ' . $modal);
                }
                $words .= ' ' . $new;
                continue;
            }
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
            } elseif (!self::sameAnchor($nodes, $i, (string) ($c['original'] ?? ''))) {
                $say('block', $cite . ' is not the provision this was written to follow. The corpora may have been renumbered. Remove this change and add it again in the right place.');
            }
            if ($op === 'strike') {
                $under = count(self::under($nodes, $i));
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
                    $say('warn', $cite . ' ' . $modal);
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

        if (!$nodes) {
            return array_values(array_unique($out, SORT_REGULAR));
        }
        $applied = self::apply($nodes, $changes, true);
        foreach ($applied['errors'] as $e) {
            $say('block', $e);
        }
        foreach (array_slice(self::brokenReferences($applied['nodes'], $applied['moved'], $applied['struck']), 0, 12) as $ref) {
            $say($ref['kind'] === 'moves' ? 'info' : 'warn', $ref['text']);
        }
        return array_values(array_unique($out, SORT_REGULAR));
    }

    /**
     * Whether node $i is still the provision an addition was placed by. It may have
     * been reworded; it may not be a different one that took over its number.
     */
    public static function sameAnchor(array $nodes, int $i, string $original): bool
    {
        $was = self::cleanInput($original);
        $now = self::cleanInput($nodes[$i]['text']);
        if ($was === '' || $was === $now) {
            return true;
        }
        if (in_array($was, array_column($nodes, 'text'), true)) {
            return false;
        }
        similar_text(substr($was, 0, 600), substr($now, 0, 600), $pct);
        return $pct >= 60;
    }

    /** What to say, after the cite, when "should" becomes "shall" or the like; or ''. */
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
                    return 'moves from "' . $l . '" to "' . $w . '". That changes how binding the rule is, so say so in the rationale.';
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
        preg_match_all('/(?<![\w.])([IVXLC]+\.\d+(?:\.[0-9a-z]+)*)\b/', $text, $m);
        return array_values(array_unique(array_merge($refs, $m[1])));
    }

    /** The cites a provision refers to, with "subsection 2" read as one of its own section's. */
    private static function targets(string $text, string $home): array
    {
        preg_match_all('/\bsubsections?\s+(\d+)\b/i', $text, $m);
        return array_merge(self::references($text), array_map(fn ($n) => $home . '.' . $n, $m[1]));
    }

    /** The section a provision was in under the numbering its references use. */
    private static function home(array $node): string
    {
        return implode('.', array_slice(explode('.', ($node['was'] ?? '') ?: $node['cite']), 0, 2));
    }

    /**
     * References that wording written for a vote brings in. Its author may have meant
     * the old number or the new one, so nothing rewrites them.
     */
    private static function unsettled(array $node): array
    {
        if (!in_array($node['change'] ?? '', ['amended', 'added'], true)) {
            return [];
        }
        $home = self::home($node);
        return array_diff(self::targets($node['text'], $home), self::targets($node['before'] ?? '', $home));
    }

    /**
     * References to something a change renumbers ('moves'), strikes ('struck'), or
     * that may mean the old number or the new one ('unsure').
     *
     * @param  list<array<string, mixed>> $nodes tracked nodes: the document with the change made
     * @param  array<string, string>      $moved old => new
     * @param  list<string>               $struck
     * @return list<array{kind: string, text: string}>
     */
    public static function brokenReferences(array $nodes, array $moved, array $struck): array
    {
        $out = [];
        foreach ($nodes as $n) {
            if (($n['change'] ?? '') === 'struck') {
                continue;
            }
            $at     = ($n['was'] ?? '') ?: $n['cite'];
            $home   = self::home($n);
            $unsure = self::unsettled($n);
            foreach (array_unique(self::targets($n['text'], $home)) as $ref) {
                $said = $at . ' refers to ' . (in_array($ref, self::references($n['text']), true) ? $ref : '"subsection ' . substr($ref, strrpos($ref, '.') + 1) . '"');
                if (isset($moved[$ref])) {
                    $out[] = in_array($ref, $unsure, true)
                        ? ['kind' => 'unsure', 'text' => $said . ' in its new wording, and ' . $ref . ' becomes ' . $moved[$ref] . '. Check that the number is the one you mean.']
                        : ['kind' => 'moves', 'text' => $said . ', which becomes ' . $moved[$ref] . '. That reference is updated when the change is written in.'];
                } elseif (in_array($ref, $struck, true)) {
                    $out[] = ['kind' => 'struck', 'text' => $said . ', which is struck. That reference needs changing too.'];
                }
            }
        }
        return array_values(array_unique($out, SORT_REGULAR));
    }
}
