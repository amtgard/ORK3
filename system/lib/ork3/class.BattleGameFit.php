<?php

/**
 * Design-time guidance for a game on a site (spec 12.3). Pure: no database, no clock. The JS twin is in bgm-core.js
 * (siteConflicts and friends); tests/fixtures/battlegame-maps/site-conflicts.json is run by both, so change them together.
 */
final class BattleGameFit
{
    /** The game columns a site rule can read: the fit context (and, with magic, monsters and magic_items, the layout suitability signature) is built from these. */
    public const FIT_COLUMNS = ['projectiles', 'spell_balls', 'siege', 'anchored_props', 'running_heavy', 'intensity', 'total_min', 'total_max', 'field_w_ft', 'field_h_ft', 'battle_category'];
    /** Field surfaces that count as a hard surface for the soft hard-surface warning even when the rule is not ticked. */
    public const HARD_SURFACES = ['pavement', 'indoor_floor', 'gravel'];
    /** Switch => [noun used in messages]. Projectiles are named by the rule: archery under no_projectiles, thrown weapons under no_thrown. */
    private const NOUN = [
        'projectiles' => 'archery', 'spell_balls' => 'thrown spell balls', 'siege' => 'siege weapons',
        'anchored_props' => 'staked props', 'props.structure' => 'structures',
    ];
    /** Rule => what the site forbids, as the message says it. */
    private const FORBIDS = [
        'no_projectiles' => 'projectiles', 'no_thrown' => 'thrown items', 'no_siege' => 'siege weapons',
        'no_stakes' => 'staking things in the ground', 'no_structures' => 'structures',
    ];

    /** The game facts siteConflicts reads: the props plus every FIT_COLUMNS value of $row (null when absent). */
    public static function gameFrom(array $row, array $props): array
    {
        $out = ['props' => $props];
        foreach (self::FIT_COLUMNS as $c) {
            $out[$c] = $row[$c] ?? null;
        }
        // A core row has no anchored_props column value: derive it from the props when they still carry their anchored flag.
        if ($out['anchored_props'] === null && $props && class_exists('BattleGameCatalog')) {
            $out['anchored_props'] = BattleGameCatalog::deriveAnchored($props);
        }
        return $out;
    }

    private static function noun(string $rule, string $sw): string
    {
        if ($sw === 'projectiles' && $rule === 'no_thrown') {
            return 'thrown weapons';
        }
        return self::NOUN[$sw];
    }

    /**
     * $game: the core row (projectiles, spell_balls, siege, anchored_props, running_heavy, intensity, total_min, total_max,
     * field_w_ft, field_h_ft, battle_category) plus 'props' (list of kind, required).
     * $rules: list of {rule, value_int, value_text, note}.
     * $site: ['name' => ?string, 'playable_box' => ?[wFt, hFt], 'has_water' => bool, 'surface' => ?string].
     *
     * @return list<array{rule: string, level: string, field: string, message: string}>
     */
    public static function siteConflicts(array $game, array $rules, array $site = []): array
    {
        $by = [];
        foreach ($rules as $r) {
            $by[(string) $r['rule']] = $r;
        }
        $name = isset($site['name']) && $site['name'] !== '' ? (string) $site['name'] : null;
        $it   = $name ?? 'this site';
        $It   = $name ?? 'This site';
        $out  = [];
        $add  = static function (string $rule, string $level, string $field, string $msg) use (&$out): void {
            $out[] = ['rule' => $rule, 'level' => $level, 'field' => $field, 'message' => $msg];
        };
        // A pavement, indoor floor or gravel surface is a hard surface even when the rule was not ticked.
        if (!isset($by['hard_surface']) && in_array($site['surface'] ?? null, self::HARD_SURFACES, true)) {
            $by['hard_surface'] = ['rule' => 'hard_surface', 'value_int' => null, 'value_text' => '', 'note' => ''];
        }
        foreach (BattleGameCatalog::SITE_RULES as $key => [$label, $kind, $valType]) {
            if (!isset($by[$key])) {
                continue;
            }
            $r = $by[$key];
            if (isset(self::FORBIDS[$key])) {
                foreach (BattleGameCatalog::SITE_RULE_CHECKS[$key] as $sw) {
                    $noun = self::noun($key, $sw);
                    $v    = self::switchLevel($game, $sw);   // required | allowed | none | unset
                    if ($v === 'required') {
                        $add($key, 'conflict', $sw, 'This game needs ' . $noun . '. ' . $It . ' does not allow ' . self::FORBIDS[$key] . '.');
                    } elseif ($v === 'allowed') {
                        $add($key, 'adjust', $sw, ucfirst($noun) . " is optional in this game and not allowed here. This map will be marked 'no " . $noun . " at this site'.");
                    } elseif ($v === 'none') {
                        $add($key, 'fits', $sw, 'No ' . $noun . ' needed. Fits ' . $it . "'s rule.");
                    } else {
                        $add($key, 'ask', $sw, 'Does this game use ' . $noun . '? ' . $It . ' does not allow ' . self::FORBIDS[$key] . '.');
                    }
                }
            } elseif ($key === 'max_players') {
                $cap = $r['value_int'] ?? null;
                if ($cap === null) {
                    continue;
                }
                $cap = (int) $cap;
                $min = $game['total_min'] ?? null;
                $max = $game['total_max'] ?? null;
                if ($min !== null && (int) $min > $cap) {
                    $add($key, 'conflict', 'total_min', 'Needs at least ' . (int) $min . ' players. ' . $It . ' holds ' . $cap . '.');
                } elseif ($max === null || (int) $max > $cap) {
                    $add($key, 'adjust', 'total_max', 'Cap this map at ' . $cap . ' players.');
                } else {
                    $add($key, 'fits', 'total_max', 'Fits the ' . $cap . ' player limit.');
                }
            } elseif ($kind === 'soft') {
                $heavy = (int) ($game['running_heavy'] ?? 0) === 1;
                $hard  = ($game['intensity'] ?? null) !== null && (int) $game['intensity'] >= 4;
                if ($heavy || $hard) {
                    $why = $key === 'hard_surface' ? $It . ' has a hard surface.' : $It . ' is shared with the public.';
                    $add($key, 'warn', $heavy ? 'running_heavy' : 'intensity', 'This game has heavy running or high intensity. ' . $why);
                }
            } else {
                $msg = $label;
                if (($r['value_text'] ?? '') !== '') {
                    $msg .= ': ' . $r['value_text'];
                } elseif (($r['value_int'] ?? null) !== null) {
                    $msg .= ': ' . (int) $r['value_int'];
                }
                $add($key, 'info', '', $msg);
            }
        }
        // Drawing checks.
        $fw  = $game['field_w_ft'] ?? null;
        $fh  = $game['field_h_ft'] ?? null;
        $box = $site['playable_box'] ?? null;
        if ($fw !== null && $fh !== null && is_array($box)) {
            [$fw, $fh, $bw, $bh] = [(int) $fw, (int) $fh, (int) $box[0], (int) $box[1]];
            if (!(($fw <= $bw && $fh <= $bh) || ($fw <= $bh && $fh <= $bw))) {
                $add('drawing', 'warn', 'field_w_ft', 'This game wants a field of ' . $fw . ' x ' . $fh . ' ft. ' . $It . ' has about ' . $bw . ' x ' . $bh . ' ft playable.');
            }
        }
        if (($game['battle_category'] ?? '') === 'water_feature' && empty($site['has_water'])) {
            $add('drawing', 'warn', 'battle_category', 'This game is a water-feature battle and ' . $it . ' has no water drawn.');
        }
        return $out;
    }

    /** required | allowed | none | unset for a checked switch (anchored_props and props.structure are mapped onto the same four). */
    private static function switchLevel(array $game, string $sw): string
    {
        if ($sw === 'anchored_props') {
            $v = $game['anchored_props'] ?? null;
            return $v === null ? 'unset' : ((int) $v === 1 ? 'required' : 'none');
        }
        if ($sw === 'props.structure') {
            $any = false;
            foreach ($game['props'] ?? [] as $p) {
                if (($p['kind'] ?? '') !== 'structure') {
                    continue;
                }
                if ((int) ($p['required'] ?? 0) === 1) {
                    return 'required';
                }
                $any = true;
            }
            return $any ? 'allowed' : 'none';
        }
        $v = (string) ($game[$sw] ?? 'unset');
        return in_array($v, ['required', 'allowed', 'none'], true) ? $v : 'unset';
    }

    /** Sorted, comma-joined rule keys, at most 200 characters. */
    public static function layoutSiteRules(array $rules): string
    {
        $keys = array_values(array_unique(array_map(static fn ($r) => (string) $r['rule'], $rules)));
        sort($keys);
        return substr(implode(',', $keys), 0, 200);
    }

    /** [rule => number of layouts] from a list of layout site_rules strings. */
    public static function rollUp(array $siteRuleStrings): array
    {
        $out = [];
        foreach ($siteRuleStrings as $s) {
            foreach (array_unique(array_filter(explode(',', (string) $s), 'strlen')) as $rule) {
                $out[$rule] = ($out[$rule] ?? 0) + 1;
            }
        }
        ksort($out);
        return $out;
    }

    /** The value signature an ack records: "<value_int>|<value_text>". */
    public static function ruleSignature(array $rule): string
    {
        return (($rule['value_int'] ?? null) === null ? '' : (string) (int) $rule['value_int']) . '|' . (string) ($rule['value_text'] ?? '');
    }

    /** Acks still valid for the current rules: an ack whose rule is gone, or whose value changed, is dropped. */
    public static function validAcks(array $acks, array $rules): array
    {
        $sig = [];
        foreach ($rules as $r) {
            $sig[(string) $r['rule']] = self::ruleSignature($r);
        }
        $out = [];
        foreach ($acks as $a) {
            if (isset($sig[$a['rule'] ?? '']) && $sig[$a['rule']] === ($a['sig'] ?? null)) {
                $out[] = $a;
            }
        }
        return $out;
    }

    /** Conflicts with no acknowledgement. $acks should already be valid (validAcks). */
    public static function unackedConflicts(array $conflicts, array $acks): array
    {
        $ok = array_flip(array_map(static fn ($a) => (string) $a['rule'], $acks));
        return array_values(array_filter($conflicts, static fn ($c) => $c['level'] === 'conflict' && !isset($ok[$c['rule']])));
    }
}
