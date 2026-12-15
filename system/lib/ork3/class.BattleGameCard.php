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
            'lives'     => self::lives($core, (array) ($game['roles'] ?? [])),
            'respawn'   => self::respawn($core, $modes, $mode),
            'refresh'   => self::refresh($core),
            'win'       => self::win($core),
            'zones'     => $zones,
            'chants'    => self::chants($game),
        ];
        $lines = count($front['teams']) + count($front['zones']) + count($front['chants']);
        foreach (['objective', 'lives', 'respawn', 'refresh', 'win'] as $k) {
            $lines += $front[$k] !== '' ? 1 : 0;
        }
        $html  = (array) ($game['html'] ?? []);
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
                'safety'     => self::plainLines((string) ($html['safety'] ?? '')),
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

    private static function lives(array $core, array $roles): string
    {
        $mode = $core['lives_mode'] ?? null;
        if (self::unset($mode)) {
            return '';
        }
        $n       = ($core['lives_count'] ?? null) !== null ? (int) $core['lives_count'] : null;
        $formula = trim((string) ($core['lives_formula'] ?? ''));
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
                $parts = [];
                foreach ($roles as $r) {
                    if (($r['lives_count'] ?? null) !== null && (string) ($r['name'] ?? '') !== '') {
                        $parts[] = $r['name'] . ' ' . (int) $r['lives_count'];
                    }
                }
                $s = 'Lives depend on role' . ($parts ? ': ' . implode(', ', $parts) : '');
                break;
            default:
                $s = self::label('LIVES_MODES', (string) $mode);
        }
        return $formula !== '' ? $s . ' (' . $formula . ')' : $s;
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
        return [
            'Status' => 0, 'Error' => '', 'Game' => $game, 'Card' => self::build($game, $mode), 'Layout' => $layout, 'Layouts' => $layouts,
            'ShareSlug' => $shareSlug, 'Qr' => $shareSlug !== null ? self::qrDataUri($shareBase . 'BattleGame/s/' . rawurlencode($shareSlug)) : null,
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
