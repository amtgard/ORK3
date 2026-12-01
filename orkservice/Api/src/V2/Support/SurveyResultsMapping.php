<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

/**
 * Surveys family (R-17.3): turns the validated results query into SurveyReport filters, and maps SurveyReport's
 * summary, per-type aggregates, cross-tabs and response rows to the v2 schemas. Pure.
 *
 * Identity (P2-26): a response row carries `player_id`, `persona`, exact times and exact tenure only when its STORED
 * consent is `full`. SurveyReport::responsePage already nulls them otherwise; this mapper enforces it again so a change
 * there cannot widen what the API emits. Aggregates never carry identity.
 */
final class SurveyResultsMapping
{
    /** SurveyReport filters from the validated query (`from`/`to` are the catalog's names for date_from/date_to). */
    public static function filters(array $q, bool $crosstab): array
    {
        $ids = [];
        foreach ((array) ($q['kingdom_ids'] ?? []) as $id) {
            $id = Values::id($id);
            if ($id !== null && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        sort($ids);
        $f = [
            'kingdom_ids' => $ids,
            'consent' => (string) ($q['consent'] ?? 'any'),
            'date_from' => Values::date($q['from'] ?? null),
            'date_to' => Values::date($q['to'] ?? null),
            'include_test' => !empty($q['include_test']),
        ];
        if ($crosstab) {
            $f['crosstab_question_id'] = Values::id($q['crosstab_question_id'] ?? null);
        }
        return $f;
    }

    /** SurveyReport::resultsFor output plus the access level for `SurveyResults`. */
    public static function results(int $surveyId, array $out, array $access): array
    {
        $s = (array) ($out['summary'] ?? []);
        $lens = is_array($s['lens'] ?? null) ? (string) ($s['lens']['label'] ?? '') : '';
        $consent = $s['consent_breakdown'] ?? null;
        return [
            'survey_id' => $surveyId,
            'access' => ($access['level'] ?? '') === 'manage' ? 'manage' : 'shared',
            'lens' => $lens !== '' ? $lens : null,
            'summary' => [
                'responses' => (int) ($s['responses'] ?? 0),
                'starts' => self::int($s['starts'] ?? null),
                'completion' => self::num($s['completion'] ?? null),
                'median_duration' => self::int($s['median_duration'] ?? null),
                'consent_breakdown' => is_array($consent) ? ['full' => (int) $consent['full'], 'partial' => (int) $consent['partial'], 'anonymous' => (int) $consent['anonymous']] : null,
                'excluded_anonymous' => self::int($s['excluded_anonymous'] ?? null),
                'by_day' => array_map(static fn (array $d): array => ['day' => (string) $d['day'], 'count' => (int) $d['count']], (array) ($s['by_day'] ?? [])),
                'audience' => self::int($s['audience'] ?? null),
                'response_rate' => self::num($s['response_rate'] ?? null),
                'suppressed' => !empty($s['suppressed']),
                'min_cell' => (int) ($s['min_cell'] ?? \SurveyReport::MIN_CELL),
                'narrowing' => !empty($s['narrowing']),
                'partial_cell_rule' => !empty($s['partial_cell_rule']),
                'held' => !empty($s['held']),
            ],
            'questions' => array_map(self::question(...), (array) ($out['questions'] ?? [])),
        ];
    }

    public static function question(array $q): array
    {
        $type = (string) $q['type'];
        $x = $q['crosstab'] ?? null;
        return [
            'survey_question_id' => (int) $q['question_id'],
            'type' => $type,
            'prompt' => (string) $q['prompt'],
            'n' => self::int($q['n'] ?? null),
            'reached' => self::int($q['reached'] ?? null),
            'agg' => self::aggregate($type, (array) ($q['agg'] ?? [])),
            'crosstab' => is_array($x) ? [
                'survey_question_id' => (int) $x['question_id'],
                'prompt' => (string) $x['prompt'],
                'groups' => array_map(static fn (array $g): array => [
                    'option_id' => (int) $g['option_id'],
                    'label' => (string) $g['label'],
                    'n' => self::int($g['n'] ?? null),
                    'suppressed' => !empty($g['suppressed']),
                    'agg' => is_array($g['agg'] ?? null) ? self::aggregate($type, $g['agg']) : null,
                ], (array) ($x['groups'] ?? [])),
            ] : null,
        ];
    }

    /** One SurveyReport::aggregateType result (or {suppressed}) onto the flat `SurveyResultAggregate`. */
    public static function aggregate(string $type, array $a): array
    {
        $date = $type === 'date';
        $otherCount = $a['other_count'] ?? $a['other_texts_n'] ?? null;
        return [
            'suppressed' => !empty($a['suppressed']),
            'n' => self::int($a['n'] ?? null),
            'counts' => array_map(self::count(...), (array) ($a['counts'] ?? [])),
            'other_texts' => array_map('strval', (array) ($a['other_texts'] ?? [])),
            'other_count' => self::int($otherCount),
            'mean_selected' => self::num($a['mean_selected'] ?? null),
            'mean' => self::num($a['mean'] ?? null),
            'median' => self::num($a['median'] ?? null),
            'min' => $date ? null : self::num($a['min'] ?? null),
            'max' => $date ? null : self::num($a['max'] ?? null),
            'date_min' => $date ? Values::date($a['min'] ?? null) : null,
            'date_max' => $date ? Values::date($a['max'] ?? null) : null,
            'distribution' => array_map(self::valueCount(...), (array) ($a['distribution'] ?? [])),
            'detractors' => self::int($a['detractors'] ?? null),
            'passives' => self::int($a['passives'] ?? null),
            'promoters' => self::int($a['promoters'] ?? null),
            'score' => self::num($a['score'] ?? null),
            'columns' => array_map(static fn (array $c): array => [
                'option_id' => (int) $c['option_id'],
                'label' => (string) $c['label'],
                'value_num' => self::num($c['value_num'] ?? null),
            ], (array) ($a['columns'] ?? [])),
            'rows' => array_map(static fn (array $r): array => [
                'row_option_id' => (int) $r['row_option_id'],
                'label' => (string) $r['label'],
                'n' => (int) ($r['n'] ?? 0),
                'counts' => array_map(self::count(...), (array) ($r['counts'] ?? [])),
                'weighted_mean' => self::num($r['weighted_mean'] ?? null),
                'mean_n' => self::int($r['mean_n'] ?? null),
            ], (array) ($a['rows'] ?? [])),
            'options' => array_map(static fn (array $o): array => [
                'option_id' => (int) $o['option_id'],
                'label' => (string) $o['label'],
                'n' => self::int($o['n'] ?? null),
                'mean_rank' => self::num($o['mean_rank'] ?? null),
                'first_count' => self::int($o['first_count'] ?? null),
                'score' => self::num($o['score'] ?? null),
                'appearances' => self::int($o['appearances'] ?? null),
                'wins' => self::int($o['wins'] ?? null),
                'ties' => self::int($o['ties'] ?? null),
                'losses' => self::int($o['losses'] ?? null),
                'points' => self::num($o['points'] ?? null),
                'win_pct' => self::num($o['win_pct'] ?? null),
                'strength' => self::num($o['strength'] ?? null),
                'rank' => self::int($o['rank'] ?? null),
                'too_few' => array_key_exists('too_few', $o) ? (bool) $o['too_few'] : null,
            ], (array) ($a['options'] ?? [])),
            'possible' => self::int($a['possible'] ?? null),
            'judged' => self::int($a['judged'] ?? null),
            'avg_count' => self::num($a['avg_count'] ?? null),
            'avg_pct' => self::num($a['avg_pct'] ?? null),
            'mode' => Values::text($a['mode'] ?? null),
            'values' => array_map(self::valueCount(...), (array) ($a['values'] ?? [])),
            'bins' => array_map(static fn (array $b): array => [
                'from' => (float) $b['from'],
                'to' => (float) $b['to'],
                'label' => (string) $b['label'],
                'count' => (int) $b['count'],
            ], (array) ($a['bins'] ?? [])),
            'granularity' => $date ? Values::text($a['granularity'] ?? null) : null,
            'periods' => array_map(static fn (array $p): array => [
                'period' => (string) $p['period'],
                'label' => (string) $p['label'],
                'count' => (int) $p['count'],
            ], (array) ($a['periods'] ?? [])),
            'texts' => array_map('strval', (array) ($a['texts'] ?? [])),
        ];
    }

    /** One SurveyReport::rows row for `SurveyResponseRow`; identity only for stored consent `full` (P2-26). */
    public static function row(array $r): array
    {
        $full = (string) $r['consent'] === 'full';
        $answers = [];
        foreach ((array) ($r['answers'] ?? []) as $qid => $text) {
            $answers[] = ['survey_question_id' => (int) $qid, 'answer' => (string) $text];
        }
        return [
            'ordinal' => (int) $r['response_id'],
            'consent' => (string) $r['consent'],
            'is_test' => !empty($r['is_test']),
            'player_id' => $full ? Values::id($r['mundane_id'] ?? null) : null,
            'persona' => $full ? Values::text($r['persona'] ?? null) : null,
            'kingdom_id' => Values::id($r['kingdom_id'] ?? null),
            'kingdom_name' => Values::text($r['kingdom'] ?? null),
            'tenure_years' => $full ? self::int($r['tenure_years'] ?? null) : null,
            'tenure_label' => Values::text($r['tenure_label'] ?? null),
            'masked' => !empty($r['masked']),
            'submitted_on' => Values::date($r['submitted_at'] ?? null),
            'submitted_at' => $full ? Values::dateTime($r['submitted_at'] ?? null) : null,
            'time_withheld' => !$full || !empty($r['time_withheld']),
            'duration_seconds' => $full ? self::int($r['duration_seconds'] ?? null) : null,
            'answers' => $answers,
        ];
    }

    /**
     * Re-escapes the cells of one chunk of a SurveyReport CSV (every cell is quoted there, `""` inside, lines end in
     * CRLF) with the OWASP CSV-injection rule of csvSafe(). The domain's own csvSafe misses a leading LF and the
     * full-width forms, so this pass completes it; a cell the domain already prefixed starts with `'` and is unchanged.
     *
     * A linear scanner, not a regex: a cell of a few KB overflowed the PCRE JIT stack, preg_replace_callback returned
     * null and a whole 500-row batch vanished from a 200 response (R-17 review C1). Anything it cannot parse throws, so
     * the export's error row is written instead of a silently shortened file.
     *
     * @throws \RuntimeException on an unterminated quoted cell
     */
    public static function escapeCsvChunk(string $chunk): string
    {
        $out = '';
        $len = strlen($chunk);
        $i = 0;
        while ($i < $len) {
            $open = strpos($chunk, '"', $i);
            if ($open === false) {
                $out .= substr($chunk, $i);
                break;
            }
            $out .= substr($chunk, $i, $open - $i);
            $cell = '';
            $j = $open + 1;
            while (true) {
                $q = strpos($chunk, '"', $j);
                if ($q === false) {
                    throw new \RuntimeException('Unterminated CSV cell in an export chunk.');
                }
                $cell .= substr($chunk, $j, $q - $j);
                if ($q + 1 < $len && $chunk[$q + 1] === '"') {
                    $cell .= '"';
                    $j = $q + 2;
                    continue;
                }
                $j = $q + 1;
                break;
            }
            $out .= '"' . str_replace('"', '""', self::csvSafe($cell)) . '"';
            $i = $j;
        }
        return $out;
    }

    /**
     * Neutralises spreadsheet formula injection: a cell starting with = + - @, a tab, CR or LF, or the full-width
     * ＝ ＋ － ＠ gets a leading `'`. A plain decimal number (`-5`, `3.25`, anchored with \z so `-5\n` is not one) is
     * left alone, as the domain leaves it, so numeric answers stay numbers. Both patterns are anchored and linear, and
     * a preg failure throws rather than passing the cell through unescaped.
     *
     * @throws \RuntimeException when PCRE fails
     */
    public static function csvSafe(string $v): string
    {
        if ($v === '') {
            return $v;
        }
        $number = preg_match('/^-?\d++(?:\.\d++)?\z/', $v);
        // Byte-wise, not /u: one invalid UTF-8 sequence anywhere in the cell would make a /u match fail and skip the prefix.
        // EF BC 9D/8B/8D/A0 are the UTF-8 bytes of ＝ ＋ － ＠.
        $formula = preg_match('/^(?:[=+\-@\t\r\n]|\xEF\xBC[\x9D\x8B\x8D\xA0])/', $v);
        if ($number === false || $formula === false) {
            throw new \RuntimeException('CSV cell check failed: ' . preg_last_error_msg());
        }
        return $number === 0 && $formula === 1 ? "'" . $v : $v;
    }

    private static function count(array $c): array
    {
        return [
            'option_id' => (int) $c['option_id'],
            'label' => (string) $c['label'],
            'count' => (int) $c['count'],
            'pct' => self::num($c['pct'] ?? null),
            'is_other' => !empty($c['is_other']),
        ];
    }

    private static function valueCount(array $v): array
    {
        return ['value' => (float) $v['value'], 'count' => (int) $v['count']];
    }

    private static function int(mixed $v): ?int
    {
        return $v === null || $v === '' ? null : (int) $v;
    }

    private static function num(mixed $v): int|float|null
    {
        return is_numeric($v) ? $v + 0 : null;
    }
}
