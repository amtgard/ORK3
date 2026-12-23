<?php

require_once __DIR__ . '/tfpdf/tfpdf.php';
require_once __DIR__ . '/tfpdf/font/unifont/ttfonts.php';

/**
 * A kingdom's corpora as a finished PDF: cover, linked contents with page numbers,
 * bookmarks, running heads, and every provision and table with its indentation.
 *
 * Not in ork3/, so startup.php does not load it on every request: Corpora::pdf()
 * requires it. The library is committed rather than installed by Composer because
 * the site never loads Composer's autoloader. Measurements are in points.
 */
class CorporaPdf extends tFPDF
{
    private const LEFT  = 72;
    private const WIDE  = 468;   // Letter, one-inch margins
    private const TOP   = 84;
    private const FLOOR = 716;   // nothing prints below this but the footer
    private const STEP  = 24;    // one level of the outline
    private const SIZE  = 10.5;
    private const LEAD  = 14.5;

    /** @var array<string, int> cite => link */
    private array $anchors = [];
    /** @var list<array{text: string, level: int, link: int}> contents and bookmarks */
    private array $entries = [];
    /** @var array<int, string> page => what its running head names */
    private array $heads = [];
    private string $running  = '';
    /** @var array<string, float> */
    private array $widths    = [];
    private int $outlineRoot = 0;

    /**
     * @param list<array<string, mixed>> $nodes CorporaOutline nodes
     * @param array{kingdom: string, label: string, notes: list<string>, draft: bool, crest: ?string} $about
     */
    public static function render(array $nodes, array $about): string
    {
        $pdf = new self('P', 'pt', 'Letter');
        $pdf->build($nodes, $about);
        return $pdf->Output('S');
    }

    private function build(array $nodes, array $about): void
    {
        $name = $about['kingdom'] . ' Corpora ' . $about['label'];
        $this->SetTitle($name, true);
        $this->SetAuthor($about['kingdom'], true);
        $this->SetCreator('Amtgard Online Record Keeper', true);
        $this->SetAutoPageBreak(false);
        // tFPDF caches metrics by writing PHP files beside its fonts. Reading the fonts is
        // quick, so give it nowhere to write and tell it where they are instead.
        defined('_SYSTEM_TTFONTS') || define('_SYSTEM_TTFONTS', __DIR__ . '/tfpdf/font/unifont/');
        $this->fontpath = '';
        foreach (['' => 'PTSerif', 'B' => 'PTSerif-Bold', 'I' => 'PTSerif-Italic', 'BI' => 'PTSerif-BoldItalic'] as $style => $file) {
            $this->AddFont('Text', $style, $file . '.ttf', true);
        }
        $this->AddFont('Other', '', 'DejaVuSans.ttf', true);

        foreach ($nodes as $n) {
            $this->anchors[$n['cite']] = $this->AddLink();
            if (in_array($n['kind'], ['article', 'section'], true)) {
                $this->entries[] = ['text' => self::heading($n), 'level' => $n['kind'] === 'article' ? 0 : 1, 'link' => $this->anchors[$n['cite']]];
            }
        }
        $this->cover($about);
        $waiting = $this->contents();
        $first   = $this->page + 1;
        $this->body($nodes);
        $this->fillIn($waiting, $first, $name . ($about['draft'] ? ' (draft)' : ''), $about['notes'][count($about['notes']) - 1] ?? '');
    }

    /** 'Article II: Government', 'Section 3: Althings', 'Introduction' */
    private static function heading(array $n): string
    {
        $title = trim(CorporaOutline::plain((string) $n['text']));
        $name  = $n['marker'] === '' ? $n['cite'] : ucfirst($n['kind']) . ' ' . $n['marker'];
        return $title === '' || strcasecmp($title, $name) === 0 ? $name : $name . ': ' . $title;
    }

    // -- front ---------------------------------------------------------------

    private function cover(array $about): void
    {
        $this->AddPage();
        $y = 190;
        if ($about['crest'] !== null) {
            [$w, $h] = getimagesize($about['crest']);
            $k       = min(170 / $w, 170 / $h);
            $this->Image($about['crest'], (612 - $w * $k) / 2, $y, $w * $k, $h * $k, 'JPG');
            $y += $h * $k + 44;
        }
        foreach ([[$about['kingdom'], 'B', 28, 34], ['Corpora', '', 20, 30], [$about['label'], '', 14, 34]] as [$text, $style, $size, $lead]) {
            $y = $this->centered($text, $style, $size, $lead, $y);
        }
        $this->SetTextColor(90);
        foreach ($about['notes'] as $note) {
            $y = $this->centered($note, '', 10.5, 16, $y);
        }
        $this->SetTextColor(0);
    }

    private function centered(string $text, string $style, float $size, float $lead, float $y): float
    {
        foreach ($this->wrap([['s' => $text, 'style' => $style, 'link' => null]], self::WIDE, $size) as $line) {
            $this->setLine($line, self::LEFT + (self::WIDE - $line['w']) / 2, $y + $size, $size);
            $y += $lead;
        }
        return $y;
    }

    /** Draws the contents without page numbers, which are not known yet. @return list<array{page: int, y: float, right: float, link: int}> */
    private function contents(): array
    {
        if (!$this->entries) {
            return [];
        }
        $this->AddPage();
        $this->running = 'Contents';
        $y             = $this->centered('Contents', 'B', 16, 34, self::TOP - 8);
        $waiting       = [];
        foreach ($this->entries as $i => $e) {
            $x     = self::LEFT + 18 * $e['level'];
            $bold  = $e['level'] === 0 ? 'B' : '';
            $lines = $this->wrap([['s' => $e['text'], 'style' => $bold, 'link' => null]], self::WIDE - 18 * $e['level'] - 46, self::SIZE);
            $y    += $e['level'] === 0 && $i ? 6 : 0;
            if ($y + 15 * count($lines) + (($this->entries[$i + 1]['level'] ?? 0) > $e['level'] ? 15 : 0) > self::FLOOR) {
                $this->AddPage();
                $y = self::TOP;
            }
            foreach ($lines as $line) {
                $this->setLine($line, $x, $y + self::SIZE, self::SIZE);
                $this->Link(self::LEFT, $y, self::WIDE, 15, $e['link']);
                $y += 15;
            }
            $waiting[] = ['page' => $this->page, 'y' => $y - 15 + self::SIZE, 'right' => $x + $line['w'], 'link' => $e['link']];
        }
        return $waiting;
    }

    // -- body ----------------------------------------------------------------

    private function body(array $nodes): void
    {
        $this->running = '';
        $this->AddPage();
        $this->y = self::TOP;
        $article = '';
        foreach ($nodes as $i => $n) {
            $deeper = ($nodes[$i + 1]['depth'] ?? -1) > $n['depth'];
            if ($n['kind'] === 'article' || $n['kind'] === 'section') {
                $top     = $n['kind'] === 'article';
                $article = $top ? $n['cite'] : $article;
                $this->title($n, $top, $deeper, $top || $n['marker'] === '' ? self::heading($n) : ($article !== '' && $article !== $n['cite'] && $this->numbered($article) ? 'Article ' . $article . ', ' : '') . 'Section ' . $n['marker']);
                continue;
            }
            $x = self::LEFT + self::STEP * max(0, (int) $n['depth'] - ($n['marker'] === '' ? 2 : 1));
            $x = min($x, self::LEFT + self::WIDE - 180);
            if ($n['kind'] === 'table' && ($table = CorporaOutline::table((string) $n['text'])) !== null) {
                $this->table($table, $x, $n['cite']);
                continue;
            }
            $lines = $this->wrap($this->runs((string) $n['text']), self::LEFT + self::WIDE - $x, self::SIZE) ?: [['w' => 0.0, 'parts' => []]];
            $this->room(self::LEAD * ((count($lines) > 3 ? 2 : count($lines)) + ($deeper && count($lines) < 3 ? 1 : 0)));
            $this->SetLink($this->anchors[$n['cite']], $this->y - 4);
            if ($n['marker'] !== '') {
                $mark = $n['marker'] . '.';
                $this->setLine(['parts' => [['s' => $mark, 'style' => '', 'link' => null]]], $x - 6 - $this->width($mark, '', self::SIZE), $this->y + self::SIZE, self::SIZE);
            }
            foreach ($lines as $k => $line) {
                $this->room(self::LEAD * ($k === count($lines) - 2 ? 2 : 1));
                $this->setLine($line, $x, $this->y + self::SIZE, self::SIZE);
                $this->y += self::LEAD;
            }
            $this->y += 4;
        }
    }

    private function numbered(string $article): bool
    {
        return preg_match('/^[IVXLC]+$/', $article) === 1;
    }

    private function title(array $n, bool $top, bool $deeper, string $running): void
    {
        $size  = $top ? 16.0 : 12.0;
        $lead  = $top ? 21.0 : 16.0;
        $lines = $this->wrap([['s' => self::heading($n), 'style' => 'B', 'link' => null]], self::WIDE, $size);
        $gap   = $this->y > self::TOP ? ($top ? 22.0 : 12.0) : 0.0;
        // A heading stays with what follows it: for an article, its first section and a line or two.
        if ($this->y + $gap + $lead * count($lines) + ($deeper ? ($top ? 76 : 40) : 0) > self::FLOOR) {
            $this->running = $running;
            $this->turn();
            $gap = 0.0;
        }
        $this->running = $running;
        if ($this->y <= self::TOP) {
            $this->heads[$this->page] = $running;
        }
        $this->y += $gap;
        $this->SetLink($this->anchors[$n['cite']], max(0, $this->y - 6));
        foreach ($lines as $line) {
            $this->setLine($line, self::LEFT, $this->y + $size, $size);
            $this->y += $lead;
        }
        $this->y += $top ? 7 : 5;
    }

    private function room(float $height): void
    {
        if ($this->y + $height > self::FLOOR && $this->y > self::TOP) {
            $this->turn();
        }
    }

    private function turn(): void
    {
        $this->AddPage();
        $this->y = self::TOP;
    }

    /** The running head names whatever was open when the page began. */
    public function Header()
    {
        $this->heads[$this->page] = $this->running;
    }

    private function table(array $table, float $x, string $cite): void
    {
        $size = 9.0;
        $lead = 12.0;
        $rows = array_merge([$table['head']], $table['rows']);
        $runs = [];
        $want = $least = array_fill(0, count($table['head']), 14.0);
        foreach ($rows as $r => $cells) {
            foreach ($cells as $c => $text) {
                $runs[$r][$c] = $this->runs($text, $r === 0 ? 'B' : '');
                $all          = $this->wrap($runs[$r][$c], INF, $size);
                $want[$c]     = max($want[$c], $all[0]['w'] ?? 0);
                foreach ($this->words($runs[$r][$c], $size) as $w) {
                    $least[$c] = max($least[$c], $w['w']);
                }
            }
        }
        $pad  = 6.0;
        $room = self::LEFT + self::WIDE - $x - 2 * $pad * count($want);
        if (array_sum($want) > $room) {
            // Every column gets its longest word; what is left goes to the ones that want more.
            $spare = $room - array_sum($least);
            $more  = array_map(fn ($w, $l) => $w - $l, $want, $least);
            $want  = $spare > 0
                ? array_map(fn ($l, $m) => $l + $spare * $m / max(0.01, array_sum($more)), $least, $more)
                : array_map(fn ($l) => max(8.0, $l * $room / array_sum($least)), $least);
        }
        $boxes = [];
        foreach ($runs as $r => $cells) {
            $boxes[$r] = array_map(fn ($c, $w) => $this->wrap($c, $w + 0.01, $size), $cells, $want);
        }
        $tall = fn (array $box): float => $lead * max(1, ...array_map('count', $box)) + 7;
        $draw = function (array $box, bool $head) use ($want, $pad, $x, $size, $lead) {
            // A row longer than a page carries on over the next one.
            $deep = max(1, ...array_map('count', $box));
            for ($from = 0; $from < $deep; $from += $fit) {
                $fit = max(1, min($deep - $from, (int) floor((self::FLOOR - $this->y - 7) / $lead)));
                $at  = $x;
                foreach ($box as $c => $lines) {
                    $wide = $want[$c] + 2 * $pad;
                    $this->Rect($at, $this->y, $wide, $lead * $fit + 7, $head ? 'DF' : 'D');
                    foreach (array_slice($lines, $from, $fit) as $k => $line) {
                        $this->setLine($line, $at + $pad, $this->y + 3 + $size + $k * $lead, $size);
                    }
                    $at += $wide;
                }
                $this->y += $lead * $fit + 7;
                if ($from + $fit < $deep) {
                    $this->turn();
                }
            }
        };
        $this->SetDrawColor(170);
        $this->SetFillColor(238);
        $this->SetLineWidth(0.5);
        $this->room(min(240.0, $tall($boxes[0]) + (isset($boxes[1]) ? $tall($boxes[1]) : 0)));
        $this->SetLink($this->anchors[$cite], $this->y - 6);
        $draw($boxes[0], true);
        foreach (array_slice($boxes, 1) as $box) {
            if ($this->y + min($tall($box), 240) > self::FLOOR) {
                $this->turn();
                $draw($boxes[0], true);
            }
            $draw($box, false);
        }
        $this->y += 9;
    }

    // -- numbers, once every page exists ---------------------------------------

    private function fillIn(array $waiting, int $first, string $name, string $dated): void
    {
        $last = $this->page;
        $this->SetDrawColor(190);
        $this->SetLineWidth(0.5);
        foreach ($waiting as $w) {
            $this->back($w['page']);
            $number = (string) ($this->links[$w['link']][0]);
            $wide   = $this->width($number, '', self::SIZE);
            $right  = self::LEFT + self::WIDE;
            $this->setLine(['parts' => [['s' => $number, 'style' => '', 'link' => null]]], $right - $wide, $w['y'], self::SIZE);
            $dot  = $this->width('.', '', self::SIZE) * 2;
            $dots = (int) floor(($right - $wide - 8 - $w['right'] - 6) / $dot);
            for ($i = 1; $i <= $dots; $i++) {
                $this->SetTextColor(150);
                $this->Text($right - $wide - 8 - $i * $dot, $w['y'], '.');
                $this->SetTextColor(0);
            }
        }
        $this->SetTextColor(100);
        for ($p = 2; $p <= $last; $p++) {
            $this->back($p);
            $this->SetLineWidth(0.5);
            $this->_out('0.750 G 0.50 w');
            $this->Line(self::LEFT, 60, self::LEFT + self::WIDE, 60);
            $this->small($name, 'left', 52);
            $this->small($p < $first ? '' : ($this->heads[$p] ?? ''), 'right', 52);
            $this->small($dated, 'left', 746);
            $this->small('Page ' . $p . ' of ' . $last, 'right', 746);
        }
        $this->page = $last;
    }

    private function back(int $page): void
    {
        $this->page       = $page;
        $this->FontFamily = '';   // so the font is named again in this page's stream
    }

    private function small(string $text, string $side, float $y): void
    {
        $line = $this->wrap([['s' => $text, 'style' => '', 'link' => null]], INF, 8.5)[0] ?? null;
        if ($line === null) {
            return;
        }
        // Long names give way rather than run into each other.
        if ($line['w'] > 226) {
            $short = $text;
            while ($short !== '' && $this->width($short . '…', '', 8.5) > 226) {
                $short = mb_substr($short, 0, -1, 'UTF-8');
            }
            $line = $this->wrap([['s' => rtrim($short) . '…', 'style' => '', 'link' => null]], INF, 8.5)[0];
        }
        $this->setLine($line, $side === 'left' ? self::LEFT : self::LEFT + self::WIDE - $line['w'], $y, 8.5);
    }

    // -- text ------------------------------------------------------------------

    /**
     * Bold, italic, links and citations as styled runs. The same rules as bl_inline()
     * in _ballot_head.tpl.
     *
     * @return list<array{s: string, style: string, link: string|int|null}>
     */
    private function runs(string $text, string $base = ''): array
    {
        $text = preg_replace(['/[\x00-\x08\x0B-\x1F]/u', '/\s+/u'], ['', ' '], $text) ?? '';
        $text = preg_replace(
            ['/\[([^\]]+)\]\((https?:[^)\s]+)\)/u', '/\*\*(?=\S)(.+?)(?<=\S)\*\*(?!\*)/u', '/(?<!\*)\*(?=[^\s*])([^*]+?)(?<=\S)\*(?!\*)/u'],
            ["\x05$2\x06$1\x07", "\x01$1\x02", "\x03$1\x04"],
            $text
        ) ?? $text;
        $out  = [];
        $bold = $base === 'B' ? 1 : 0;
        $ital = 0;
        $link = null;
        foreach (preg_split('/([\x01-\x04\x07]|\x05[^\x06]*\x06)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $p) {
            switch ($p[0]) {
                case "\x01": $bold++;
                    break;
                case "\x02": $bold--;
                    break;
                case "\x03": $ital++;
                    break;
                case "\x04": $ital--;
                    break;
                case "\x05": $link = preg_replace('/[\x01-\x04]/', '', substr($p, 1, -1));
                    break;
                case "\x07": $link = null;
                    break;
                default:
                    $style = ($bold > 0 ? 'B' : '') . ($ital > 0 ? 'I' : '');
                    $bits  = $link !== null ? [$p] : preg_split('/(?<![\w.])([IVXLC]+\.\d+(?:\.[0-9a-z]+)*)\b/', $p, -1, PREG_SPLIT_DELIM_CAPTURE);
                    foreach ($bits as $k => $s) {
                        if ($s !== '') {
                            $out[] = ['s' => $s, 'style' => $style, 'link' => $k % 2 ? ($this->anchors[$s] ?? null) : $link];
                        }
                    }
            }
        }
        return $out;
    }

    /**
     * Words, each the pieces it is made of: a word can change style part way.
     *
     * @return list<array{w: float, space: float, parts: list<array>}>
     */
    private function words(array $runs, float $size): array
    {
        $words = [];
        $open  = false;
        foreach ($runs as $r) {
            foreach (preg_split('/( +)/', $r['s'], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $s) {
                if ($s[0] === ' ') {
                    if ($words) {
                        $words[count($words) - 1]['space'] = $this->width(' ', $r['style'], $size);
                    }
                    $open = false;
                    continue;
                }
                if (!$open) {
                    $words[] = ['w' => 0.0, 'space' => 0.0, 'parts' => []];
                    $open    = true;
                }
                $i                    = count($words) - 1;
                $w                    = $this->width($s, $r['style'], $size);
                $words[$i]['w']      += $w;
                $words[$i]['parts'][] = ['s' => $s, 'w' => $w] + $r;
            }
        }
        return $words;
    }

    /** @return list<array{w: float, parts: list<array>}> lines, each with its pieces placed from its left edge */
    private function wrap(array $runs, float $wide, float $size): array
    {
        $lines = [];
        $line  = ['w' => 0.0, 'parts' => []];
        $space = 0.0;
        foreach ($this->words($runs, $size) as $word) {
            if ($line['parts'] && $line['w'] + $space + $word['w'] > $wide) {
                $lines[] = $line;
                $line    = ['w' => 0.0, 'parts' => []];
                $space   = 0.0;
            }
            $at = $line['w'] + $space;
            foreach ($word['parts'] as $p) {
                // Wider than a whole line, such as a long address: break it where it must.
                while ($p['w'] > $wide - $at && $word['w'] > $wide && mb_strlen($p['s'], 'UTF-8') > 1) {
                    $fit = mb_strlen($p['s'], 'UTF-8');
                    while ($fit > ($at > 0 ? 0 : 1) && $this->width(mb_substr($p['s'], 0, $fit, 'UTF-8'), $p['style'], $size) > $wide - $at) {
                        $fit--;
                    }
                    if ($fit > 0) {
                        $head            = mb_substr($p['s'], 0, $fit, 'UTF-8');
                        $line['parts'][] = ['s' => $head, 'at' => $at, 'w' => $this->width($head, $p['style'], $size)] + $p;
                        $line['w']       = $wide;
                    }
                    $lines[] = $line;
                    $line    = ['w' => 0.0, 'parts' => []];
                    $at      = 0.0;
                    $p['s']  = mb_substr($p['s'], $fit, null, 'UTF-8');
                    $p['w']  = $this->width($p['s'], $p['style'], $size);
                }
                $line['parts'][] = ['at' => $at] + $p;
                $at             += $p['w'];
            }
            $line['w'] = $at;
            $space     = $word['space'];
        }
        if ($line['parts']) {
            $lines[] = $line;
        }
        return $lines;
    }

    private function setLine(array $line, float $x, float $y, float $size): void
    {
        foreach ($line['parts'] as $p) {
            $at = $x + ($p['at'] ?? 0);
            if ($p['link'] !== null) {
                $this->Link($at, $y - $size, $p['w'], $size + 3, $p['link']);
                $color = $this->TextColor;
                $flag  = $this->ColorFlag;
                $this->SetTextColor(40, 60, 140);
            }
            foreach ($this->pieces($p['s'], $p['style']) as [$family, $s]) {
                $this->SetFont($family, $family === 'Text' ? $p['style'] : '', $size);
                $this->Text($at, $y, $s);
                $at += $this->GetStringWidth($s);
            }
            if ($p['link'] !== null) {
                $this->TextColor = $color;
                $this->ColorFlag = $flag;
            }
        }
    }

    private function width(string $s, string $style, float $size): float
    {
        $key = $style . '|' . $s;
        if (!isset($this->widths[$key])) {
            $w = 0.0;
            foreach ($this->pieces($s, $style) as [$family, $bit]) {
                $this->SetFont($family, $family === 'Text' ? $style : '', 1000);
                $w += $this->GetStringWidth($bit);
            }
            $this->widths[$key] = $w / 1000;
        }
        return $this->widths[$key] * $size;
    }

    /** A character the text face lacks is set in one that has it, not dropped. @return list<array{string, string}> */
    private function pieces(string $s, string $style): array
    {
        if (preg_match('/^[\x20-\x7E]*$/', $s)) {
            return [['Text', $s]];
        }
        $cw  = $this->fonts['text' . $style]['cw'];
        $out = [];
        foreach (mb_str_split($s, 1, 'UTF-8') as $c) {
            $at     = 2 * mb_ord($c, 'UTF-8');
            $family = isset($cw[$at + 1]) && ($cw[$at] !== "\0" || $cw[$at + 1] !== "\0") ? 'Text' : 'Other';
            if ($out && $out[count($out) - 1][0] === $family) {
                $out[count($out) - 1][1] .= $c;
            } else {
                $out[] = [$family, $c];
            }
        }
        return $out;
    }

    // -- bookmarks and language --------------------------------------------------

    protected function _putresources()
    {
        parent::_putresources();
        if (!$this->entries) {
            return;
        }
        // Articles hold sections; a section with no article before it stands at the top.
        $rows = [];
        $open = null;
        foreach ($this->entries as $i => $e) {
            $parent   = $e['level'] === 0 ? null : $open;
            $rows[$i] = ['parent' => $parent, 'prev' => null, 'next' => null, 'kids' => []];
            $before   = $parent === null ? array_keys(array_filter($rows, fn ($r) => $r['parent'] === null)) : $rows[$parent]['kids'];
            $before   = array_values(array_diff($before, [$i]));
            if ($before) {
                $rows[$i]['prev']                          = $before[count($before) - 1];
                $rows[$before[count($before) - 1]]['next'] = $i;
            }
            if ($parent !== null) {
                $rows[$parent]['kids'][] = $i;
            } elseif ($e['level'] === 0) {
                $open = $i;
            }
        }
        $base = $this->n + 1;
        $root = $base + count($rows);
        foreach ($rows as $i => $r) {
            [$page, $y] = $this->links[$this->entries[$i]['link']];
            $this->_newobj();
            $this->_put('<</Title ' . $this->_textstring($this->entries[$i]['text']));
            $this->_put('/Parent ' . ($r['parent'] === null ? $root : $base + $r['parent']) . ' 0 R');
            foreach (['prev' => 'Prev', 'next' => 'Next'] as $k => $key) {
                if ($r[$k] !== null) {
                    $this->_put('/' . $key . ' ' . ($base + $r[$k]) . ' 0 R');
                }
            }
            if ($r['kids']) {
                $this->_put('/First ' . ($base + $r['kids'][0]) . ' 0 R /Last ' . ($base + $r['kids'][count($r['kids']) - 1]) . ' 0 R /Count -' . count($r['kids']));
            }
            $this->_put(sprintf('/Dest [%d 0 R /XYZ 0 %.2F null]>>', $this->PageInfo[$page]['n'], $this->hPt - $y * $this->k));
            $this->_put('endobj');
        }
        $top = array_keys(array_filter($rows, fn ($r) => $r['parent'] === null));
        $this->_newobj();
        $this->_put('<</Type /Outlines /First ' . ($base + $top[0]) . ' 0 R /Last ' . ($base + $top[count($top) - 1]) . ' 0 R /Count ' . count($top) . '>>');
        $this->_put('endobj');
        $this->outlineRoot = $root;
    }

    protected function _putcatalog()
    {
        parent::_putcatalog();
        $this->_put('/Lang (en-US) /ViewerPreferences <</DisplayDocTitle true>>');
        if ($this->outlineRoot) {
            $this->_put('/Outlines ' . $this->outlineRoot . ' 0 R /PageMode /UseOutlines');
        }
    }
}
