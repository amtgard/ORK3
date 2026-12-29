<?php

/**
 * The crosstabs explorer's table: one question down the side, one or two
 * splits across the top (Survey/crosstabs/{id}, managers only).
 *
 * Everything here but the saved group sets is PURE: SurveyReport::crosstab()
 * fetches the answers and the groups and hands them to build().
 *
 * Small groups follow the results page's rule (SurveyReport::MIN_CELL and
 * crosstabGroups()), extended to a table that shows subtotals: a hidden
 * column must not be recoverable from any total beside it (columns()).
 */
class SurveyCrosstab
{
    /** Question types with something to tabulate; free text has nothing. */
    public const TYPES = ['single', 'dropdown', 'yesno', 'multi', 'rating', 'nps', 'matrix', 'ranking', 'pairwise', 'number', 'date'];

    public const MAX_SPLITS = 2;

    /** Widest table served; past this nobody can read it. */
    public const MAX_COLUMNS = 120;

    public const MAX_SETS = 50;
    public const MAX_SET_NAME = 80;

    private $db;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // -----------------------------------------------------------------------
    // Request
    // -----------------------------------------------------------------------

    /**
     * PURE. Canonical request from untrusted input. A split is a player split
     * (SurveyPlayerSplit::normalize()) or {by:'question',question_id}. A split
     * repeated, or by the tabulated question itself, says nothing and is dropped.
     *
     * @return array{question_id:int,splits:list<array>,filters:array}
     */
    public static function normalize($raw): array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        $raw = is_array($raw) ? $raw : [];
        $qid = max(0, (int)(is_scalar($raw['question_id'] ?? null) ? $raw['question_id'] : 0));

        // The results page's own split keys mean nothing here.
        $filters = SurveyReport::clientFilters($raw['filters'] ?? []);
        $filters['crosstab_question_id'] = null;
        $filters['player_split'] = null;

        $splits = [];
        foreach (is_array($raw['splits'] ?? null) ? $raw['splits'] : [] as $s) {
            $s = self::normalizeSplit($s);
            if ($s === null || in_array($s, $splits, true) || ($s['by'] === 'question' && $s['question_id'] === $qid)) {
                continue;
            }
            $splits[] = $s;
            if (count($splits) === self::MAX_SPLITS) {
                break;
            }
        }
        return ['question_id' => $qid, 'splits' => $splits, 'filters' => $filters];
    }

    /** PURE. */
    public static function normalizeSplit($raw): ?array
    {
        if (is_array($raw) && ($raw['by'] ?? null) === 'question') {
            $qid = is_scalar($raw['question_id'] ?? null) ? (int)$raw['question_id'] : 0;
            return $qid > 0 ? ['by' => 'question', 'question_id' => $qid] : null;
        }
        return SurveyPlayerSplit::normalize($raw);
    }

    // -----------------------------------------------------------------------
    // Table
    // -----------------------------------------------------------------------

    /**
     * PURE. The whole table for one question.
     *
     * @param array $question question_id, type, prompt, settings
     * @param list<array> $answers its answer rows
     * @param list<array> $options its options
     * @param list<array{prompt:string,groups:list<array{label:string,response_ids:array<int,bool>}>}> $partitions 0–2 splits
     * @return array{n:int,rows:list<array>,columns:list<array>,groups:list<array>}
     */
    public static function build(array $question, array $answers, array $options, array $partitions): array
    {
        $type  = $question['type'];
        $agg   = static fn (array $rows): array => SurveyReport::aggregateType($type, $rows, $options, $question['settings']);
        $total = $agg($answers);
        $rows  = self::rows($type, $total);

        $out = [];
        foreach (self::columns($answers, $partitions, static fn (array $r): int => (int)($agg($r)['n'] ?? 0)) as $c) {
            $values = [];
            if (!$c['hidden']) {
                $cells = self::cells($type, $agg($c['answers']), $c['answers'], $total);
                foreach ($rows as $r) {
                    $values[] = $cells[$r['key']] ?? null;
                }
            }
            unset($c['answers']);
            $out[] = $c + ['cells' => $values];
        }

        // Header spans over the first split when there is a second.
        $groups = [];
        if (count($partitions) === 2) {
            foreach ($partitions[0]['groups'] as $i => $g) {
                $groups[] = [
                    'label' => $g['label'],
                    'span'  => count(array_filter($out, static fn ($c) => $c['group'] === $i)),
                ];
            }
        }
        return ['n' => (int)($total['n'] ?? 0), 'rows' => $rows, 'columns' => $out, 'groups' => $groups];
    }

    /**
     * PURE. The columns: everyone, then each group of the first split, each
     * followed by its breakdown by the second. `n` counts the people in the
     * column who answered the question; null when hidden.
     *
     * A column is hidden when it holds 1..MIN_CELL-1 answers, and more are
     * hidden until no total on the page gives one away:
     *  - each split alone goes through crosstabGroups(), so a group it hides is
     *    hidden here too, with its whole breakdown;
     *  - then, in every group of either split, the hidden part (people the other
     *    split cannot place included) must be empty or at least MIN_CELL.
     *
     * @param callable(list<array>):int $count people in a set of answer rows who count as answering
     * @return list<array{group:?int,kind:string,label:string,n:?int,hidden:bool,answers:list<array>}>
     */
    public static function columns(array $answers, array $partitions, callable $count): array
    {
        $in = static fn (array $rows, array $ids): array => array_values(array_filter(
            $rows,
            static fn ($r) => isset($ids[$r['response_id']])
        ));
        $out = static fn (array $rows, array $groups): array => array_values(array_filter(
            $rows,
            static function ($r) use ($groups) {
                foreach ($groups as $g) {
                    if (isset($g['response_ids'][$r['response_id']])) {
                        return false;
                    }
                }
                return true;
            }
        ));
        $col = static fn (?int $group, string $kind, string $label, int $n, bool $hidden, array $rows): array => [
            'group' => $group, 'kind' => $kind, 'label' => $label,
            'n' => $hidden ? null : $n, 'hidden' => $hidden, 'answers' => $hidden ? [] : $rows,
        ];

        $columns = [$col(null, 'total', 'Everyone', $count($answers), false, $answers)];
        if (!$partitions) {
            return $columns;
        }

        // Each split alone.
        $sets = [];
        $hidden = [];
        foreach ($partitions as $s => $p) {
            $parts = [];
            foreach ($p['groups'] as $i => $g) {
                $sets[$s][$i] = $in($answers, $g['response_ids']);
                $parts[] = ['option_id' => $i, 'label' => $g['label'], 'sub' => ['n' => $count($sets[$s][$i])]];
            }
            foreach (SurveyReport::crosstabGroups($parts, $count($out($answers, $p['groups']))) as $i => $g) {
                $hidden[$s][$i] = !empty($g['suppressed']);
            }
        }

        $first = $partitions[0]['groups'];
        if (!isset($partitions[1])) {
            foreach ($first as $i => $g) {
                $columns[] = $col($i, 'group', $g['label'], $count($sets[0][$i]), $hidden[0][$i], $sets[0][$i]);
            }
            return $columns;
        }

        $second = $partitions[1]['groups'];
        $cells = [];
        $n = [];
        $hide = [];
        $loose = [[], []];   // per split, per group: people in it whom the other split cannot place
        foreach ($first as $i => $g) {
            $loose[0][$i] = $count($out($sets[0][$i], $second));
            foreach ($second as $j => $h) {
                $cells[$i][$j] = $in($sets[0][$i], $h['response_ids']);
                $n[$i][$j] = $count($cells[$i][$j]);
                $hide[$i][$j] = $n[$i][$j] > 0
                    && ($n[$i][$j] < SurveyReport::MIN_CELL || $hidden[0][$i] || $hidden[1][$j]);
            }
        }
        foreach ($second as $j => $h) {
            $loose[1][$j] = $count($out($sets[1][$j], $first));
        }

        do {
            $changed = false;
            foreach ([0, 1] as $s) {
                foreach (array_keys($s === 0 ? $first : $second) as $line) {
                    $withheld = $loose[$s][$line];
                    $pick = null;
                    foreach (array_keys($s === 0 ? $second : $first) as $x) {
                        [$i, $j] = $s === 0 ? [$line, $x] : [$x, $line];
                        if ($hide[$i][$j]) {
                            $withheld += $n[$i][$j];
                        } elseif ($n[$i][$j] > 0 && ($pick === null || $n[$i][$j] < $n[$pick[0]][$pick[1]])) {
                            $pick = [$i, $j];
                        }
                    }
                    if ($withheld > 0 && $withheld < SurveyReport::MIN_CELL && $pick !== null) {
                        $hide[$pick[0]][$pick[1]] = true;
                        $changed = true;
                    }
                }
            }
        } while ($changed);

        foreach ($first as $i => $g) {
            $columns[] = $col($i, 'subtotal', 'All', $count($sets[0][$i]), $hidden[0][$i], $sets[0][$i]);
            foreach ($second as $j => $h) {
                $columns[] = $col($i, 'group', $h['label'], $n[$i][$j], $hide[$i][$j], $cells[$i][$j]);
            }
        }
        return $columns;
    }

    /**
     * PURE. What runs down the side, from everyone's aggregate, so every column
     * lists the same rows in the same order. kind 'share' rows hold a count and
     * a percentage; 'stat' rows hold one value (`unit` '%' for a win rate).
     *
     * @return list<array{key:string,label:string,section:string,kind:string,unit:string}>
     */
    public static function rows(string $type, array $total): array
    {
        $row = static fn (string $key, string $label, string $kind = 'share', string $section = '', string $unit = ''): array
            => ['key' => $key, 'label' => $label, 'section' => $section, 'kind' => $kind, 'unit' => $unit];
        $rows = [];
        switch ($type) {
            case 'rating':
                foreach (array_reverse($total['distribution']) as $d) {
                    $rows[] = $row('v' . $d['value'], (string)$d['value']);
                }
                $rows[] = $row('mean', 'Average', 'stat');
                $rows[] = $row('median', 'Median', 'stat');
                return $rows;

            case 'nps':
                return [
                    $row('pro', 'Promoters (9–10)'),
                    $row('pas', 'Passives (7–8)'),
                    $row('det', 'Detractors (0–6)'),
                    $row('score', 'NPS', 'stat'),
                    $row('mean', 'Average', 'stat'),
                ];

            case 'matrix':
                foreach ($total['rows'] as $r) {
                    foreach ($total['columns'] as $c) {
                        $rows[] = $row($r['row_option_id'] . ':' . $c['option_id'], $c['label'], 'share', $r['label']);
                    }
                    if ($r['mean_n'] !== null) {
                        $rows[] = $row($r['row_option_id'] . ':mean', 'Average', 'stat', $r['label']);
                    }
                }
                return $rows;

            case 'ranking':
                foreach ($total['options'] as $o) {
                    $rows[] = $row('f' . $o['option_id'], $o['label'], 'share', 'Ranked first');
                }
                foreach ($total['options'] as $o) {
                    $rows[] = $row('m' . $o['option_id'], $o['label'], 'stat', 'Average rank (1 is best)');
                }
                return $rows;

            case 'pairwise':
                foreach ($total['options'] as $o) {
                    $rows[] = $row('w' . $o['option_id'], $o['label'], 'stat', 'Share of matchups won (a tie counts half)', '%');
                }
                return $rows;

            case 'number':
                foreach ($total['mode'] === 'values' ? $total['values'] : $total['bins'] as $i => $b) {
                    $rows[] = $row('b' . $i, (string)($b['label'] ?? $b['value']));
                }
                if ($rows) {
                    $rows[] = $row('mean', 'Average', 'stat');
                    $rows[] = $row('median', 'Median', 'stat');
                }
                return $rows;

            case 'date':
                foreach ($total['periods'] as $d) {
                    if ($d['count'] > 0) {
                        $rows[] = $row('d' . $d['period'], $d['label']);
                    }
                }
                return $rows;

            default:   // the choice types
                foreach ($total['counts'] as $c) {
                    $rows[] = $row('o' . $c['option_id'], $c['label']);
                }
                if ($type === 'multi') {
                    $rows[] = $row('mean', 'Average number selected', 'stat');
                }
                return $rows;
        }
    }

    /**
     * PURE. One column's values by row key: {c,p} for a share, {v} for a stat.
     * A matrix row or ranked item can be answered by fewer people than the
     * question: one with 1..MIN_CELL-1 of them is {hidden} instead.
     *
     * @param array $agg this column's aggregate
     * @param list<array> $answers this column's answer rows
     * @param array $total everyone's aggregate, whose bins and periods apply
     * @return array<string,array>
     */
    public static function cells(string $type, array $agg, array $answers, array $total): array
    {
        $n = (int)($agg['n'] ?? 0);
        $share = static fn (int $c, int $of): array => ['c' => $c, 'p' => $of > 0 ? round($c / $of * 100, 1) : null];
        $few = static fn ($of): bool => $of > 0 && $of < SurveyReport::MIN_CELL;
        $out = [];
        switch ($type) {
            case 'rating':
                foreach ($agg['distribution'] as $d) {
                    $out['v' . $d['value']] = $share($d['count'], $n);
                }
                break;

            case 'nps':
                $out = [
                    'pro'   => $share($agg['promoters'], $n),
                    'pas'   => $share($agg['passives'], $n),
                    'det'   => $share($agg['detractors'], $n),
                    'score' => ['v' => $agg['score']],
                ];
                break;

            case 'matrix':
                foreach ($agg['rows'] as $r) {
                    foreach ($r['counts'] as $c) {
                        $out[$r['row_option_id'] . ':' . $c['option_id']] = $few($r['n']) ? ['hidden' => true] : $share($c['count'], $r['n']);
                    }
                    $out[$r['row_option_id'] . ':mean'] = $few($r['mean_n']) ? ['hidden' => true] : ['v' => $r['weighted_mean']];
                }
                break;

            case 'ranking':
                foreach ($agg['options'] as $o) {
                    $out['f' . $o['option_id']] = $share($o['first_count'], $n);
                    $out['m' . $o['option_id']] = $few($o['n']) ? ['hidden' => true] : ['v' => $o['mean_rank']];
                }
                break;

            case 'pairwise':
                foreach ($agg['options'] as $o) {
                    $out['w' . $o['option_id']] = ['v' => $o['too_few'] ? null : $o['win_pct']];
                }
                break;

            case 'number':
                $values = [];
                foreach ($answers as $r) {
                    if ($r['value_num'] !== null) {
                        $values[] = (float)$r['value_num'];
                    }
                }
                $exact = $total['mode'] === 'values';
                $bins = $exact ? $total['values'] : $total['bins'];
                $counts = array_fill_keys(array_keys($bins), 0);
                foreach ($values as $v) {
                    // Bins ascend and cover every value: the last one that starts at or below it.
                    $at = 0;
                    foreach ($bins as $i => $b) {
                        if ($v >= ($exact ? $b['value'] : $b['from']) - 0.0000001) {
                            $at = $i;
                        }
                    }
                    if ($bins) {
                        $counts[$at]++;
                    }
                }
                foreach ($counts as $i => $c) {
                    $out['b' . $i] = $share($c, $n);
                }
                break;

            case 'date':
                $counts = [];
                foreach ($total['periods'] as $d) {
                    $counts[$d['period']] = 0;
                }
                $len = $total['granularity'] === 'year' ? 4 : 7;
                foreach ($answers as $r) {
                    $key = substr(trim((string)($r['value_text'] ?? '')), 0, $len);
                    if (isset($counts[$key])) {
                        $counts[$key]++;
                    }
                }
                foreach ($counts as $k => $c) {
                    $out['d' . $k] = $share($c, $n);
                }
                break;

            default:
                foreach ($agg['counts'] as $c) {
                    $out['o' . $c['option_id']] = $share($c['count'], $n);
                }
                $out['mean'] = ['v' => $agg['mean_selected'] ?? null];
        }
        foreach (['mean', 'median'] as $k) {
            if (!isset($out[$k]) && array_key_exists($k, $agg)) {
                $out[$k] = ['v' => $agg[$k]];
            }
        }
        return $out;
    }

    /** PURE. Whether any column, or any cell of a shown one, is withheld. */
    public static function anyHidden(array $columns): bool
    {
        foreach ($columns as $c) {
            if ($c['hidden'] || array_filter($c['cells'], static fn ($v) => !empty($v['hidden']))) {
                return true;
            }
        }
        return false;
    }

    /**
     * PURE. What a reader has to know beside the table.
     *
     * @param list<array> $splits normalized, one per partition
     * @param list<array{prompt:string,groups:list<array>,excluded:int}> $partitions
     * @return list<string>
     */
    public static function notes(string $type, array $splits, array $partitions, bool $anyHidden): array
    {
        $out = [];
        if ($type === 'multi') {
            $out[] = 'People could pick more than one answer, so percentages can add up to more than 100%.';
        }
        $awards = false;
        $each = false;
        foreach ($splits as $i => $s) {
            $linked = $s['by'] === 'award' || $s['by'] === 'knighthood';
            $awards = $awards || $linked;
            $each = $each || ($s['knights'] ?? '') === 'each';
            $left = (int)$partitions[$i]['excluded'];
            if ($left > 0) {
                $why = $s['by'] === 'question' ? 'they left that question blank'
                    : ($linked ? 'only “With my name” responses are linked to a profile'
                        : 'anonymous responses carry no kingdom or years played');
                $out[] = $partitions[$i]['prompt'] . ': ' . $left . ($left === 1 ? ' response is' : ' responses are')
                    . ' in no group (' . $why . ').';
            }
        }
        if ($awards) {
            $out[] = 'Awards are counted as of the day each person answered.';
        }
        if ($each) {
            $out[] = 'Someone with more than one knighthood is in each of those groups.';
        }
        if ($anyHidden) {
            $out[] = '"Hidden" numbers come from fewer than ' . SurveyReport::MIN_CELL
                . ' answers, or would let someone work out a group that small.';
        }
        return $out;
    }

    /**
     * PURE. The table as spreadsheet rows: a header, the number of answers,
     * then one line per row with a count and a percentage (or score) per
     * column. Notes follow after a blank line.
     *
     * @param array $table SurveyReport::crosstab()'s payload
     * @return list<list<string>>
     */
    public static function csvRows(array $table, string $title): array
    {
        $head = ['Section', 'Answer'];
        $base = ['', 'People who answered'];
        foreach ($table['columns'] as $c) {
            $name = $c['group'] !== null && $table['groups']
                ? $table['groups'][$c['group']]['label'] . ' / ' . $c['label']
                : $c['label'];
            $head[] = $name . ' (count)';
            $head[] = $name . ' (% or score)';
            $base[] = $c['hidden'] ? 'Hidden' : (string)$c['n'];
            $base[] = '';
        }
        $out = [$head, $base];
        foreach ($table['rows'] as $i => $r) {
            $line = [$r['section'], $r['label']];
            foreach ($table['columns'] as $c) {
                $v = $c['cells'][$i] ?? null;
                if (!empty($v['hidden'])) {
                    array_push($line, 'Hidden', '');
                    continue;
                }
                $line[] = $v !== null && isset($v['c']) ? (string)$v['c'] : '';
                $line[] = $v === null ? '' : (string)($v['p'] ?? $v['v'] ?? '');
            }
            $out[] = $line;
        }
        $out[] = [];
        $out[] = ['Survey', $title];
        $out[] = ['Question', $table['question']['prompt']];
        foreach ($table['splits'] as $s) {
            $out[] = ['Split by', $s];
        }
        foreach ($table['filters'] as $f) {
            $out[] = ['Filter', $f];
        }
        foreach ($table['notes'] as $n) {
            $out[] = ['Note', $n];
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Saved group sets: a player's own named splits, usable on any survey
    // -----------------------------------------------------------------------

    /**
     * PURE. The splits a set may hold: player splits only, since a question
     * split names a question of one survey.
     *
     * @return list<array>
     */
    public static function setSplits($raw): array
    {
        return array_values(array_filter(
            self::normalize(['splits' => $raw])['splits'],
            static fn ($s) => $s['by'] !== 'question'
        ));
    }

    /** @return list<array{id:int,name:string,splits:list<array>}> */
    public function sets(int $uid): array
    {
        $out = [];
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT group_set_id, name, splits FROM ' . DB_PREFIX . 'survey_group_set
              WHERE mundane_id = ' . (int)$uid . ' ORDER BY name, group_set_id'
        );
        while ($rs && $rs->Next()) {
            $splits = self::setSplits(json_decode((string)$rs->splits, true));
            if ($splits) {
                $out[] = ['id' => (int)$rs->group_set_id, 'name' => (string)$rs->name, 'splits' => $splits];
            }
        }
        return $out;
    }

    /** Saving under a name already used replaces that set. @return string an error, or '' */
    public function saveSet(int $uid, string $name, $splits): string
    {
        $name = trim((string)preg_replace('/\s+/u', ' ', $name));
        $splits = self::setSplits($splits);
        if ($uid <= 0 || $name === '') {
            return 'Give the group set a name.';
        }
        if (mb_strlen($name) > self::MAX_SET_NAME) {
            return 'Use a name of ' . self::MAX_SET_NAME . ' characters or fewer.';
        }
        if (!$splits) {
            return 'Choose years played, kingdom, knighthood or an award first. Splits by a question belong to one survey, so they are not saved.';
        }
        $names = array_map(static fn ($s) => mb_strtolower($s['name']), $this->sets($uid));
        if (count($names) >= self::MAX_SETS && !in_array(mb_strtolower($name), $names, true)) {
            return 'You have ' . self::MAX_SETS . ' group sets already. Delete one first.';
        }
        $esc = static fn (string $v): string => str_replace(["'", '\\'], ["''", '\\\\'], $v);
        $json = $esc((string)json_encode($splits));
        $this->db->Clear();
        $this->db->Execute(
            'INSERT INTO ' . DB_PREFIX . "survey_group_set (mundane_id, name, splits, updated_at)
             VALUES ({$uid}, '" . $esc($name) . "', '{$json}', NOW())
             ON DUPLICATE KEY UPDATE name = VALUES(name), splits = VALUES(splits), updated_at = NOW()"
        );
        foreach ($this->sets($uid) as $s) {
            if (mb_strtolower($s['name']) === mb_strtolower($name) && $s['splits'] === $splits) {
                return '';
            }
        }
        return 'The group set could not be saved. Try again.';
    }

    public function deleteSet(int $uid, int $setId): void
    {
        $this->db->Clear();
        $this->db->Execute(
            'DELETE FROM ' . DB_PREFIX . 'survey_group_set WHERE group_set_id = ' . (int)$setId . ' AND mundane_id = ' . (int)$uid
        );
    }
}
