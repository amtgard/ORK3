<?php

/**
 * Splits a survey's results by what the ORK knows about each respondent
 * instead of by another question: years played, kingdom, knighthood, or any
 * award. SurveyReport::buildAggregate() feeds the groups into the same
 * cross-tab machinery (and the same small-group rule) a question split uses.
 *
 * Who can be placed depends on what the respondent agreed to attach:
 *  - years played and kingdom: “With my name” and kingdom-and-tenure responses.
 *    Years played uses SurveyResponse::TENURE_BANDS for both, because a
 *    kingdom-and-tenure response stores nothing finer;
 *  - awards and knighthood: “With my name” only (the others have no profile link).
 * Everyone else is left out of the groups and counted in `excluded`.
 *
 * Awards count as held on the day the player answered, so a survey's split
 * does not drift as its respondents earn more. Awards with no usable date
 * ('0000-00-00') count as already held.
 */
class SurveyPlayerSplit
{
    public const KINDS = ['tenure', 'kingdom', 'knighthood', 'award'];

    /** Knights: left in the award's own groups | one group | one group per knighthood. */
    public const KNIGHT_MODES = ['none', 'any', 'each'];

    /** Ladder ranks that start a new group: 0–3, 4–7, 8 or more. */
    public const DEFAULT_CUTS = [4, 8];

    /** The charts draw 8 groups; five knighthoods beside the ranks leave room for 3. */
    public const MAX_CUTS = 7;
    public const MAX_CUTS_WITH_KNIGHTHOODS = 2;
    public const MAX_RANK = 99;

    private $db;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    /**
     * PURE. Canonical split from untrusted input, or null for "no split".
     * An award is only checked for shape here ('a<award_id>' or
     * 'k<kingdomaward_id>'); partition() looks it up.
     *
     * @return ?array{by:string,award?:string,cuts?:list<int>,knights?:string}
     */
    public static function normalize($raw): ?array
    {
        $by = is_array($raw) ? ($raw['by'] ?? null) : null;
        if (!in_array($by, self::KINDS, true)) {
            return null;
        }
        if ($by === 'tenure' || $by === 'kingdom') {
            return ['by' => $by];
        }

        $knights = in_array($raw['knights'] ?? null, self::KNIGHT_MODES, true) ? $raw['knights'] : 'none';
        if ($by === 'knighthood') {
            return ['by' => $by, 'knights' => $knights === 'each' ? 'each' : 'any'];
        }

        $award = $raw['award'] ?? null;
        if (!is_string($award) || !preg_match('/^[ak][1-9]\d{0,9}$/D', $award)) {
            return null;
        }
        $cuts = [];
        foreach (is_array($raw['cuts'] ?? null) ? $raw['cuts'] : [] as $c) {
            $c = is_numeric($c) ? (int)$c : 0;
            if ($c >= 1 && $c <= self::MAX_RANK && !in_array($c, $cuts, true)) {
                $cuts[] = $c;
            }
        }
        sort($cuts);
        $max = $knights === 'each' ? self::MAX_CUTS_WITH_KNIGHTHOODS : self::MAX_CUTS;
        return [
            'by'      => $by,
            'award'   => $award,
            'cuts'    => array_slice($cuts ?: self::DEFAULT_CUTS, 0, $max),
            'knights' => $knights,
        ];
    }

    /**
     * PURE. Rank groups from ascending cut points: [4, 8] => 0–3, 4–7, 8 or more.
     *
     * @param  list<int> $cuts
     * @return list<array{min:int,max:?int,label:string}>
     */
    public static function rankBands(array $cuts): array
    {
        $starts = array_merge([0], $cuts);
        $out = [];
        foreach ($starts as $i => $min) {
            $max = isset($starts[$i + 1]) ? $starts[$i + 1] - 1 : null;
            $out[] = [
                'min'   => $min,
                'max'   => $max,
                'label' => $max === null ? $min . ' or more' : ($max === $min ? (string)$min : $min . '–' . $max),
            ];
        }
        return $out;
    }

    /**
     * PURE. Put each respondent in the split's groups. Groups are disjoint
     * except under 'each': someone with two knighthoods is in both.
     *
     * @param array $spec from normalize()
     * @param list<array{response_id:int,linked:bool,kingdom_id:?int,kingdom:?string,tenure_months:?int,rank:int,has:bool,knighthoods:list<int>}> $people
     * @param ?array{name:string,ladder:bool} $award the picked award ('award' splits)
     * @return array{prompt:string,groups:list<array{option_id:int,label:string,response_ids:array<int,bool>}>,excluded:int}
     */
    public static function group(array $spec, array $people, ?array $award = null): array
    {
        $groups = [];   // key => [label, ids]
        $keysFor = null;
        $needsLink = false;

        $knightGroups = static function (string $mode) use (&$groups): void {
            if ($mode === 'any') {
                $groups['knight'] = ['label' => 'Knights', 'ids' => []];
            } elseif ($mode === 'each') {
                foreach (Award::GetKnightAwardMap() as $id => $short) {
                    $groups['k' . $id] = ['label' => 'Knight of ' . ($short === 'Battle' ? '' : 'the ') . $short, 'ids' => []];
                }
            }
        };
        $knightKeys = static function (string $mode, array $held): array {
            if ($mode === 'none' || !$held) {
                return [];
            }
            return $mode === 'any' ? ['knight'] : array_map(static fn ($id) => 'k' . $id, $held);
        };

        switch ($spec['by']) {
            case 'tenure':
                $prompt = 'Years played';
                foreach (SurveyResponse::TENURE_BANDS as $b) {
                    $groups['t' . $b[0]] = ['label' => $b[1], 'ids' => []];
                }
                $keysFor = static fn (array $p): array => $p['tenure_months'] === null
                    ? [] : ['t' . SurveyResponse::tenureBandFloor($p['tenure_months'])];
                break;

            case 'kingdom':
                $prompt = 'Kingdom';
                // Largest first: past eight groups the charts fold the rest together.
                $sizes = [];
                foreach ($people as $p) {
                    if ($p['kingdom_id'] !== null) {
                        $sizes[$p['kingdom_id']] = ($sizes[$p['kingdom_id']] ?? 0) + 1;
                        $names[$p['kingdom_id']] = $p['kingdom'] ?? ('Kingdom #' . $p['kingdom_id']);
                    }
                }
                uksort($sizes, static fn ($a, $b) => [$sizes[$b], $names[$a]] <=> [$sizes[$a], $names[$b]]);
                foreach ($sizes as $id => $n) {
                    $groups['r' . $id] = ['label' => $names[$id], 'ids' => []];
                }
                $keysFor = static fn (array $p): array => $p['kingdom_id'] === null ? [] : ['r' . $p['kingdom_id']];
                break;

            case 'knighthood':
                $prompt = 'Knighthood';
                $needsLink = true;
                $knightGroups($spec['knights']);
                $groups['none'] = ['label' => 'No knighthood', 'ids' => []];
                $keysFor = static fn (array $p): array => $knightKeys($spec['knights'], $p['knighthoods']) ?: ['none'];
                break;

            default:
                $prompt = $award['name'] . ($award['ladder'] ? ' rank' : '')
                    . ($spec['knights'] === 'none' ? '' : ', knights shown separately');
                $needsLink = true;
                $bands = $award['ladder'] ? self::rankBands($spec['cuts']) : [];
                foreach ($bands as $b) {
                    $groups['b' . $b['min']] = ['label' => $b['label'], 'ids' => []];
                }
                if (!$award['ladder']) {
                    $groups['yes'] = ['label' => 'Has it', 'ids' => []];
                    $groups['no']  = ['label' => 'Does not have it', 'ids' => []];
                }
                $knightGroups($spec['knights']);
                $keysFor = static function (array $p) use ($spec, $award, $bands, $knightKeys): array {
                    $keys = $knightKeys($spec['knights'], $p['knighthoods']);
                    if ($keys) {
                        return $keys;
                    }
                    if (!$award['ladder']) {
                        return [$p['has'] ? 'yes' : 'no'];
                    }
                    foreach (array_reverse($bands) as $b) {
                        if ($p['rank'] >= $b['min']) {
                            return ['b' . $b['min']];
                        }
                    }
                    return [];
                };
        }

        $excluded = 0;
        foreach ($people as $p) {
            $keys = $needsLink && !$p['linked'] ? [] : $keysFor($p);
            if (!$keys) {
                $excluded++;
            }
            foreach ($keys as $k) {
                $groups[$k]['ids'][$p['response_id']] = true;
            }
        }

        $out = [];
        foreach (array_values($groups) as $i => $g) {
            $out[] = ['option_id' => $i + 1, 'label' => $g['label'], 'response_ids' => $g['ids']];
        }
        return ['prompt' => $prompt, 'groups' => $out, 'excluded' => $excluded];
    }

    /**
     * The split's groups over one filtered response set, or null when the
     * award is not one awardChoices() offers for this survey.
     *
     * @param string $where SurveyReport's WHERE over `ork_survey_response r`
     */
    public function partition(array $spec, string $where, string $scopeType, int $scopeId): ?array
    {
        $award = null;
        if ($spec['by'] === 'award') {
            foreach ($this->awardChoices($scopeType, $scopeId) as $a) {
                if ($a['key'] === $spec['award']) {
                    $award = $a;
                    break;
                }
            }
            if ($award === null) {
                return null;
            }
            if ($award['group'] === 'Knighthoods') {
                $spec['knights'] = 'none';   // pulling knights out would empty the "Has it" group
            }
        }

        $p = DB_PREFIX;
        $people = [];
        $this->db->Clear();
        $rs = $this->db->DataSet(
            "SELECT r.response_id, r.consent, r.mundane_id, r.kingdom_id, r.tenure_months, k.name AS kingdom_name
               FROM {$p}survey_response r
               LEFT JOIN {$p}kingdom k ON k.kingdom_id = r.kingdom_id
              WHERE {$where}"
        );
        while ($rs && $rs->Next()) {
            $people[(int)$rs->response_id] = [
                'response_id'   => (int)$rs->response_id,
                'linked'        => $rs->consent === 'full' && $rs->mundane_id !== null,
                'kingdom_id'    => $rs->kingdom_id === null ? null : (int)$rs->kingdom_id,
                'kingdom'       => $rs->kingdom_name === null ? null : (string)$rs->kingdom_name,
                'tenure_months' => $rs->tenure_months === null ? null : (int)$rs->tenure_months,
                'rank'          => 0,
                'has'           => false,
                'knighthoods'   => [],
            ];
        }

        if ($award !== null) {
            $id = (int)substr($award['key'], 1);
            $best = [];
            $count = [];
            $held = $this->held($where, $award['key'][0] === 'k'
                ? 'w.kingdomaward_id = ' . $id
                : self::EFFECTIVE_AWARD . ' = ' . $id);
            foreach ($held as $h) {
                if (isset($people[$h['response_id']])) {
                    $people[$h['response_id']]['has'] = true;
                    $best[$h['response_id']]  = max($best[$h['response_id']] ?? 0, $h['rank']);
                    $count[$h['response_id']] = ($count[$h['response_id']] ?? 0) + $h['n'];
                }
            }
            foreach ($best as $rid => $rank) {
                $people[$rid]['rank'] = self::ladderRank($award['key'], $rank, $count[$rid]);
            }
        }
        if (($spec['knights'] ?? 'none') !== 'none') {
            $ids = implode(',', array_keys(Award::GetKnightAwardMap()));
            foreach ($this->held($where, self::EFFECTIVE_AWARD . ' IN (' . $ids . ')') as $h) {
                if (isset($people[$h['response_id']])) {
                    $people[$h['response_id']]['knighthoods'][] = $h['award_id'];
                }
            }
        }

        return self::group($spec, array_values($people), $award);
    }

    /** Alias-aware award id, as in PopulationExplorer::_heldAwardsFrom(). */
    private const EFFECTIVE_AWARD = 'COALESCE(NULLIF(w.alias_award_id, 0), NULLIF(w.award_id, 0), ka.award_id)';

    /**
     * PURE. A player's rank in a ladder, by the Ladder Award Grid's rule
     * (Report::GetLadderAwardGrid()): the higher of the best recorded rank and
     * the number of awards, since many rows carry no rank. A kingdom's own
     * ladder ('k' keys) uses the number only when no rank was ever recorded,
     * because duplicate entries inflate it.
     */
    public static function ladderRank(string $key, int $best, int $count): int
    {
        return $key[0] === 'k' && $best > 0 ? $best : max($best, $count);
    }

    /**
     * Matching awards each linked respondent held on the day they answered,
     * one row per (response, effective award): the best recorded rank and the
     * number of awards. Revoked and stripped never count.
     *
     * @return list<array{response_id:int,award_id:int,rank:int,n:int}>
     */
    private function held(string $where, string $match): array
    {
        $p = DB_PREFIX;
        $out = [];
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT r.response_id, ' . self::EFFECTIVE_AWARD . " AS effective_id, MAX(w.rank) AS best_rank, COUNT(*) AS c
               FROM {$p}survey_response r
               JOIN {$p}awards w ON w.mundane_id = r.mundane_id
               LEFT JOIN {$p}kingdomaward ka ON ka.kingdomaward_id = w.kingdomaward_id
              WHERE {$where} AND r.consent = 'full'
                AND w.revoked = 0 AND COALESCE(w.stripped_from, 0) = 0
                AND w.date <= DATE(r.submitted_at)
                AND {$match}
              GROUP BY r.response_id, effective_id"
        );
        while ($rs && $rs->Next()) {
            $out[] = [
                'response_id' => (int)$rs->response_id,
                'award_id'    => (int)$rs->effective_id,
                'rank'        => (int)$rs->best_rank,
                'n'           => (int)$rs->c,
            ];
        }
        return $out;
    }

    /**
     * The awards a survey can be split by. An ORK-wide survey offers the ladder
     * awards every kingdom gives: the catalogue's own. A kingdom or park survey
     * offers the whole catalogue, grouped as the Add Award picker groups it,
     * plus the awards only its kingdom gives. Those have no catalogue award
     * (award_id 0) or point at "Custom Award" / "Custom Title" under a name of
     * their own. The two generic rows themselves are left out: each is
     * thousands of unrelated awards.
     *
     * @return list<array{key:string,name:string,group:string,ladder:bool}>
     */
    public function awardChoices(string $scopeType, int $scopeId): array
    {
        $own = $scopeType === 'kingdom' || $scopeType === 'park';
        $byGroup = array_fill_keys(AwardExplorer::AWARD_GROUP_ORDER, []);
        unset($byGroup['Custom']);
        foreach ((new AwardExplorer())->LoadOptions()['award'] as $a) {
            if (!isset($byGroup[$a['group']]) || (!$own && !$a['ladder'])) {
                continue;
            }
            $byGroup[$a['group']][] = [
                'key'    => 'a' . $a['id'],
                'name'   => $a['name'],
                'group'  => $a['group'],
                // Walker in the Middle is flagged a ladder but has no ranks.
                'ladder' => $a['ladder'] && $a['id'] !== PopulationExplorer::WALKER_AWARD_ID,
            ];
        }

        if (!$own) {
            return array_merge(...array_values($byGroup));
        }

        $p = DB_PREFIX;
        $kingdom = $scopeType === 'kingdom' ? (string)(int)$scopeId
            : "(SELECT kingdom_id FROM {$p}park WHERE park_id = " . (int)$scopeId . ')';
        $ladders = array_map('intval', Award::pseudoLadderKingdomAwardIds());
        $local = [];
        $this->db->Clear();
        $rs = $this->db->DataSet(
            "SELECT ka.kingdomaward_id, ka.name FROM {$p}kingdomaward ka
              WHERE ka.kingdom_id = {$kingdom} AND ka.award_id IN (0, " . implode(', ', Scroll::CUSTOM_AWARD_IDS) . ")
                AND TRIM(ka.name) NOT IN ('', 'Custom Award', 'Custom Title')
              ORDER BY ka.name, ka.kingdomaward_id"
        );
        while ($rs && $rs->Next()) {
            $local[] = [
                'key'    => 'k' . (int)$rs->kingdomaward_id,
                'name'   => stripslashes((string)$rs->name),
                'group'  => 'Kingdom awards',
                'ladder' => in_array((int)$rs->kingdomaward_id, $ladders, true),
            ];
        }
        return array_merge(...array_values($byGroup), ...[$local]);
    }
}
