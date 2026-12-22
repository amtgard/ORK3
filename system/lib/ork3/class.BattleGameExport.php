<?php

/**
 * BattleGameExport — CA-10. Pure text builders for a game: markdown (the read view as text), json (a portable document), easygard (a plain
 * field list) and a safe file name. Only build() reads (the variants' Markdown that get() withholds); the other builders never touch the database: the caller hands them a game already read through BattleGame::get (plus
 * the raw Markdown columns, which `get` withholds from non-editors) and layouts read through BattleGameLayout::listForGame.
 * Cuttable with CA-10: only BattleGameExportSlots and the `export` route name it.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with `new X()`; the constructor stays public and default.
 */
final class BattleGameExport
{
    public const FORMAT  = 'ork-battlegame';
    public const VERSION = 1;

    /** Markdown columns of a game, in reading order, with their headings. */
    private const MD = [
        'flavor_md' => 'Flavor', 'description_md' => 'Description', 'setup_md' => 'Setup', 'rules_md' => 'Rules',
        'win_md' => 'How to win', 'reeve_md' => 'Notes for the reeve', 'safety_md' => 'Safety', 'balance_md' => 'Balance',
    ];

    /** Keys never exported, at any depth of a child row. */
    private const PRIVATE_KEYS = ['mundane_id'];

    private static function label(array $map, $key): string
    {
        $v = $map[(string) $key] ?? null;
        return is_array($v) ? (string) ($v['label'] ?? '') : (string) ($v ?? '');
    }

    private static function line(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /**
     * The one method here that reads: a viewable game as a download. Read-only, authorised by BattleGame::canView with the visit's
     * share slug; a game the viewer cannot see is the same answer as a missing one.
     *
     * @return array{Status: int, Body?: string, Type?: string, File?: string, Error?: string}
     */
    public static function build(int $gameId, int $uid, ?string $slug, string $format): array
    {
        $types = ['md' => 'text/markdown; charset=utf-8', 'json' => 'application/json; charset=utf-8', 'easygard' => 'text/plain; charset=utf-8'];
        $exts  = ['md' => 'md', 'json' => 'json', 'easygard' => 'txt'];
        $gm    = new BattleGame();
        $row   = BattleGame::enabled() && isset($types[$format]) ? $gm->getRow($gameId) : null;
        $viewer = $gm->viewer($uid, $slug);
        if ($row === null || !BattleGame::canView($row, $viewer)) {
            return ['Status' => 1, 'Error' => 'Battle game not found.'];
        }
        $r = $gm->get($gameId, $uid, $slug);
        if ((int) ($r['Status'] ?? 1) !== 0) {
            return ['Status' => 1, 'Error' => 'Battle game not found.'];
        }
        $game = $r['Game'];
        // get() drops each variant's Markdown for a viewer who cannot edit; the game is authorised above, so read it back (review gatekeeper-08).
        $desc = self::variantDescriptions($gameId);
        foreach ((array) ($game['variants'] ?? []) as $i => $v) {
            if (isset($v['id'], $desc[(int) $v['id']]) && trim((string) ($v['description_md'] ?? '')) === '') {
                $game['variants'][$i]['description_md'] = $desc[(int) $v['id']];
            }
        }
        $md   = [];
        foreach (array_keys(self::MD) as $col) {
            $md[$col] = (string) ($row[$col] ?? '');
        }
        $layouts = [];
        if ($format !== 'easygard') {
            $l = (new BattleGameLayout())->listForGame($gameId, $viewer);
            $layouts = (int) ($l['Status'] ?? 1) === 0 ? $l['Layouts'] : [];
        }
        $body = $format === 'md' ? self::markdown($game, $layouts, $md) : ($format === 'json' ? self::json($game, $layouts, $md) : self::easygard($game, $md));
        return ['Status' => 0, 'Body' => $body, 'Type' => $types[$format], 'File' => self::filename((string) ($game['core']['title'] ?? ''), $exts[$format])];
    }

    /** @return array<int, string> variant_id => description_md for one game (the caller has already authorised the read) */
    private static function variantDescriptions(int $gameId): array
    {
        global $DB;
        $out = [];
        $DB->Clear();
        $rs = $DB->DataSet('SELECT variant_id, description_md FROM ' . DB_PREFIX . 'battlegame_variant WHERE battlegame_id = ' . (int) $gameId);
        if ($rs) {
            while ($rs->Next()) {
                $row = $rs->CurrentFieldSet();
                $out[(int) $row['variant_id']] = (string) $row['description_md'];
            }
        }
        return $out;
    }

    /** `Hunt!` -> `hunt.md`: lower-case letters, digits and single hyphens, at most 60 characters before the extension. */
    public static function filename(string $title, string $ext): string
    {
        $s = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $title), '-'));
        $s = trim(substr($s, 0, 60), '-');
        $e = preg_replace('/[^a-z0-9]+/', '', strtolower($ext)) ?? '';
        return ($s === '' ? 'battle-game' : $s) . ($e === '' ? '' : '.' . $e);
    }

    /** The core fields with the raw Markdown laid over them (`get` withholds the source from viewers who cannot edit). */
    private static function core(array $game, array $md): array
    {
        $core = (array) ($game['core'] ?? []);
        foreach (array_keys(self::MD) as $col) {
            if (array_key_exists($col, $md)) {
                $core[$col] = (string) $md[$col];
            }
        }
        return $core;
    }

    private static function scrub($v)
    {
        if (!is_array($v)) {
            return $v;
        }
        $out = [];
        foreach ($v as $k => $x) {
            if (is_string($k) && in_array($k, self::PRIVATE_KEYS, true)) {
                continue;
            }
            $out[$k] = self::scrub($x);
        }
        return $out;
    }

    /** @return list<array{name: string, kind: string, doc: mixed, base: ?array}> */
    private static function layoutsOut(array $layouts): array
    {
        $out = [];
        foreach ($layouts as $l) {
            $base = null;
            if (is_array($l['base'] ?? null)) {
                $base = ['grid' => $l['base']['grid'] ?? null, 'doc' => $l['base']['doc'] ?? null];
            }
            $out[] = ['name' => (string) ($l['name'] ?? ''), 'kind' => (string) ($l['kind'] ?? ''), 'doc' => $l['doc'] ?? null, 'base' => $base];
        }
        return $out;
    }

    /**
     * @param array $game    BattleGame::get()['Game']
     * @param array $layouts BattleGameLayout::listForGame()['Layouts']
     * @param array $md      raw Markdown columns of the game (column => text)
     */
    public static function json(array $game, array $layouts = [], array $md = [], ?string $now = null): string
    {
        $doc = [
            'format'      => self::FORMAT,
            'version'     => self::VERSION,
            'exported_at' => $now ?? gmdate('c'),
            'game'        => ['core' => self::core($game, $md)],
            'layouts'     => self::layoutsOut($layouts),
        ];
        foreach (array_keys(BattleGameCatalog::CHILD_LISTS) as $list) {
            $doc['game'][$list] = self::scrub($game[$list] ?? []);
        }
        foreach (['modes', 'purposes', 'tags'] as $list) {
            $doc['game'][$list] = self::scrub($game[$list] ?? []);
        }
        // A credit's kingdom and park ids mean nothing outside this ORK (review N7); the credit text and group name stay.
        foreach ((array) ($doc['game']['credits'] ?? []) as $i => $c) {
            if (is_array($c)) {
                // A player who has not confirmed their credit is never named in a file that leaves the ORK (review gatekeeper-18).
                if (!empty($c['pending'])) {
                    unset($doc['game']['credits'][$i]);
                    continue;
                }
                unset($doc['game']['credits'][$i]['kingdom_id'], $doc['game']['credits'][$i]['park_id'], $doc['game']['credits'][$i]['pending'], $doc['game']['credits'][$i]['is_me']);
            }
        }
        if (isset($doc['game']['credits']) && is_array($doc['game']['credits'])) {
            $doc['game']['credits'] = array_values($doc['game']['credits']);
        }
        return (string) json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /** The read view as Markdown. Free text is written as the author's own Markdown source. */
    public static function markdown(array $game, array $layouts = [], array $md = []): string
    {
        $core = self::core($game, $md);
        $o    = '# ' . self::line((string) ($core['title'] ?? 'Battle game')) . "\n\n";
        if (self::line((string) ($core['summary'] ?? '')) !== '') {
            $o .= '_' . self::line((string) $core['summary']) . "_\n\n";
        }
        if (self::line((string) ($game['summary_line'] ?? '')) !== '') {
            $o .= '**At a glance:** ' . self::line((string) $game['summary_line']) . "\n\n";
        }
        foreach (self::MD as $col => $heading) {
            $t = trim((string) ($core[$col] ?? ''));
            if ($t !== '') {
                $o .= '## ' . $heading . "\n\n" . $t . "\n\n";
            }
        }
        $teams = (array) ($game['teams'] ?? []);
        if ($teams) {
            $o .= "## Teams\n\n";
            foreach ($teams as $t) {
                $o .= '- ' . self::line((string) ($t['name'] ?? '')) . (self::line((string) ($t['note'] ?? '')) !== '' ? ': ' . self::line((string) $t['note']) : '') . "\n";
            }
            $o .= "\n";
        }
        $props = (array) ($game['props'] ?? []);
        if ($props) {
            $o .= "## Equipment\n\n";
            foreach ($props as $p) {
                $q = !empty($p['quantity']) ? (int) $p['quantity'] . ' x ' : '';
                $o .= '- ' . $q . self::line((string) ($p['label'] ?? '')) . (empty($p['required']) ? ' (optional)' : '')
                    . (self::line((string) ($p['substitute'] ?? '')) !== '' ? ', or ' . self::line((string) $p['substitute']) : '') . "\n";
            }
            $o .= "\n";
        }
        foreach ((array) ($game['variants'] ?? []) as $v) {
            $o .= '## Variant: ' . self::line((string) ($v['title'] ?? '')) . "\n\n";
            $d = trim((string) ($v['description_md'] ?? ''));
            if ($d !== '') {
                $o .= $d . "\n\n";
            }
        }
        $credits = self::credits($game);
        if ($credits !== '') {
            $o .= "## Credits\n\n" . $credits . "\n\n";
        }
        if ($layouts) {
            $o .= "## Maps\n\n";
            foreach ($layouts as $l) {
                $o .= '- ' . self::line((string) ($l['name'] ?? '')) . ' (' . self::line((string) (($l['kind'] ?? '') === 'generic' ? 'no field' : ($l['kind'] ?? ''))) . ")\n";
            }
            $o .= "\n";
        }
        return rtrim($o) . "\n";
    }

    private static function credits(array $game): string
    {
        $parts = [];
        foreach ((array) ($game['credits'] ?? []) as $c) {
            if (!empty($c['pending'])) {
                continue;   // not confirmed by the player it names (review gatekeeper-18)
            }
            $who = self::line((string) ($c['person_name'] ?? ''));
            if ($who === '') {
                $who = self::line((string) ($c['group_text'] ?? ''));
            }
            if ($who === '') {
                continue;
            }
            $parts[] = self::label(BattleGameCatalog::CREDIT_ROLES, $c['role'] ?? '') . ' ' . $who;
        }
        return implode('; ', $parts);
    }

    /** Plain text, one field a line, then the rules text (the shape other rules sheets use). */
    public static function easygard(array $game, array $md = []): string
    {
        $core = self::core($game, $md);
        $o    = [];
        $obj  = '';
        foreach ((array) ($game['objectives'] ?? []) as $x) {
            if (($x['role'] ?? 'win') === 'win') {
                $obj = self::line((string) ($x['label'] ?? '')) !== '' ? self::line((string) $x['label']) : self::label(BattleGameCatalog::OBJECTIVE_TYPES, $x['type'] ?? '');
                break;
            }
        }
        $o[] = 'Name: ' . self::line((string) ($core['title'] ?? ''));
        $o[] = 'Objective: ' . ($obj !== '' ? $obj : self::label(BattleGameCatalog::WIN_METRICS, $core['win_metric'] ?? ''));
        $names = [];
        foreach ((array) ($game['teams'] ?? []) as $t) {
            $names[] = self::line((string) ($t['name'] ?? ''));
        }
        $o[] = 'Teams: ' . implode(', ', array_filter($names, static fn ($n) => $n !== ''));
        $lives = self::label(BattleGameCatalog::LIVES_MODES, $core['lives_mode'] ?? '');
        if (!empty($core['lives_count']) && in_array($core['lives_mode'] ?? '', ['fixed_per_player', 'team_pool'], true)) {
            $lives .= ' (' . (int) $core['lives_count'] . ')';
        }
        $o[] = 'Lives: ' . $lives;
        $res = self::label(BattleGameCatalog::RESPAWN_TRIGGERS, $core['respawn_trigger'] ?? '');
        if (!empty($core['respawn_seconds'])) {
            $res .= ' (' . (int) $core['respawn_seconds'] . ' seconds)';
        }
        $loc = self::label(BattleGameCatalog::RESPAWN_LOCATIONS, $core['respawn_location'] ?? '');
        $o[] = 'Respawn: ' . $res . ($loc !== '' ? ', ' . strtolower($loc) : '');
        $o[] = 'Refresh: ' . self::label(BattleGameCatalog::REFRESH_TRIGGERS, $core['refresh_trigger'] ?? '');
        $min = $game['totals']['min'] ?? ($core['players_min'] ?? null);
        $max = $game['totals']['max'] ?? ($core['players_max'] ?? null);
        $o[] = 'Players: ' . ($min !== null && $max !== null && $min !== $max ? $min . ' to ' . $max : ($min ?? $max ?? ''));
        $modes = [];
        foreach ((array) ($game['modes'] ?? []) as $m) {
            $modes[] = self::label(BattleGameCatalog::MODES, $m['mode'] ?? '');
        }
        $o[] = 'Types: ' . implode(', ', array_filter($modes));
        $eq = [];
        foreach ((array) ($game['props'] ?? []) as $p) {
            if (!empty($p['required'])) {
                $eq[] = self::line((string) ($p['label'] ?? ''));
            }
        }
        $o[] = 'Equipment: ' . implode(', ', array_filter($eq));
        $o[] = 'Credited To: ' . self::credits($game);
        $rules = trim((string) ($core['rules_md'] ?? ''));
        return implode("\n", array_map('rtrim', $o)) . "\n\n" . ($rules !== '' ? $rules . "\n" : '');
    }
}
