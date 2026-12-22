<?php

/**
 * BattleGameCard — CA-01, the game card and briefing sheet (phase 9, spec 17.1). Cuttable: nothing in the core refers to it.
 *
 * `build()` and `scoreGrid()` are pure: they read only the stored fields of a BattleGame::get payload and invent no text. Every
 * string they return is plain text; the template escapes it. `forPage()` is the one method that touches the domain: it reads the
 * game through BattleGame::get and its layouts through BattleGameLayout::listForGame (never editorContext), strips what a card
 * must not carry (acknowledgements, site rules, the base field's name and notes) and, only when the viewer holds the share link or
 * manages the game and a link is on, draws a QR code of that link.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with `new X()`; the constructor stays public and default.
 */
final class BattleGameCard
{
    /** More front lines than this and the briefing may take longer than five minutes to give. */
    public const LONG_BRIEFING_LINES = 12;
    /** Rows of the blank tally grid on the back. */
    public const TALLY_ROWS = 10;
    public const FFA_ROWS = 8;
    /** Longest "Rules" block on the front, in lines, so the front stays one page. */
    public const RULES_LINES = 5;
    /** Longest walk checklist on the back. */
    public const WALK_LINES = 24;

    // -----------------------------------------------------------------------
    // Pure
    // -----------------------------------------------------------------------

    /**
     * The card, as plain text. $game is the BattleGame::get payload; $mode is a mode key of the game, or ''.
     *
     * @return array{front: array, back: array, long_briefing: bool, front_lines: int, mode: string}
     */
    public static function build(array $game, string $mode = ''): array
    {
        $core    = (array) ($game['core'] ?? []);
        $modes   = (array) ($game['modes'] ?? []);
        $teams   = (array) ($game['teams'] ?? []);
        $mode    = self::modeOf($modes, $mode);
        $zones   = [];
        foreach ((array) ($game['zones'] ?? []) as $z) {
            $kind = self::label('ZONE_KINDS', (string) ($z['kind'] ?? ''));
            $name = trim((string) ($z['name'] ?? ''));
            $line = $name === '' ? $kind : ($kind === '' || strcasecmp($kind, $name) === 0 ? $name : $name . ' (' . $kind . ')');
            if ((string) ($z['effect'] ?? '') !== '') {
                $line .= ': ' . $z['effect'];
            }
            if ($line !== '') {
                $zones[] = $line;
            }
        }
        $teamRows = [];
        foreach ($teams as $t) {
            $color = (string) ($t['color'] ?? '');
            $teamRows[] = [
                'name'        => (string) ($t['name'] ?? ''),
                'color'       => isset(BattleGameCatalog::TEAM_COLORS[$color]) ? $color : '',
                'color_label' => isset(BattleGameCatalog::TEAM_COLORS[$color]) ? (string) BattleGameCatalog::TEAM_COLORS[$color]['label'] : '',
                'note'        => (string) ($t['note'] ?? ''),
            ];
        }
        $front = [
            'title'     => (string) ($core['title'] ?? ''),
            'objective' => self::objective($game),
            'teams'     => $teamRows,
            'modifier'  => !empty($core['is_modifier']) && (string) $core['is_modifier'] !== '0',
            'objectives' => self::objectiveLines($game),
            'lives'     => self::lives($core, (array) ($game['roles'] ?? []), $teams),
            'respawn'   => self::respawn($core, $modes, $mode),
            'refresh'   => self::refresh($core),
            'win'       => self::win($core),
            'ends'      => self::ends($core),
            'restrictions' => self::restrictions($game),
            'zones'     => $zones,
            'chants'    => self::chants($game),
        ];
        $html  = (array) ($game['html'] ?? []);
        // What a reeve says before lay on, and the short rules, belong on the front with the other things read aloud.
        $front['safety'] = self::plainLines((string) ($html['safety'] ?? ''));
        $front['rules']  = array_slice(self::plainLines((string) ($html['rules'] ?? '')), 0, self::RULES_LINES);
        $lines = count($front['teams']) + count($front['zones']) + count($front['chants']) + count($front['objectives']) + count($front['restrictions'])
            + count($front['safety']) + count($front['rules']);
        foreach (['objective', 'lives', 'respawn', 'refresh', 'win', 'ends'] as $k) {
            $lines += $front[$k] !== '' ? 1 : 0;
        }
        $props = [];
        foreach ((array) ($game['props'] ?? []) as $p) {
            $qty = '';
            if (($p['quantity'] ?? null) !== null) {
                $qty = $p['quantity'] . ' per ' . preg_replace('/^an? /', '', (string) (BattleGameCatalog::PER[$p['quantity_per'] ?? 'game'] ?? 'game'));
            }
            $props[] = [
                'label' => (string) ($p['label'] ?? ''), 'kind' => self::label('PROP_KINDS', (string) ($p['kind'] ?? '')), 'quantity' => $qty,
                'required' => !empty($p['required']), 'substitute' => (string) ($p['substitute'] ?? ''),
            ];
        }
        $staff = [];
        foreach ((array) ($game['staff'] ?? []) as $s) {
            $staff[] = trim(self::label('STAFF_ROLES', (string) ($s['role'] ?? '')) . ' x' . max(1, (int) ($s['quantity'] ?? 1)) . ((string) ($s['note'] ?? '') !== '' ? ': ' . $s['note'] : ''));
        }
        return [
            'front' => $front,
            'back'  => [
                'setup'      => self::plainLines((string) ($html['setup'] ?? '')),
                'props'      => $props,
                'staff'      => $staff,
                'score_grid' => self::scoreGrid($game),
                'safety'     => $front['safety'],   // kept for readers of the old shape; the card prints it on the front
            ],
            'long_briefing' => $lines > self::LONG_BRIEFING_LINES,
            'front_lines'   => $lines,
            'mode'          => $mode,
        ];
    }

    /**
     * The blank scoring grid: one tally column per team (a player column for free-for-all, 8 blank rows), a time column per team when the
     * game is won on time held or defended.
     *
     * @return array{columns: list<string>, rows: int, time_column: bool}
     */
    public static function scoreGrid(array $game): array
    {
        $core = (array) ($game['core'] ?? []);
        $time = in_array((string) ($core['win_metric'] ?? ''), ['hold_time', 'defense_time'], true);
        if ((string) ($core['team_structure'] ?? '') === 'free_for_all') {
            return ['columns' => ['Player', 'Tally'], 'rows' => self::FFA_ROWS, 'time_column' => $time];
        }
        $cols = [];
        foreach ((array) ($game['teams'] ?? []) as $t) {
            if ((string) ($t['name'] ?? '') !== '') {
                $cols[] = (string) $t['name'];
            }
        }
        if (!$cols) {
            $cols = ['Team A', 'Team B'];
        }
        return ['columns' => $cols, 'rows' => self::TALLY_ROWS, 'time_column' => $time];
    }

    /**
     * The walk before lay on: a checkbox line for each labelled hazard and no-go zone of the field, each boundary, wall, barricade or cone
     * of the layout, and each team's start, spawn, respawn or base. Labels only, never a note; unlabelled boundaries are counted by type.
     * Either document may be null. $teams maps team id to name for the spawn lines.
     *
     * @param array<int, string> $teams
     * @return list<string> e.g. "[ ] Hazard: Creek", "[ ] No-go: Parking lot", "[ ] Red spawn placed"
     */
    public static function walkList(?array $layoutDoc, ?array $baseDoc, array $teams = []): array
    {
        $clean = static fn ($v): string => mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', is_scalar($v) ? (string) $v : '')), 0, 60);
        $lines = [];
        $add   = static function (string $l) use (&$lines): void {
            if (!in_array($l, $lines, true)) {
                $lines[] = $l;
            }
        };
        foreach ((array) ($baseDoc['nogo'] ?? []) as $z) {
            if (is_array($z) && $clean($z['name'] ?? '') !== '') {
                $add('[ ] No-go: ' . $clean($z['name']));
            }
        }
        foreach ((array) ($baseDoc['layers'] ?? []) as $layer) {
            foreach ((array) ($layer['elements'] ?? []) as $e) {
                if (is_array($e) && ($e['type'] ?? '') === 'hazard' && $clean($e['name'] ?? '') !== '') {
                    $add('[ ] Hazard: ' . $clean($e['name']));
                }
            }
        }
        $kinds = ['boundary' => 'Boundary', 'wall' => 'Wall', 'barricade' => 'Barricade', 'cone' => 'Cone'];
        $unnamed = [];
        $starts  = [];
        foreach (['base' => $baseDoc, 'layout' => $layoutDoc] as $which => $doc) {
            foreach ((array) ($doc['layers'] ?? []) as $layer) {
                foreach ((array) ($layer['elements'] ?? []) as $e) {
                    if (!is_array($e)) {
                        continue;
                    }
                    $type = (string) ($e['type'] ?? '');
                    if (isset($kinds[$type])) {
                        if ($clean($e['name'] ?? '') !== '') {
                            $add('[ ] ' . $kinds[$type] . ': ' . $clean($e['name']));
                        } else {
                            $unnamed[$type] = ($unnamed[$type] ?? 0) + 1;
                        }
                    } elseif ($which === 'layout' && in_array($type, ['team_start', 'spawn', 'respawn', 'base'], true) && ($e['team_id'] ?? null) !== null) {
                        $tid  = (int) $e['team_id'];
                        $name = isset($teams[$tid]) && trim((string) $teams[$tid]) !== '' ? $clean($teams[$tid]) : 'Team ' . $tid;
                        $starts[$name . '|' . $type] = $name . ' ' . ['team_start' => 'start', 'spawn' => 'spawn', 'respawn' => 'respawn', 'base' => 'base'][$type] . ' placed';
                    }
                }
            }
        }
        foreach ($kinds as $type => $label) {
            if (!empty($unnamed[$type])) {
                $add('[ ] ' . $label . ($unnamed[$type] > 1 ? 's' : '') . ' set' . ($unnamed[$type] > 1 ? ' (' . $unnamed[$type] . ')' : ''));
            }
        }
        foreach ($starts as $l) {
            $add('[ ] ' . $l);
        }
        return array_slice($lines, 0, self::WALK_LINES);
    }

    /** Plain text lines of rendered Markdown HTML (list markers and tags removed), at most 40 lines of 300 characters. */
    public static function plainLines(string $html): array
    {
        if (trim($html) === '') {
            return [];
        }
        $t = (string) preg_replace('~</(p|li|h[1-6]|div|tr|blockquote|ul|ol)>|<br\s*/?>~i', "\n", $html);
        $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $out = [];
        foreach (preg_split('/\R/u', $t) ?: [] as $line) {
            $line = trim((string) preg_replace('/^\s*(?:[-*+]|\d+[.)])\s+/u', '', trim($line)));
            if ($line !== '') {
                $out[] = mb_substr($line, 0, 300);
            }
            if (count($out) >= 40) {
                break;
            }
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Pure helpers
    // -----------------------------------------------------------------------

    private static function label(string $const, string $key): string
    {
        $name = BattleGameCatalog::class . '::' . $const;
        if ($key === '' || !defined($name)) {
            return '';
        }
        $v = constant($name)[$key] ?? '';
        return is_array($v) ? (string) ($v['label'] ?? '') : (string) $v;
    }

    private static function unset($v): bool
    {
        return $v === null || $v === '' || $v === 'unset';
    }

    /** The chosen mode if the game has it, else ''. */
    private static function modeOf(array $modes, string $mode): string
    {
        foreach ($modes as $m) {
            if (($m['mode'] ?? null) === $mode) {
                return $mode;
            }
        }
        return '';
    }

    private static function lcFirst(string $s): string
    {
        return $s === '' ? '' : mb_strtolower(mb_substr($s, 0, 1)) . mb_substr($s, 1);
    }

    private static function objective(array $game): string
    {
        $core = (array) ($game['core'] ?? []);
        if (trim((string) ($core['summary'] ?? '')) !== '') {
            return trim((string) $core['summary']);
        }
        foreach ((array) ($game['objectives'] ?? []) as $o) {
            if (($o['role'] ?? 'win') === 'win') {
                return (string) ($o['label'] ?? '') !== '' ? (string) $o['label'] : self::label('OBJECTIVE_TYPES', (string) ($o['type'] ?? ''));
            }
        }
        return '';
    }

    /**
     * One line per win objective when they differ by team ("Attackers: Strike the target") or are staged ("First: ...", "Then: ..."),
     * else none: a single objective is the front's objective line. Secondary objectives are listed only when they carry a stage.
     *
     * @return list<string>
     */
    private static function objectiveLines(array $game): array
    {
        $teamName = [];
        foreach ((array) ($game['teams'] ?? []) as $t) {
            if (trim((string) ($t['name'] ?? '')) !== '') {
                if ((int) ($t['id'] ?? 0) > 0) {
                    $teamName[(int) $t['id']] = trim((string) $t['name']);
                }
            }
        }
        $rows = [];
        $teams = [];
        $staged = false;
        foreach ((array) ($game['objectives'] ?? []) as $i => $o) {
            $role  = (string) ($o['role'] ?? 'win');
            $stage = isset($o['stage']) && is_numeric($o['stage']) && (int) $o['stage'] > 0 ? (int) $o['stage'] : null;
            if ($role !== 'win' && ($role !== 'secondary' || $stage === null)) {
                continue;
            }
            $label = (string) ($o['label'] ?? '') !== '' ? (string) $o['label'] : self::label('OBJECTIVE_TYPES', (string) ($o['type'] ?? ''));
            if ($label === '') {
                continue;
            }
            $team = (int) ($o['team_id'] ?? 0) > 0 ? ($teamName[(int) $o['team_id']] ?? '') : '';
            if ($role === 'win') {
                $teams[$team] = true;
            }
            $staged = $staged || $stage !== null;
            $rows[] = ['i' => $i, 'stage' => $stage, 'team' => $team, 'label' => $label, 'role' => $role];
        }
        $differ = count($teams) > 1 || (count($teams) === 1 && !isset($teams['']) && count(array_filter($rows, static fn ($r) => $r['role'] === 'win')) > 1);
        if (!$staged && !$differ) {
            return [];
        }
        usort($rows, static fn ($a, $b) => [$a['stage'] ?? PHP_INT_MAX, $a['i']] <=> [$b['stage'] ?? PHP_INT_MAX, $b['i']]);
        $out = [];
        $seen = [];
        $first = true;
        foreach ($rows as $r) {
            $text = ($r['team'] !== '' ? $r['team'] . ': ' : '') . $r['label'] . ($r['role'] === 'secondary' ? ' (bonus)' : '');
            if ($r['stage'] !== null) {
                $head = isset($seen[$r['stage']]) ? 'At the same time' : ($first ? 'First' : 'Then');
                $first = false;
                $seen[$r['stage']] = true;
                $text = $head . ': ' . $text;
            }
            $out[] = $text;
        }
        return $out;
    }

    /** "Banned: Archer (class)", "Limited: Shield (equipment), 2 per team, Defenders only", one line per rule. @return list<string> */
    private static function restrictions(array $game): array
    {
        $teamName = [];
        foreach ((array) ($game['teams'] ?? []) as $t) {
            if (trim((string) ($t['name'] ?? '')) !== '') {
                if ((int) ($t['id'] ?? 0) > 0) {
                    $teamName[(int) $t['id']] = trim((string) $t['name']);
                }
            }
        }
        $out = [];
        foreach ((array) ($game['restrictions'] ?? []) as $r) {
            $rule = self::label('RESTRICTION_RULES', (string) ($r['rule'] ?? ''));
            $kind = self::label('RESTRICTION_KINDS', (string) ($r['kind'] ?? ''));
            $subj = trim((string) ($r['subject'] ?? ''));
            if ($rule === '' || ($subj === '' && $kind === '')) {
                continue;
            }
            $line = $rule . ': ' . ($subj !== '' ? $subj . ($kind !== '' ? ' (' . self::lcFirst($kind) . ')' : '') : $kind);
            if (($r['limit_count'] ?? null) !== null) {
                $line .= ', ' . (int) $r['limit_count'] . ' per ' . preg_replace('/^an? /', '', (string) (BattleGameCatalog::PER[$r['limit_per'] ?? 'game'] ?? 'game'));
            }
            if (($r['max_level'] ?? null) !== null) {
                $line .= ', up to level ' . (int) $r['max_level'];
            }
            $team = (int) ($r['team_id'] ?? 0) > 0 ? ($teamName[(int) $r['team_id']] ?? '') : '';
            if ($team !== '') {
                $line .= ', ' . $team . ' only';
            }
            if (trim((string) ($r['note'] ?? '')) !== '') {
                $line .= ' (' . trim((string) $r['note']) . ')';
            }
            $out[] = $line;
        }
        return array_slice($out, 0, 20);
    }

    /** How it ends: the round structure, the number of rounds, the time limit. "Halves, 2 rounds; time limit 15 minutes". */
    private static function ends(array $core): string
    {
        $parts = [];
        $rs = $core['round_structure'] ?? null;
        $rounds = ($core['rounds_count'] ?? null) !== null ? (int) $core['rounds_count'] : null;
        if (!self::unset($rs)) {
            $label = self::label('ROUND_STRUCTURES', (string) $rs);
            if ($label !== '') {
                if ($rounds !== null && $rs === 'best_of_n') {
                    $label = 'Best of ' . $rounds;
                    $rounds = null;
                }
                $parts[] = $label . ($rounds !== null ? ', ' . $rounds . ' round' . ($rounds === 1 ? '' : 's') : '');
                $rounds = null;
            }
        }
        if ($rounds !== null) {
            $parts[] = $rounds . ' round' . ($rounds === 1 ? '' : 's');
        }
        // win() already says the time limit when the game is won on a metric.
        if (($core['time_limit'] ?? null) !== null && !str_contains(self::win($core), 'time limit')) {
            $max = ($core['time_limit_max'] ?? null) !== null && (int) $core['time_limit_max'] > (int) $core['time_limit'] ? ' to ' . (int) $core['time_limit_max'] : '';
            $parts[] = 'time limit ' . (int) $core['time_limit'] . $max . ' minutes';
        }
        return implode('; ', $parts);
    }

    /** Lives overrides: [name, mode, count] for each team or role whose own lives differ from the core's. */
    private static function livesOverrides(array $core, array $rows): array
    {
        $mode = (string) ($core['lives_mode'] ?? '');
        $n    = ($core['lives_count'] ?? null) !== null ? (int) $core['lives_count'] : null;
        $out  = [];
        foreach ($rows as $r) {
            $name = trim((string) ($r['name'] ?? ''));
            $rm   = (string) ($r['lives_mode'] ?? '');
            $rn   = ($r['lives_count'] ?? null) !== null ? (int) $r['lives_count'] : null;
            if ($name === '' || ($rm === '' && $rn === null)) {
                continue;
            }
            $em = $rm !== '' ? $rm : $mode;
            $en = $rn ?? $n;
            if ($rm === '' && $mode === 'role_specific' && $rn !== null) {
                $em = 'fixed_per_player';   // a count on a role of a "depends on role" game is that role's own lives
            } elseif ($rm === '' && $rn !== null && !in_array($mode, ['fixed_per_player', 'team_pool'], true)) {
                $em = 'fixed_per_player';   // a mode with no count of its own cannot carry one: the count is the row's lives
            }
            if ($em === 'role_specific' || ($em === $mode && $en === $n && $mode !== 'role_specific')) {
                continue;
            }
            $out[] = [$name, $em, $en, trim((string) ($r['lives_formula'] ?? ''))];
        }
        return $out;
    }

    private static function livesText(string $mode, ?int $n, string $formula = ''): string
    {
        switch ($mode) {
            case 'unlimited':
                return 'unlimited lives';
            case 'single':
                return 'one life';
            case 'single_per_round':
                return 'one life a round';
            case 'fixed_per_player':
                return $n !== null ? ($n === 1 ? 'one life' : $n . ' lives') : ($formula !== '' ? 'lives (' . $formula . ')' : '');
            case 'team_pool':
                return $n !== null ? 'a pool of ' . $n . ' lives' : ($formula !== '' ? 'a pool of lives (' . $formula . ')' : '');
        }
        return '';
    }

    private static function lives(array $core, array $roles, array $teams = []): string
    {
        $mode = $core['lives_mode'] ?? null;
        $n       = ($core['lives_count'] ?? null) !== null ? (int) $core['lives_count'] : null;
        $formula = trim((string) ($core['lives_formula'] ?? ''));
        $byTeam = self::livesOverrides($core, $teams);
        $byRole = self::livesOverrides($core, $roles);
        $over = array_merge($byTeam, $byRole);
        $clauses = [];
        foreach ($over as $o) {
            $t = self::livesText((string) $o[1], $o[2], (string) $o[3]);
            if ($t !== '' && !in_array($o[0] . ' ' . $t, $clauses, true)) {
                $clauses[] = $o[0] . ' ' . $t;
            }
        }
        if (self::unset($mode)) {
            return $clauses ? implode('; ', $clauses) : '';
        }
        switch ($mode) {
            case 'unlimited':
                $s = 'Unlimited lives';
                break;
            case 'single':
                $s = 'One life';
                break;
            case 'single_per_round':
                $s = 'One life a round';
                break;
            case 'fixed_per_player':
                $s = $n !== null ? ($n === 1 ? 'One life each' : $n . ' lives each') : 'A fixed number of lives each';
                break;
            case 'team_pool':
                $s = $n !== null ? 'A shared pool of ' . $n . ' lives per team' : 'A shared pool of lives per team';
                break;
            case 'role_specific':
                // Review game-wright-01: Castle Defense sets its lives per team, so "depend on role" named the wrong thing.
                $s = $byTeam && !$byRole ? 'Lives depend on team' : ($byTeam ? 'Lives depend on team and role' : 'Lives depend on role');
                break;
            default:
                $s = self::label('LIVES_MODES', (string) $mode);
        }
        if ($formula !== '') {
            $s .= ' (' . $formula . ')';
        }
        if ($clauses) {
            $s .= ($mode === 'role_specific' ? ': ' : '; ') . implode('; ', $clauses);
        }
        return $s;
    }

    private static function countText($seconds, $max): string
    {
        if ($seconds === null) {
            return '';
        }
        return ((int) $seconds) . ($max !== null && (int) $max > (int) $seconds ? ' to ' . (int) $max : '') . ' count';
    }

    /** "15 count, at base"; the chosen mode's own count replaces it, the other modes' are listed ("60 count when played as Full class"). */
    private static function respawn(array $core, array $modes, string $mode): string
    {
        $trigger = $core['respawn_trigger'] ?? null;
        if (self::unset($trigger)) {
            return '';
        }
        $count = $trigger === 'count' ? self::countText($core['respawn_seconds'] ?? null, $core['respawn_seconds_max'] ?? null) : '';
        $base  = $count !== '' ? $count : self::label('RESPAWN_TRIGGERS', (string) $trigger);
        if ($trigger === 'timed_wave' && ($core['respawn_seconds'] ?? null) !== null && (int) $core['respawn_seconds'] > 0) {
            $base = 'A wave every ' . (int) $core['respawn_seconds'] . ' seconds';
        } elseif ($trigger === 'count_by_hit_severity' && ($core['respawn_seconds'] ?? null) !== null) {
            $base = self::countText($core['respawn_seconds'], $core['respawn_seconds_max'] ?? null) . ' by hit';
        }
        $by    = [];
        foreach ($modes as $m) {
            if (($m['respawn_seconds'] ?? null) !== null && isset($m['mode'])) {
                $by[(string) $m['mode']] = ((int) $m['respawn_seconds']) . ' count';
            }
        }
        if ($mode !== '' && isset($by[$mode])) {
            $base = $by[$mode];
        }
        $loc = self::unset($core['respawn_location'] ?? null) ? '' : self::lcFirst(self::label('RESPAWN_LOCATIONS', (string) $core['respawn_location']));
        $s   = $base . ($loc !== '' ? ', ' . $loc : '');
        if ($mode === '' && $by) {
            $others = [];
            foreach ($by as $k => $v) {
                if ($v !== $count) {
                    $others[] = $v . ' when played as ' . self::label('MODES', $k);
                }
            }
            if ($others) {
                $s .= '; ' . implode('; ', $others);
            }
        } elseif ($mode !== '' && isset($by[$mode])) {
            $s .= ' (' . self::label('MODES', $mode) . ')';
        }
        return $s;
    }

    private static function refresh(array $core): string
    {
        $t = $core['refresh_trigger'] ?? null;
        if (self::unset($t)) {
            return '';
        }
        $s = self::label('REFRESH_TRIGGERS', (string) $t);
        if (BattleGameCatalog::REFRESH_VALUE_UNITS[$t] ?? null) {
            if (($core['refresh_value'] ?? null) !== null) {
                // "Every N minutes" with the stored number in place of the N.
                $s = (string) preg_replace('/\bN\b/', (string) (int) $core['refresh_value'], $s, 1, $n);
                if ($n === 0) {
                    $s .= ' (' . (int) $core['refresh_value'] . ' ' . BattleGameCatalog::REFRESH_VALUE_UNITS[$t] . ')';
                }
            }
        }
        return $s;
    }

    private static function win(array $core): string
    {
        $m = $core['win_metric'] ?? null;
        if (self::unset($m)) {
            return '';
        }
        $s = self::label('WIN_METRICS', (string) $m);
        if (($core['win_score_target'] ?? null) !== null) {
            $s .= ': ' . (int) $core['win_score_target'] . (($core['win_margin'] ?? null) !== null ? ', win by ' . (int) $core['win_margin'] : '');
        }
        if (($core['time_limit'] ?? null) !== null) {
            $s .= ' (time limit ' . (int) $core['time_limit'] . ' minutes)';
        }
        return $s;
    }

    /** Chant and call lines that are already written down: any objective text parameter, zone effect or note that mentions a chant. */
    private static function chants(array $game): array
    {
        $out = [];
        $add = static function ($text) use (&$out): void {
            $text = trim((string) $text);
            if ($text !== '' && preg_match('/\bchant/i', $text) && !in_array($text, $out, true) && count($out) < 8) {
                $out[] = $text;
            }
        };
        foreach ((array) ($game['objectives'] ?? []) as $o) {
            foreach ((array) ($o['params'] ?? []) as $v) {
                if (is_string($v)) {
                    $add($v);
                }
            }
            $add($o['note'] ?? '');
        }
        foreach ((array) ($game['zones'] ?? []) as $z) {
            $add($z['effect'] ?? '');
        }
        foreach (['objects' => 'note', 'restrictions' => 'note', 'props' => 'note'] as $list => $k) {
            foreach ((array) ($game[$list] ?? []) as $r) {
                $add($r[$k] ?? '');
            }
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // The page (touches the domain, never SQL)
    // -----------------------------------------------------------------------

    /**
     * Everything the card page needs, for a viewer: Status 1 "Battle game not found." when they cannot see the game (a hidden game is
     * answered as a missing one). The layout is the first one, or $layoutId, read through listForGame and stripped to what is drawn;
     * the QR is drawn only for a link holder, or for the owner when a link is on.
     *
     * @return array Status, Error | Status 0, Game, Card, Layout (null|{id,name,doc,base_doc}), Qr (null|data URI), ShareSlug (null|string), Layouts (id+name list)
     */
    public static function forPage(int $gameId, int $uid, ?string $slug, string $mode, int $layoutId, string $shareBase): array
    {
        $bg = new BattleGame();
        $r  = $bg->get($gameId, $uid, $slug);
        if ((int) ($r['Status'] ?? 1) !== 0) {
            return ['Status' => 1, 'Error' => 'Battle game not found.'];
        }
        $game = $r['Game'];
        $shareSlug = null;
        if (!empty($game['via_slug']) && $slug !== null) {
            $shareSlug = $slug;
        } elseif (!empty($game['can_edit']) && is_string($game['share_slug'] ?? null) && $game['share_slug'] !== '') {
            $shareSlug = $game['share_slug'];
        }
        unset($game['share_slug']);   // the page never carries a stored slug; only the QR does
        $layout  = null;
        $layouts = [];
        $list    = (new BattleGameLayout())->listForGame($gameId, $bg->viewer($uid, $slug));
        foreach ((int) ($list['Status'] ?? 1) === 0 ? $list['Layouts'] : [] as $l) {
            $layouts[] = ['id' => (int) $l['id'], 'name' => (string) $l['name']];
            if ($layout === null && ($layoutId === 0 || $layoutId === (int) $l['id'])) {
                // What is drawn and nothing else: no acknowledgements, no site rules, no base name, address or notes.
                $layout = ['id' => (int) $l['id'], 'name' => (string) $l['name'], 'doc' => $l['doc'], 'base_doc' => $l['base']['doc'] ?? null];
            }
        }
        $teamNames = [];
        foreach ((array) ($game['teams'] ?? []) as $t) {
            $teamNames[(int) ($t['id'] ?? 0)] = (string) ($t['name'] ?? '');
        }
        $qr = $shareSlug !== null ? self::qrDataUri($shareBase . 'BattleGame/s/' . rawurlencode($shareSlug)) : null;
        $ldoc = $layout !== null ? (is_string($layout['doc']) ? json_decode($layout['doc'], true) : $layout['doc']) : null;
        $bdoc = $layout !== null ? (is_string($layout['base_doc']) ? json_decode($layout['base_doc'], true) : $layout['base_doc']) : null;
        return [
            'Status' => 0, 'Error' => '', 'Game' => $game, 'Card' => self::build($game, $mode), 'Layout' => $layout, 'Layouts' => $layouts,
            'ShareSlug' => $shareSlug, 'Qr' => $qr,
            // Without a QR the card still says where the full rules are: the game's address, printed as text (for a link holder, the link).
            'Address' => $qr === null ? $shareBase . 'BattleGame/' . ($shareSlug !== null ? 's/' . rawurlencode($shareSlug) : 'game/' . (int) $gameId) : null,
            'Walk' => $layout !== null ? self::walkList(is_array($ldoc) ? $ldoc : null, is_array($bdoc) ? $bdoc : null, $teamNames) : [],
        ];
    }

    /** A PNG data URI of a QR code for $url, or null when the image library is missing. Writes a temp file and removes it. */
    public static function qrDataUri(string $url): ?string
    {
        if (!function_exists('imagecreate') || !is_file(DIR_LIB . 'phpqrcode/phpqrcode.php')) {
            return null;
        }
        require_once DIR_LIB . 'phpqrcode/phpqrcode.php';
        $tmp = tempnam(sys_get_temp_dir(), 'bglqr');
        if ($tmp === false) {
            return null;
        }
        try {
            QRcode::png($url, $tmp, QR_ECLEVEL_M, 4, 2);
            $png = (string) file_get_contents($tmp);
        } catch (Throwable $e) {
            return null;
        } finally {
            @unlink($tmp);
        }
        return $png !== '' ? 'data:image/png;base64,' . base64_encode($png) : null;
    }
}
