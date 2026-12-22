<?php

/**
 * BattleGameHints — CA-08: the sit-out estimate and advisory design hints, computed from a game document (the `core` fields and the
 * child lists). PURE: no database, no side effects; it never changes a game and never blocks a save. Cuttable with CA-08.
 *
 * Input: a BattleGame::get payload (core, objectives, restrictions, zones, html) or the edit form's document (same keys). When the
 * Markdown source is absent (a reader's payload has only the rendered html) the words are counted from the html's text.
 * Output: list<{code, text}>, at most one entry per code, in the order of CODES.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with `new X()`; the constructor stays public and default.
 */
final class BattleGameHints
{
    public const CODES = ['sitout_per_death', 'one_life_long_wait', 'pool_vs_players', 'footrace', 'briefing_long', 'count_mismatch'];

    /** Objective types where the fastest runner can decide the game. */
    private const FOOTRACE_TYPES = ['capture_flag', 'plant_deliver', 'payload_distance', 'collect_tokens'];

    /** A one-life game shorter than this does not keep the first players out waiting. */
    private const LONG_GAME_MINUTES = 8;
    private const WORDS_PER_MINUTE = 150;
    private const SECONDS_PER_ITEM = 20;
    private const DEFAULT_BRIEFING_MINUTES = 5;

    /** @return list<array{code: string, text: string}> */
    public static function for(array $game): array
    {
        $core = is_array($game['core'] ?? null) ? $game['core'] : [];
        $out  = [];
        $add  = static function (string $code, string $text) use (&$out): void {
            $out[$code] = ['code' => $code, 'text' => $text];
        };
        $int = static function ($v): ?int {
            return is_int($v) || (is_string($v) && preg_match('/^\d+$/', $v)) ? (int) $v : null;
        };
        $enum = static function ($v): string {
            return is_string($v) && $v !== '' ? $v : 'unset';
        };

        // 1. A death sits a player out.
        $secs = $int($core['respawn_seconds'] ?? null);
        if ($enum($core['respawn_trigger'] ?? null) === 'count' && $secs !== null && $secs > 0) {
            $add('sitout_per_death', 'Each death sits a player out about ' . self::duration($secs) . ' plus the walk back.');
        }

        // 2. One life and no rounds. Only a long game makes the first players out wait: a two-minute Ditch does not.
        if ($enum($core['lives_mode'] ?? null) === 'single' && in_array($enum($core['round_structure'] ?? null), ['single_continuous', 'unset'], true)) {
            $known = array_filter([$int($core['duration_max'] ?? null), $int($core['time_limit'] ?? null), $int($core['round_minutes_max'] ?? null)], static fn ($v) => $v !== null);
            if ($known) {
                if (max($known) > self::LONG_GAME_MINUTES) {
                    $add('one_life_long_wait', 'One life and no rounds: the first players out may wait up to ' . max($known) . ' minutes.');
                }
            } elseif (is_array($game['modes'] ?? null)) {
                // No length written down: a game played as Ditch is short. Without the modes list (the edit form does not send it) say nothing.
                $ditch = false;
                foreach ($game['modes'] as $m) {
                    if (is_array($m) && ($m['mode'] ?? null) === 'ditch') {
                        $ditch = true;
                    }
                }
                if (!$ditch) {
                    $add('one_life_long_wait', 'One life and no rounds: the first players out wait for the whole game.');
                }
            }
        }

        // 3. A team pool smaller than the team. players_max is per side when count_basis is per_team, and means nothing per role.
        $pool  = $int($core['lives_count'] ?? null);
        $basis = $enum($core['count_basis'] ?? null);
        $max   = $int($core['players_max'] ?? null);
        if ($enum($core['lives_mode'] ?? null) === 'team_pool' && $pool !== null && $max !== null && $max > 0 && $basis !== 'per_role') {
            $teams = $int($core['team_count_max'] ?? null) ?: ($int($core['team_count_min'] ?? null) ?: count(array_filter((array) ($game['teams'] ?? []), 'is_array')));
            if ($basis === 'per_team') {
                $per = $max;
            } else {
                [, $total] = BattleGameCatalog::deriveTotals($core, array_values(array_filter((array) ($game['teams'] ?? []), 'is_array')), array_values(array_filter((array) ($game['roles'] ?? []), 'is_array')));
                $total = $total ?? $max;
                $per   = $teams >= 2 ? (int) ceil($total / $teams) : $total;
            }
            if ($pool < $per) {
                $add('pool_vs_players', 'A pool of ' . $pool . ' for up to ' . $per . ' players' . ($teams >= 2 || $basis === 'per_team' ? ' a side' : '') . ' is under one life each.');
            }
        }

        // 4. A footrace.
        if (!empty($core['running_heavy']) && $core['running_heavy'] !== '0') {
            foreach ((array) ($game['objectives'] ?? []) as $o) {
                if (is_array($o) && in_array((string) ($o['type'] ?? ''), self::FOOTRACE_TYPES, true)) {
                    $add('footrace', 'This is a footrace: the fastest runner may decide it.');
                    break;
                }
            }
        }

        // 5. A long briefing.
        $items = count(array_filter((array) ($game['objectives'] ?? []), 'is_array')) + count(array_filter((array) ($game['restrictions'] ?? []), 'is_array'))
            + count(array_filter((array) ($game['zones'] ?? []), 'is_array'));
        $words = self::words(self::text($game, 'rules_md', 'rules')) + self::words(self::text($game, 'win_md', 'win'));
        $seconds = (int) ceil($words / self::WORDS_PER_MINUTE * 60) + self::SECONDS_PER_ITEM * $items;
        $limit = $int($core['briefing_minutes'] ?? null);
        $limit = $limit === null || $limit <= 0 ? self::DEFAULT_BRIEFING_MINUTES : $limit;
        if ($seconds > $limit * 60) {
            $add('briefing_long', 'Explaining this takes about ' . (int) ceil($seconds / 60) . ' minutes.');
        }

        // 6. A count in the text that is longer than the respawn count.
        if ($secs !== null && $secs > 0) {
            $sources = [];
            foreach ((array) ($game['zones'] ?? []) as $z) {
                if (is_array($z)) {
                    $sources[] = ['A zone', (string) ($z['effect'] ?? '')];
                }
            }
            foreach ((array) ($game['restrictions'] ?? []) as $r) {
                if (is_array($r)) {
                    $sources[] = ['A rule', (string) ($r['note'] ?? '')];
                }
            }
            foreach ($sources as [$who, $text]) {
                if (preg_match_all('/(\d{1,4})\s*-?\s*count\b/iu', $text, $m)) {
                    foreach ($m[1] as $n) {
                        if ((int) $n > $secs) {
                            $add('count_mismatch', $who . " says '" . (int) $n . " count' but respawn is a " . $secs . ' count.');
                            break 2;
                        }
                    }
                }
            }
        }

        $ordered = [];
        foreach (self::CODES as $c) {
            if (isset($out[$c])) {
                $ordered[] = $out[$c];
            }
        }
        return $ordered;
    }

    /** "60 seconds", "90 seconds", "2 minutes", "2.5 minutes". */
    public static function duration(int $secs): string
    {
        if ($secs < 120) {
            return $secs . ' second' . ($secs === 1 ? '' : 's');
        }
        $m = round($secs / 60, 1);
        return rtrim(rtrim(number_format($m, 1, '.', ''), '0'), '.') . ' minutes';
    }

    /** The Markdown source, else the plain text of the rendered html. */
    private static function text(array $game, string $mdKey, string $htmlKey): string
    {
        $core = is_array($game['core'] ?? null) ? $game['core'] : [];
        if (isset($core[$mdKey]) && is_string($core[$mdKey])) {
            return $core[$mdKey];
        }
        $html = is_array($game['html'] ?? null) ? ($game['html'][$htmlKey] ?? '') : '';
        return is_string($html) ? html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8') : '';
    }

    private static function words(string $s): int
    {
        $parts = preg_split('/\s+/u', trim($s), -1, PREG_SPLIT_NO_EMPTY);
        return $parts === false ? 0 : count($parts);
    }
}
