<?php

/**
 * BattleGameLayout: a game's layouts (diagrams of the game on a pinned field-base version or a free grid), their
 * site-rule snapshots and acknowledgements, and the per-game site-rule roll-up (phase 6; spec 7.2, 7.5, 12.3, 12.4).
 *
 * All layout SQL lives here. The drawing is validated by BattleGameMap (pure) and site rules are judged by
 * BattleGameFit (pure). Envelope as README 5.3: Status 0 ok; 1 bad request, validation and not found; 3 not allowed
 * for a row the caller can see.
 *
 * Lock order (README transaction rule, root then row): the game row first, then the layout row. A write that
 * starts here opens its own transaction. The `on*`, `copyForGame` and `recompute*` methods run inside the CALLER's
 * transaction: they never start, commit or roll back, and report failure by return value (false, or -1) so the
 * caller can abort.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with no arguments: public no-arg constructor.
 */
class BattleGameLayout
{
    private $db;
    private ?BattleGame $game = null;
    private ?BattleGameField $field = null;

    private const NOT_FOUND = 'Map not found.';

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    private function game(): BattleGame
    {
        return $this->game ??= new BattleGame();
    }

    private function field(): BattleGameField
    {
        return $this->field ??= new BattleGameField();
    }

    // -----------------------------------------------------------------------
    // Reads
    // -----------------------------------------------------------------------

    public function getRow(int $layoutId): ?array
    {
        if ($layoutId <= 0) {
            return null;
        }
        return $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame_layout WHERE layout_id = ' . (int) $layoutId);
    }

    /**
     * Every layout of a game the viewer may read. Each: {id, name, kind, sort, variant_id, doc, rev, needs_review, site_rules[],
     * acks[], element_count, base: null | {field_id, version, doc, grid, name?, current_version?, can_view}, base_newer, dismissed}.
     */
    public function listForGame(int $gameId, array $viewer): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        $g = $this->game()->getRow($gameId);
        if ($g === null || !BattleGame::canView($g, $viewer)) {
            return $this->fail('Game not found.');
        }
        $out = [];
        $editor = BattleGame::canEdit($g, $viewer);   // acknowledgements name the player who ticked them: editors only
        foreach ($this->fetchAll('SELECT * FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ' . (int) $gameId . ' ORDER BY sort, layout_id') as $r) {
            $doc = json_decode((string) $r['doc'], true);
            if (!is_array($doc)) {
                continue;
            }
            $base = null;
            $newer = false;
            if ($r['base_field_id'] !== null) {
                $fid = (int) $r['base_field_id'];
                $ver = (int) $r['base_version'];
                $vr  = $this->fetchRow('SELECT doc FROM ' . DB_PREFIX . 'battlegame_field_version WHERE field_id = ' . $fid . ' AND version = ' . $ver);
                $fr  = $this->field()->getRow($fid);
                $can = $fr !== null && BattleGameField::canViewField($fr, $viewer, $this->field()->administers($viewer, $fr)) && $fr['status'] === 'active';
                $bdoc = $vr === null ? null : json_decode((string) $vr['doc'], true);
                // A removed field, or one on hold that the viewer cannot release, is never drawn: the layout shows on a blank grid
                // (review gatekeeper-01). An owner-deleted field still shows its drawing without notes.
                $withheld = $fr !== null && ($fr['status'] === 'removed' || ($fr['hold_by'] !== null && !BattleGame::mayReadHeld($fr, $viewer)));
                if ($withheld) {
                    $bdoc = null;
                } elseif (!$can && is_array($bdoc)) {
                    $bdoc = self::withoutNotes($bdoc);   // notes are never drawn; the drawn names and labels stay (phase 7 review M7)
                }
                $base = [
                    'field_id' => $fid, 'version' => $ver, 'doc' => $bdoc,
                    'grid' => ['w' => (int) $r['grid_w'], 'h' => (int) $r['grid_h']], 'can_view' => $can,
                ];
                if ($withheld) {
                    $base['withheld'] = true;
                }
                if ($can) {
                    $base['name'] = (string) $fr['name'];
                    $base['current_version'] = (int) $fr['current_version'];
                    foreach ($this->rulesOf($fid) as $rule) {
                        if ($rule['rule'] === 'max_players' && $rule['value_int'] !== null) {
                            $base['capacity'] = (int) $rule['value_int'];   // "Site capacity 16" on the game page (review N6)
                        }
                    }
                    $newer = (int) $fr['current_version'] > $ver && (int) ($r['dismissed_version'] ?? 0) < (int) $fr['current_version'];
                }
            }
            $out[] = [
                'id' => (int) $r['layout_id'], 'name' => (string) $r['name'], 'kind' => (string) $r['kind'], 'sort' => (int) $r['sort'],
                'variant_id' => $r['variant_id'] === null ? null : (int) $r['variant_id'], 'doc' => $doc, 'rev' => (int) $r['rev'],
                'needs_review' => (int) $r['needs_review'] === 1, 'site_rules' => $r['site_rules'] === '' ? [] : explode(',', (string) $r['site_rules']),
                'acks' => $editor ? $this->acksOf($r) : [], 'element_count' => (int) $r['element_count'], 'base' => $base, 'base_newer' => $newer,
                'dismissed' => $r['dismissed_version'] === null ? null : (int) $r['dismissed_version'],
            ];
        }
        return $this->ok(['Layouts' => $out]);
    }

    /**
     * What the fit page's checks read about a game, from the page payload that BattleGame::get() returns (so the controller
     * assembles nothing): the game's switches, props, totals, the anchored-prop flag, and the ids of its teams and objectives.
     *
     * @param array $game the 'Game' payload of BattleGame::get()
     */
    public static function fitContext(array $game): array
    {
        $core  = (array) ($game['core'] ?? []);
        $props = array_map(static fn ($pr) => ['kind' => (string) $pr['kind'], 'required' => (int) ($pr['required'] ?? 0), 'anchored' => (int) ($pr['anchored'] ?? 0)], $game['props'] ?? []);
        if (!isset($core['anchored_props'])) {
            $core['anchored_props'] = BattleGameCatalog::deriveAnchored($game['props'] ?? []);
        }
        $min   = $game['totals']['min'] ?? null;
        $max   = $game['totals']['max'] ?? null;
        if (method_exists('BattleGameFit', 'gameFrom')) {
            $fit = BattleGameFit::gameFrom($core + ['total_min' => $min, 'total_max' => $max], $props);
        } else {
            $fit = ['props' => $props, 'total_min' => $min, 'total_max' => $max, 'anchored_props' => BattleGameCatalog::deriveAnchored($game['props'] ?? [])];
            foreach (['projectiles', 'spell_balls', 'siege', 'running_heavy', 'intensity', 'field_w_ft', 'field_h_ft', 'battle_category'] as $k) {
                $fit[$k] = $core[$k] ?? null;
            }
        }
        $fit['players_max'] = $max;
        $fit['teams'] = array_map(static fn ($t) => ['id' => $t['id'], 'side' => isset($t['side']) ? (string) $t['side'] : null], array_values($game['teams'] ?? []));
        $fit['objective_ids'] = array_map(static fn ($o) => $o['id'], array_values($game['objectives'] ?? []));
        $fit['objective_types'] = [];
        foreach ($game['objectives'] ?? [] as $o) {
            $fit['objective_types'][(int) $o['id']] = (string) ($o['type'] ?? '');
        }
        $fit['team_structure'] = $core['team_structure'] ?? null;
        return $fit;
    }

    /** A field drawing without the free-text notes of its no-go zones and elements (the drawn names and labels stay). */
    private static function withoutNotes(array $doc): array
    {
        foreach ($doc['nogo'] ?? [] as $i => $z) {
            if (is_array($z)) {
                $doc['nogo'][$i]['note'] = '';
            }
        }
        foreach ($doc['layers'] ?? [] as $li => $layer) {
            foreach ($layer['elements'] ?? [] as $ei => $el) {
                if (is_array($el)) {
                    unset($doc['layers'][$li]['elements'][$ei]['note']);
                }
            }
        }
        return $doc;
    }

    /**
     * What the layout editor needs besides the layout itself: the game's suitability switches and props, the site's name and
     * rules, the current conflicts and the acks still valid. Owner only (the caller checks); null when the layout is missing.
     * When `$uid` cannot view the base field (a copied layout keeps the pin of somebody else's private field) the name is null
     * and the rules lose their `note` and `value_text`; keys and numbers stay so the conflicts still compute (review I1).
     *
     * @return array{suitability: array, props: array, players_max: ?int, site: array{name: ?string, rules: array}, conflicts: array, acks: array}|null
     */
    public function editorContext(int $layoutId, int $uid): ?array
    {
        $row = $this->getRow($layoutId);
        if ($row === null) {
            return null;
        }
        $ctx = $this->gameContext((int) $row['battlegame_id']);
        $ev  = $this->evaluate($row, $ctx, $uid);
        $fit = $ctx['fit'];
        $props = $fit['props'];
        unset($fit['props']);
        $name = null;
        if ($row['base_field_id'] !== null && $this->siteVisibleTo((int) $row['base_field_id'], $uid)) {
            $fr = $this->field()->getRow((int) $row['base_field_id']);
            $name = $fr === null ? null : (string) $fr['name'];
        }
        return [
            'suitability' => $fit, 'props' => $props, 'players_max' => $ctx['game']['players_max'],
            'site' => ['name' => $name, 'rules' => $ev['rules']], 'conflicts' => $ev['conflicts'], 'acks' => $ev['acks'],
        ];
    }

    /** [switch => number of layouts on sites whose rules restrict it] for the game form's side notes (spec 12.3). */
    public function siteNotesForGame(int $gameId): array
    {
        $out = [];
        foreach ($this->fetchAll('SELECT site_rules FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ' . (int) $gameId . ' AND base_field_id IS NOT NULL AND site_rules <> \'\'') as $r) {
            $seen = [];
            foreach (explode(',', (string) $r['site_rules']) as $rule) {
                foreach (BattleGameCatalog::SITE_RULE_CHECKS[$rule] ?? [] as $sw) {
                    $seen[$sw] = true;
                }
            }
            foreach (array_keys($seen) as $sw) {
                $out[$sw] = ($out[$sw] ?? 0) + 1;
            }
        }
        ksort($out);
        return $out;
    }

    // -----------------------------------------------------------------------
    // Writes
    // -----------------------------------------------------------------------

    /** The new layout's id and the site conflicts the editor must ask about. */
    public function create(int $gameId, int $uid, string $name, string $kind, ?int $baseFieldId, ?array $grid, ?int $variantId): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        [$g, $viewer, $refused] = $this->ownedGame($gameId, $uid);
        if ($refused !== null) {
            return $refused;
        }
        $name = $this->cleanName($name);
        if ($name === '') {
            return $this->fail('Give the map a name.') + ['Errors' => ['name' => 'Required.']];
        }
        if (mb_strlen($name) > (int) BattleGameCatalog::LIMITS['layout_name']) {
            return $this->fail('Use at most ' . (int) BattleGameCatalog::LIMITS['layout_name'] . ' characters for the name.') + ['Errors' => ['name' => 'Too long.']];
        }
        if (!in_array($kind, ['site', 'generic'], true)) {
            return $this->fail('Unknown map kind.');
        }
        if (($bad = $this->profanityRefusal($g, ['name' => $name], null)) !== null) {
            return $bad;
        }
        if ($kind === 'generic' && $baseFieldId !== null) {
            return $this->fail('A map with no field can\'t be drawn on one.');
        }
        $baseDoc = null;
        $version = null;
        if ($baseFieldId !== null) {
            $fr = $this->field()->getRow($baseFieldId);
            if ($fr === null || $fr['status'] !== 'active' || !BattleGameField::canViewField($fr, $viewer, $this->field()->administers($viewer, $fr))) {
                return $this->fail('Field not found.');
            }
            $version = (int) $fr['current_version'];
            $baseDoc = $this->versionDoc($baseFieldId, $version);
            if ($baseDoc === null) {
                return $this->fail('Field not found.');
            }
            $w = (int) $baseDoc['grid']['w'];
            $h = (int) $baseDoc['grid']['h'];
        } else {
            $lo = (int) BattleGameCatalog::LIMITS['grid_min'];
            $hi = (int) BattleGameCatalog::LIMITS['grid_max'];
            $w  = (int) ($grid['w'] ?? 0);
            $h  = (int) ($grid['h'] ?? 0);
            if ($w < $lo || $w > $hi || $h < $lo || $h > $hi) {
                return $this->fail('The grid must be between ' . $lo . ' and ' . $hi . ' cells each way.') + ['Errors' => ['grid' => 'Out of range.']];
            }
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not create the map.');
        }
        $locked = $this->lockGame($gameId, $uid);
        if ($locked === null) {
            return $this->abortWith($this->fail('Game not found.'));
        }
        if (self::gameShared($locked) && ($bad = $this->fieldNameRefusal($name, $baseFieldId)) !== null) {
            return $this->abortWith($bad);
        }
        if ($baseFieldId !== null) {
            // Pin under a share lock of the version row (review M1), and take the grid from the locked read.
            $baseDoc = $this->versionDoc($baseFieldId, $version, true);
            if ($baseDoc === null) {
                return $this->abortWith($this->fail('Field not found.'));
            }
            $w = (int) $baseDoc['grid']['w'];
            $h = (int) $baseDoc['grid']['h'];
        }
        $count = (int) ($this->fetchRow('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ' . (int) $gameId)['n'] ?? 0);
        if ($count >= (int) BattleGameCatalog::LIMITS['layouts_per_game']) {
            return $this->abortWith($this->fail('A game can have up to ' . (int) BattleGameCatalog::LIMITS['layouts_per_game'] . ' maps.'));
        }
        if ($kind === 'generic' && $this->fetchRow('SELECT 1 AS x FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ' . (int) $gameId . ' AND kind = \'generic\'') !== null) {
            return $this->abortWith($this->fail('This game already has a map with no field.'));
        }
        if ($variantId !== null && $this->fetchRow('SELECT 1 AS x FROM ' . DB_PREFIX . 'battlegame_variant WHERE variant_id = ' . (int) $variantId . ' AND battlegame_id = ' . (int) $gameId) === null) {
            return $this->abortWith($this->fail('Unknown variant.'));
        }
        $rules = $baseFieldId === null ? [] : $this->rulesOf($baseFieldId);
        $doc = [
            'schema' => 1, 'kind' => 'layout', 'cell_ft' => BattleGameCatalog::CELL_FT, 'grid' => ['w' => $w, 'h' => $h],
            'base' => $baseFieldId === null ? null : ['field_id' => $baseFieldId, 'version' => $version], 'playable' => null,
            'layers' => [['id' => 'zones', 'elements' => []], ['id' => 'structures', 'elements' => []], ['id' => 'markers', 'elements' => []]],
            'labels' => [], 'annotations' => [],
        ];
        $docJson = $this->encode($doc);
        if ($docJson === null) {
            return $this->abort('Could not create the map.');
        }
        $now = self::nowSql();
        if (!$this->exec(
            'INSERT INTO ' . DB_PREFIX . 'battlegame_layout (battlegame_id, sort, name, kind, variant_id, base_field_id, base_version, grid_w, grid_h, doc, doc_schema, element_count, needs_review, site_rules, acks, rev, created_at, updated_at) VALUES ('
            . (int) $gameId . ', ' . (int) $count . ', \'' . $this->esc($name) . '\', \'' . $kind . '\', ' . ($variantId === null ? 'NULL' : (int) $variantId) . ', '
            . ($baseFieldId === null ? 'NULL' : (int) $baseFieldId) . ', ' . ($version === null ? 'NULL' : (int) $version) . ', ' . (int) $w . ', ' . (int) $h . ', \''
            . $this->esc($docJson) . '\', 1, 0, 0, \'' . $this->esc(BattleGameFit::layoutSiteRules($rules)) . '\', \'[]\', 1, ' . $now . ', ' . $now . ')'
        )) {
            return $this->abort('Could not create the map.');
        }
        $id = $this->lastInsertId();
        if ($id <= 0 || !$this->recountLayouts($gameId) || !$this->recomputeRollUp($gameId) || !$this->exec('COMMIT')) {
            return $this->abort('Could not create the map.');
        }
        $conflicts = [];
        if ($baseFieldId !== null) {
            $conflicts = $this->evaluate($this->getRow($id) ?? [], $this->gameContext($gameId), $uid)['conflicts'];
        }
        return $this->ok(['Id' => $id, 'Rev' => 1, 'Conflicts' => $conflicts]);
    }

    // -----------------------------------------------------------------------
    // Adopt (phase 7): lay a game's layout onto one of the caller's own field bases
    // -----------------------------------------------------------------------

    private const ADOPT_NOT_FOUND = 'Not found.';

    /**
     * Use a layout the caller can see at a field the caller can see: place it rigidly ($t) onto the field's current version, and
     * store the result as a site layout of a game the caller owns. The caller's own game gets one more layout; anyone else's game
     * is copied first (private, without its other layouts, so the copy keeps the 6-layout cap and carries no other author's
     * acknowledgements). Copy and layout are ONE transaction. A held game cannot be copied (the copy refusal, Status 3).
     *
     * `$t` = ['rot' => 0|90|180|270, 'mirror' => bool, 'dx' => int, 'dy' => int]. `$tray` = element ids the caller will place by
     * hand: left out. Elements that cannot stand on the field (no-go, off the playable area) are dropped and listed. Site conflicts
     * never block; the layout is flagged for review unless every conflict is in `$acks` (rule keys the caller says they have
     * permission for; only current conflicts count). Acks are never carried from the source.
     *
     * @return array Status, GameId, LayoutId, Copied, Dropped, Maps, Conflicts | Status 1 "Not found." | Status 3 held or read-only
     */
    public function adopt(int $gameId, int $layoutId, int $uid, int $fieldId, array $t, array $tray, ?string $slug, array $acks): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        if ($uid <= 0) {
            return $this->denied('Sign in to use a game at your field.');
        }
        $viewer = $this->game()->viewer($uid, $slug);
        if (!empty($viewer['read_only'])) {
            return $this->denied("Your account can't change games right now.");
        }
        $g = $this->game()->getRow($gameId);
        // Whoever may edit the game (its keeper, or an officer of the park or kingdom that keeps it) adds the layout to it; anyone else gets a copy.
        $mine = $g !== null && BattleGame::canEdit($g, $viewer);
        if ($g === null || $g['status'] !== 'active' || !(BattleGame::canView($g, $viewer) || BattleGame::mayReadHeld($g, $viewer))) {
            return $this->fail(self::ADOPT_NOT_FOUND);
        }
        $lr = $this->getRow($layoutId);
        if ($lr === null || (int) $lr['battlegame_id'] !== $gameId) {
            return $this->fail(self::ADOPT_NOT_FOUND);
        }
        $fr = $this->field()->getRow($fieldId);
        if ($fr === null || $fr['status'] !== 'active' || !BattleGameField::canViewField($fr, $viewer, $this->field()->administers($viewer, $fr))) {
            return $this->fail(self::ADOPT_NOT_FOUND);
        }
        $src = json_decode((string) $lr['doc'], true);
        if (!is_array($src)) {
            return $this->fail(self::ADOPT_NOT_FOUND);
        }
        $rot = $t['rot'] ?? null;
        if (!in_array($rot, [0, 90, 180, 270], true) || !is_bool($t['mirror'] ?? null) || !is_int($t['dx'] ?? null) || !is_int($t['dy'] ?? null)) {
            return $this->fail('That placement is not valid.');
        }
        $t = ['rot' => $rot, 'mirror' => $t['mirror'], 'dx' => $t['dx'], 'dy' => $t['dy']];
        $ids = [];
        foreach ($src['layers'] ?? [] as $layer) {
            foreach ($layer['elements'] ?? [] as $el) {
                $ids[(string) $el['id']] = true;
            }
        }
        $trayIds = [];
        foreach ($tray as $id) {
            if (is_string($id) && isset($ids[$id])) {
                $trayIds[$id] = true;
            }
        }
        $ackKeys = [];
        foreach ($acks as $k) {
            if (is_string($k)) {
                $ackKeys[$k] = true;
            }
        }

        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not use this game at your field.');
        }
        $copied = false;
        if ($mine) {
            $tg = $this->lockGame($gameId, $uid);
            if ($tg === null) {
                return $this->abortWith($this->fail(self::ADOPT_NOT_FOUND));
            }
            $count = (int) ($this->fetchRow('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ' . (int) $gameId)['n'] ?? 0);
            if ($count >= (int) BattleGameCatalog::LIMITS['layouts_per_game']) {
                return $this->abortWith($this->fail('A game can have up to ' . (int) BattleGameCatalog::LIMITS['layouts_per_game'] . ' maps.'));
            }
            $targetId = $gameId;
            $ctx      = $this->gameContext($targetId);
            $maps     = ['team' => array_combine($ctx['refs']['team'], $ctx['refs']['team']), 'objective' => array_combine($ctx['refs']['objective'], $ctx['refs']['objective']),
                'zone' => array_combine($ctx['refs']['zone'], $ctx['refs']['zone'])];
        } else {
            $c = $this->game()->copy($gameId, $uid, $slug, ['with_layouts' => false, 'in_transaction' => true]);
            if ((int) ($c['Status'] ?? 1) !== 0) {
                return $this->abortWith($c);
            }
            $copied   = true;
            $targetId = (int) $c['Id'];
            $maps     = $c['Maps'];
            $tg       = $this->game()->getRow($targetId);
            $count    = 0;
            $ctx      = $this->gameContext($targetId);
        }
        $ver  = (int) $fr['current_version'];
        $base = $this->versionDoc($fieldId, $ver, true);
        if ($base === null) {
            return $this->abortWith($this->fail(self::ADOPT_NOT_FOUND));
        }
        $placed = BattleGameMap::place($src, $t, $base['grid'], ['field_id' => $fieldId, 'version' => $ver]);
        if ($placed === null) {
            return $this->abortWith($this->fail('That placement does not fit on the field.'));
        }
        [$doc, $refsDropped] = BattleGameMap::remapRefs($placed['doc'], $maps);
        $dropped = $placed['dropped'];
        $doc = self::stripElements($doc, array_keys($trayIds));
        $roles = BattleGameMap::layoutRoles($doc, $base);
        $bad = [];
        foreach ($doc['layers'] as $layer) {
            foreach ($layer['elements'] as $el) {
                if (BattleGameMap::containmentProblem($el['shape'], $layer['id'], (int) $roles['w'], (int) $roles['h'], $roles['playable'], $roles['nogo'], (string) ($el['type'] ?? '')) !== null) {
                    $bad[] = (string) $el['id'];
                }
            }
        }
        if ($bad) {
            $doc = self::stripElements($doc, $bad);
            $dropped = array_merge($dropped, $bad);
        }
        // The layout's name shows to everyone who can see the game, and the game may be shared later: a private field's name (often a street
        // or a backyard) never goes into it. The owner can rename the layout.
        // Only a public field's name may travel with a game that has a wider audience (review gatekeeper-04).
        if ($fr['visibility'] === 'public') {
            $name = mb_substr($this->cleanName((string) $fr['name']), 0, (int) BattleGameCatalog::LIMITS['layout_name']);
        } elseif ($fr['owner_type'] === 'park' && ($parkName = $this->game()->parkName((int) $fr['owner_id'])) !== null) {
            $name = mb_substr($this->cleanName('At ' . $parkName), 0, (int) BattleGameCatalog::LIMITS['layout_name']);
        } else {
            $name = 'At my field';
        }
        if ($name === '') {
            $name = 'Map';
        }
        $made = $this->createWithDoc($targetId, $uid, $tg ?? [], $name, $fieldId, $ver, $base, $doc, $ctx, $count, $ackKeys, $dropped !== [] || $refsDropped > 0);
        if ((int) $made['Status'] !== 0) {
            return $this->abortWith($made);
        }
        if (!$this->exec('COMMIT')) {
            return $this->abort('Could not use this game at your field.');
        }
        return $this->ok(['GameId' => $targetId, 'LayoutId' => $made['Id'], 'Copied' => $copied, 'Dropped' => array_values(array_unique($dropped)), 'Maps' => $maps, 'Conflicts' => $made['Conflicts']]);
    }

    /** Remove elements by id, the labels attached to them, and leaders pointing at them. */
    private static function stripElements(array $doc, array $ids): array
    {
        if (!$ids) {
            return $doc;
        }
        $gone = array_flip(array_map('strval', $ids));
        foreach ($doc['layers'] as $li => $layer) {
            $doc['layers'][$li]['elements'] = array_values(array_filter($layer['elements'], static fn ($e) => !isset($gone[(string) $e['id']])));
        }
        $labels = [];
        foreach ($doc['labels'] as $lab) {
            if (isset($lab['attach']) && isset($gone[(string) $lab['attach']])) {
                continue;
            }
            if (isset($lab['leader']['to_element']) && isset($gone[(string) $lab['leader']['to_element']])) {
                unset($lab['leader']);
            }
            $labels[] = $lab;
        }
        $doc['labels'] = $labels;
        return $doc;
    }

    /**
     * Insert a site layout from a finished drawing. Runs inside the caller's transaction, which already holds the game row; it never
     * starts, commits or rolls back (the caller aborts on a non-zero Status). Same checks as `create` and `writeDoc`: the layout cap,
     * full validation against the pinned base, profanity (shared games), and the site conflicts.
     */
    private function createWithDoc(int $gameId, int $uid, array $gameRow, string $name, int $fieldId, int $version, array $base, array $doc, array $ctx, int $count, array $ackKeys, bool $review): array
    {
        if ($count >= (int) BattleGameCatalog::LIMITS['layouts_per_game']) {
            return $this->fail('A game can have up to ' . (int) BattleGameCatalog::LIMITS['layouts_per_game'] . ' maps.');
        }
        [$clean, $errors, , $summary] = BattleGameMap::validateLayout($doc, $base, $ctx['refs']);
        if ($errors) {
            return $this->docRefusal($errors);
        }
        if (($bad = $this->profanityRefusal($gameRow, ['name' => $name], $clean, $base)) !== null) {
            return $bad;
        }
        $rules     = $this->rulesOf($fieldId);
        $conflicts = BattleGameFit::siteConflicts($ctx['fit'], $rules, $this->siteOf($fieldId, $base, true));
        $acks      = [];
        $bySig     = [];
        foreach ($rules as $r) {
            $bySig[$r['rule']] = $r;
        }
        foreach ($conflicts as $c) {
            if ($c['level'] === 'conflict' && isset($ackKeys[$c['rule']]) && isset($bySig[$c['rule']]) && !in_array($c['rule'], array_column($acks, 'rule'), true)) {
                $acks[] = ['rule' => $c['rule'], 'sig' => BattleGameFit::ruleSignature($bySig[$c['rule']]), 'by' => $uid, 'at' => date('Y-m-d H:i:s')];
            }
        }
        if (BattleGameFit::unackedConflicts($conflicts, $acks) !== []) {
            $review = true;
        }
        $docJson  = $this->encode($clean);
        $acksJson = $this->encode($acks, false);
        if ($docJson === null || $acksJson === null) {
            return $this->fail('Could not save the map.');
        }
        $now = self::nowSql();
        if (!$this->exec(
            'INSERT INTO ' . DB_PREFIX . 'battlegame_layout (battlegame_id, sort, name, kind, variant_id, base_field_id, base_version, grid_w, grid_h, doc, doc_schema, element_count, needs_review, site_rules, acks, rev, created_at, updated_at) VALUES ('
            . (int) $gameId . ', ' . (int) $count . ', \'' . $this->esc($name) . '\', \'site\', NULL, ' . (int) $fieldId . ', ' . (int) $version . ', ' . (int) $clean['grid']['w'] . ', ' . (int) $clean['grid']['h'] . ', \''
            . $this->esc($docJson) . '\', 1, ' . (int) $summary['element_count'] . ', ' . ($review ? 1 : 0) . ', \''
            . $this->esc(BattleGameFit::layoutSiteRules($rules)) . '\', \'' . $this->esc($acksJson) . '\', 1, ' . $now . ', ' . $now . ')'
        )) {
            return $this->fail('Could not create the map.');
        }
        $id = $this->lastInsertId();
        if ($id <= 0 || !$this->recountLayouts($gameId) || !$this->recomputeRollUp($gameId)) {
            return $this->fail('Could not create the map.');
        }
        return $this->ok(['Id' => $id, 'Conflicts' => $conflicts]);
    }

    /**
     * Save the drawing. `$loadedRev` is the rev the editor last saw; it must equal the stored one under the lock.
     *
     * @return array Status, Rev, Warnings | Status 1 with Stale | Status 1 with Errors | Status 1 with Conflicts
     */
    public function saveDoc(int $layoutId, int $uid, string $rawDoc, int $loadedRev): array
    {
        return $this->writeDoc($layoutId, $uid, $rawDoc, $loadedRev, null);
    }

    /** Move a layout to another version of its field base. The posted document must name `$toVersion` and still validate. */
    public function rebase(int $layoutId, int $uid, int $toVersion, string $rawDoc, int $loadedRev): array
    {
        return $this->writeDoc($layoutId, $uid, $rawDoc, $loadedRev, $toVersion);
    }

    private function writeDoc(int $layoutId, int $uid, string $rawDoc, int $loadedRev, ?int $toVersion): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        [$row, $g, $viewer, $refused] = $this->ownedLayout($layoutId, $uid);
        if ($refused !== null) {
            return $refused;
        }
        if ($toVersion !== null) {
            if ($row['base_field_id'] === null) {
                return $this->fail('This map has no field.');
            }
            $fr = $this->field()->getRow((int) $row['base_field_id']);
            if ($fr === null || $fr['status'] !== 'active' || !BattleGameField::canViewField($fr, $viewer, $this->field()->administers($viewer, $fr))) {
                return $this->fail('Field not found.');
            }
            $newBase = $this->versionDoc((int) $row['base_field_id'], $toVersion);
            if ($newBase === null) {
                return $this->fail('That version of the field does not exist.');
            }
            if ((int) $newBase['grid']['w'] !== (int) $row['grid_w'] || (int) $newBase['grid']['h'] !== (int) $row['grid_h']) {
                return $this->fail('That version has a different grid. Draw this map again on it.') + ['Errors' => ['grid_mismatch grid']];
            }
        }
        $d = BattleGameMap::decode($rawDoc);
        if (!$d['ok']) {
            return $this->docRefusal($d['errors']);
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not save the map.');
        }
        $lockedGame = $this->lockGame((int) $row['battlegame_id'], $uid);
        if ($lockedGame === null) {
            return $this->abortWith($this->fail('Game not found.'));
        }
        $locked = $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame_layout WHERE layout_id = ' . (int) $layoutId . ' FOR UPDATE');
        if ($locked === null) {
            return $this->abortWith($this->fail(self::NOT_FOUND));
        }
        if ((int) $locked['rev'] !== $loadedRev) {
            return $this->abortWith($this->fail('This map was changed elsewhere. Reload to see it.') + ['Stale' => true]);
        }
        $ctx    = $this->gameContext((int) $locked['battlegame_id']);
        $baseId = $locked['base_field_id'] === null ? null : (int) $locked['base_field_id'];
        $ver    = $locked['base_version'] === null ? null : (int) ($toVersion ?? $locked['base_version']);
        $baseDoc = null;
        if ($baseId !== null) {
            $baseDoc = $this->versionDoc($baseId, $ver, true);   // share-locked until commit (review M1)
            $posted  = $d['doc']['base'] ?? null;
            if ($baseDoc === null || !is_array($posted) || (int) ($posted['field_id'] ?? 0) !== $baseId || (int) ($posted['version'] ?? 0) !== $ver) {
                return $this->abortWith($this->fail('The field of a map cannot be changed here.') + ['Errors' => ['bad_base base']]);
            }
        } elseif (($d['doc']['base'] ?? null) !== null) {
            return $this->abortWith($this->fail('The field of a map cannot be changed here.') + ['Errors' => ['bad_base base']]);
        }
        [$clean, $errors, , $summary] = BattleGameMap::validateLayout($d['doc'], $baseDoc, $ctx['refs']);
        if ($errors) {
            return $this->abortWith($this->docRefusal($errors));
        }
        if (($bad = $this->profanityRefusal($lockedGame, ['name' => (string) $locked['name']], $clean, $baseDoc)) !== null) {
            return $this->abortWith($bad);
        }
        if ((int) $clean['grid']['w'] !== (int) $locked['grid_w'] || (int) $clean['grid']['h'] !== (int) $locked['grid_h']) {
            return $this->abortWith($this->fail('The grid of a map cannot be changed.') + ['Errors' => ['grid_mismatch grid']]);
        }
        $rules = $baseId === null ? [] : $this->rulesOf($baseId);
        $acks  = BattleGameFit::validAcks($this->acksOf($locked), $rules);
        $conflicts = [];
        $unacked   = [];
        if ($baseId !== null) {
            $show      = $this->siteVisibleTo($baseId, $uid);
            $conflicts = BattleGameFit::siteConflicts($ctx['fit'], $show ? $rules : self::redactRules($rules), $this->siteOf($baseId, $baseDoc, $show));
            $unacked   = BattleGameFit::unackedConflicts($conflicts, $acks);
        }
        if ($unacked) {
            return $this->abortWith($this->fail('This map conflicts with the site rules. Change the game or tick "I have permission".') + ['Conflicts' => $conflicts]);
        }
        $roles    = BattleGameMap::layoutRoles($clean, $baseDoc);
        $warnings = BattleGameMap::layoutWarnings($clean, $roles, $ctx['game'], $baseDoc);
        $review   = 0;
        foreach ($warnings as $wn) {
            if ($wn['code'] === 'marker_unassigned') {
                $review = 1;
            }
        }
        $docJson  = $this->encode($clean);
        $acksJson = $this->encode($acks, false);
        if ($docJson === null || $acksJson === null) {
            return $this->abort('Could not save the map.');
        }
        if (!$this->exec(
            'UPDATE ' . DB_PREFIX . 'battlegame_layout SET doc = \'' . $this->esc($docJson) . '\', element_count = ' . (int) $summary['element_count']
            . ', needs_review = ' . $review . ', rev = rev + 1, site_rules = \'' . $this->esc(BattleGameFit::layoutSiteRules($rules)) . '\', acks = \'' . $this->esc($acksJson) . '\''
            . ($toVersion !== null ? ', base_version = ' . (int) $toVersion . ', dismissed_version = NULL' : '')
            . ', updated_at = ' . self::nowSql() . ' WHERE layout_id = ' . (int) $layoutId
        )) {
            return $this->abort('Could not save the map.');
        }
        // Only a rebase can change the base's rules (the roll-up reads the field's rules, which a plain save leaves as they were),
        // so only a rebase rebuilds the roll-up here. If a save ever changes the base, rebuild it for that case too (review N4).
        if ($toVersion !== null && !$this->recomputeRollUp((int) $locked['battlegame_id'])) {
            return $this->abort('Could not save the map.');
        }
        if (!$this->exec('COMMIT')) {
            return $this->abort('Could not save the map.');
        }
        return $this->ok(['Rev' => (int) $locked['rev'] + 1, 'Warnings' => array_map(static fn ($e) => trim($e['code'] . ' ' . $e['path']), $warnings), 'Conflicts' => $conflicts]);
    }

    /** What a rebase would report, writing nothing: Errors, Warnings, Conflicts. */
    public function previewRebase(int $layoutId, int $uid, int $toVersion): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        [$row, $g, $viewer, $refused] = $this->ownedLayout($layoutId, $uid);
        if ($refused !== null) {
            return $refused;
        }
        if ($row['base_field_id'] === null) {
            return $this->fail('This map has no field.');
        }
        $fid = (int) $row['base_field_id'];
        $fr  = $this->field()->getRow($fid);
        if ($fr === null || $fr['status'] !== 'active' || !BattleGameField::canViewField($fr, $viewer, $this->field()->administers($viewer, $fr))) {
            return $this->fail('Field not found.');
        }
        $newBase = $this->versionDoc($fid, $toVersion);
        if ($newBase === null) {
            return $this->fail('That version of the field does not exist.');
        }
        if ((int) $newBase['grid']['w'] !== (int) $row['grid_w'] || (int) $newBase['grid']['h'] !== (int) $row['grid_h']) {
            return $this->ok(['Errors' => ['grid_mismatch grid'], 'Warnings' => [], 'Conflicts' => []]);
        }
        $doc = json_decode((string) $row['doc'], true);
        $doc['base']['version'] = $toVersion;
        $ctx = $this->gameContext((int) $row['battlegame_id']);
        [$clean, $errors] = BattleGameMap::validateLayout($doc, $newBase, $ctx['refs']);
        $rules = $this->rulesOf($fid);
        $conflicts = BattleGameFit::siteConflicts($ctx['fit'], $rules, $this->siteOf($fid, $newBase));   // the field is viewable here (checked above)
        $warnings = $clean === null ? [] : BattleGameMap::layoutWarnings($clean, BattleGameMap::layoutRoles($clean, $newBase), $ctx['game'], $newBase);
        $fmt = static fn (array $l) => array_map(static fn ($e) => trim($e['code'] . ' ' . $e['path']), $l);
        return $this->ok(['Errors' => $fmt($errors), 'Warnings' => $fmt($warnings), 'Conflicts' => $conflicts, 'NewBase' => $newBase]);
    }

    /** Hide the "a newer version of the field exists" notice until the field changes again. */
    public function dismissRebase(int $layoutId, int $uid): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        [$row, $g, $viewer, $refused] = $this->ownedLayout($layoutId, $uid);
        if ($refused !== null) {
            return $refused;
        }
        $fr = $row['base_field_id'] === null ? null : $this->field()->getRow((int) $row['base_field_id']);
        if ($fr === null || !BattleGameField::canViewField($fr, $viewer, $this->field()->administers($viewer, $fr))) {
            return $this->fail('Field not found.');
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not save that.');
        }
        if ($this->lockGame((int) $row['battlegame_id'], $uid) === null) {
            return $this->abortWith($this->fail('Game not found.'));
        }
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame_layout SET dismissed_version = ' . (int) $fr['current_version'] . ' WHERE layout_id = ' . (int) $layoutId)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not save that.');
        }
        return $this->ok(['Dismissed' => (int) $fr['current_version']]);
    }

    /** Tick or untick "I have permission" for one conflicting rule. */
    public function ack(int $layoutId, int $uid, string $rule, bool $on): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        [$row, $g, $viewer, $refused] = $this->ownedLayout($layoutId, $uid);
        if ($refused !== null) {
            return $refused;
        }
        if ($row['base_field_id'] === null) {
            return $this->fail('This map has no field.');
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not save that.');
        }
        if ($this->lockGame((int) $row['battlegame_id'], $uid) === null) {
            return $this->abortWith($this->fail('Game not found.'));
        }
        $locked = $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame_layout WHERE layout_id = ' . (int) $layoutId . ' FOR UPDATE');
        if ($locked === null) {
            return $this->abortWith($this->fail(self::NOT_FOUND));
        }
        $fid   = (int) $locked['base_field_id'];
        $rules = $this->rulesOf($fid);
        $acks  = BattleGameFit::validAcks($this->acksOf($locked), $rules);
        $ev    = $this->evaluate($locked, $this->gameContext((int) $locked['battlegame_id']), $uid);
        $acks  = array_values(array_filter($acks, static fn ($a) => $a['rule'] !== $rule));
        if ($on) {
            $cur = null;
            foreach ($rules as $r) {
                if ($r['rule'] === $rule) {
                    $cur = $r;
                }
            }
            $isConflict = false;
            foreach ($ev['conflicts'] as $c) {
                if ($c['rule'] === $rule && $c['level'] === 'conflict') {
                    $isConflict = true;
                }
            }
            if ($cur === null || !$isConflict) {
                return $this->abortWith($this->fail('That rule is not in conflict with this game.'));
            }
            $acks[] = ['rule' => $rule, 'sig' => BattleGameFit::ruleSignature($cur), 'by' => $uid, 'at' => date('Y-m-d H:i:s')];
        }
        // Review N2: once the last unacknowledged conflict is acknowledged the "needs review" flag goes, unless the drawing itself
        // still has a marker with no team or objective (the other reason a layout is flagged).
        $clear = '';
        if ($on && (int) $locked['needs_review'] === 1 && BattleGameFit::unackedConflicts($ev['conflicts'], $acks) === []) {
            $doc = json_decode((string) $locked['doc'], true);
            $base = $this->versionDoc($fid, (int) $locked['base_version']);
            $open = false;
            if (is_array($doc) && $base !== null) {
                $roles = BattleGameMap::layoutRoles($doc, $base);
                foreach (BattleGameMap::layoutWarnings($doc, $roles, $this->gameContext((int) $locked['battlegame_id'])['game'], $base) as $wn) {
                    $open = $open || $wn['code'] === 'marker_unassigned';
                }
            }
            $clear = $open ? '' : ', needs_review = 0';
        }
        $acksJson = $this->encode($acks, false);
        if ($acksJson === null) {
            return $this->abort('Could not save the map.');
        }
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame_layout SET acks = \'' . $this->esc($acksJson) . '\'' . $clear . ', updated_at = ' . self::nowSql() . ' WHERE layout_id = ' . (int) $layoutId)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not save that.');
        }
        return $this->ok(['Acks' => $acks]);
    }

    public function rename(int $layoutId, int $uid, string $name): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        [$row, $g, $viewer, $refused] = $this->ownedLayout($layoutId, $uid);
        if ($refused !== null) {
            return $refused;
        }
        $name = $this->cleanName($name);
        if ($name === '' || mb_strlen($name) > (int) BattleGameCatalog::LIMITS['layout_name']) {
            return $this->fail('Use 1 to ' . (int) BattleGameCatalog::LIMITS['layout_name'] . ' characters for the name.') + ['Errors' => ['name' => 'Invalid.']];
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not rename the map.');
        }
        $lockedGame = $this->lockGame((int) $row['battlegame_id'], $uid);
        if ($lockedGame === null) {
            return $this->abortWith($this->fail('Game not found.'));
        }
        if (($bad = $this->profanityRefusal($lockedGame, ['name' => $name], null)) !== null) {
            return $this->abortWith($bad);
        }
        if (self::gameShared($lockedGame) && ($bad = $this->fieldNameRefusal($name, $row['base_field_id'])) !== null) {
            return $this->abortWith($bad);
        }
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame_layout SET name = \'' . $this->esc($name) . '\', updated_at = ' . self::nowSql() . ' WHERE layout_id = ' . (int) $layoutId)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not rename the map.');
        }
        return $this->ok(['Name' => $name]);
    }

    /** Put the game's layouts in the given order (every layout id exactly once). */
    public function reorder(int $gameId, int $uid, array $layoutIds): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        [$g, $viewer, $refused] = $this->ownedGame($gameId, $uid);
        if ($refused !== null) {
            return $refused;
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not reorder.');
        }
        if ($this->lockGame($gameId, $uid) === null) {
            return $this->abortWith($this->fail('Game not found.'));
        }
        $have = array_map(static fn ($r) => (int) $r['layout_id'], $this->fetchAll('SELECT layout_id FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ' . (int) $gameId . ' FOR UPDATE'));
        $want = array_map('intval', $layoutIds);
        $a = $have;
        $b = $want;
        sort($a);
        sort($b);
        if ($a !== $b) {
            return $this->abortWith($this->fail('Send every map of the game exactly once.'));
        }
        foreach (array_values($want) as $i => $id) {
            if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame_layout SET sort = ' . (int) $i . ' WHERE layout_id = ' . (int) $id)) {
                return $this->abort('Could not reorder.');
            }
        }
        if (!$this->exec('COMMIT')) {
            return $this->abort('Could not reorder.');
        }
        return $this->ok();
    }

    public function delete(int $layoutId, int $uid): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        [$row, $g, $viewer, $refused] = $this->ownedLayout($layoutId, $uid);
        if ($refused !== null) {
            return $refused;
        }
        $gameId = (int) $row['battlegame_id'];
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not delete the map.');
        }
        if ($this->lockGame($gameId, $uid) === null) {
            return $this->abortWith($this->fail('Game not found.'));
        }
        if (!$this->exec('DELETE FROM ' . DB_PREFIX . 'battlegame_layout WHERE layout_id = ' . (int) $layoutId)
            || !$this->recountLayouts($gameId) || !$this->recomputeRollUp($gameId) || !$this->exec('COMMIT')) {
            return $this->abort('Could not delete the map.');
        }
        return $this->ok();
    }

    // -----------------------------------------------------------------------
    // Hooks: run inside the caller's transaction, never begin or commit
    // -----------------------------------------------------------------------

    /**
     * A save deleted team, objective or zone rows: clear the references in the game's layouts, mark them for review and bump
     * their rev. Returns the number of references cleared, or -1 on a failed statement. Runs inside the caller's transaction.
     *
     * @param array{team?: int[], objective?: int[], zone?: int[]} $gone
     */
    public function onGameRowsDeleted(int $gameId, array $gone): int
    {
        if (!array_filter($gone)) {
            return 0;
        }
        $total = 0;
        foreach ($this->fetchAll('SELECT layout_id, doc FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ' . (int) $gameId . ' ORDER BY layout_id FOR UPDATE') as $r) {
            $doc = json_decode((string) $r['doc'], true);
            if (!is_array($doc)) {
                continue;
            }
            [$out, $n] = BattleGameMap::clearRefs($doc, $gone);
            if ($n === 0) {
                continue;
            }
            $docJson = $this->encode($out);
            if ($docJson === null) {
                return -1;
            }
            if (!$this->exec(
                'UPDATE ' . DB_PREFIX . 'battlegame_layout SET doc = \'' . $this->esc($docJson) . '\', needs_review = 1, rev = rev + 1, updated_at = ' . self::nowSql()
                . ' WHERE layout_id = ' . (int) $r['layout_id']
            )) {
                return -1;
            }
            $total += $n;
        }
        return $total;
    }

    /**
     * The game's suitability switches changed: any based layout now in unacknowledged conflict with its site gets needs_review.
     * Returns the ids of every layout in unacknowledged conflict (those already flagged included, so the user is told about
     * them all), or null when a statement failed so the caller aborts. Runs inside the caller's transaction.
     *
     * @return int[]|null
     */
    public function onGameSuitabilityChanged(int $gameId): ?array
    {
        $ctx = $this->gameContext($gameId);
        $ids = [];
        foreach ($this->fetchAll('SELECT * FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ' . (int) $gameId . ' AND base_field_id IS NOT NULL ORDER BY layout_id FOR UPDATE') as $r) {
            if ($this->evaluate($r, $ctx)['unacked'] === []) {
                continue;
            }
            if ((int) $r['needs_review'] !== 1 && !$this->exec('UPDATE ' . DB_PREFIX . 'battlegame_layout SET needs_review = 1 WHERE layout_id = ' . (int) $r['layout_id'])) {
                return null;
            }
            $ids[] = (int) $r['layout_id'];
        }
        return $ids;
    }

    /**
     * Copy every layout of a game onto its copy. Pins and site snapshot stay; acks are the original author's so they start
     * empty; the docs go through remapRefs (a reference with no counterpart is dropped and the layout marked for review).
     * A layout whose site now conflicts with the copy is marked for review too. Variant links are not carried (maps carry only
     * teams, objectives and zones). Runs inside the caller's transaction.
     *
     * @param array{team: array<int,int>, objective: array<int,int>, zone: array<int,int>} $maps
     */
    public function copyForGame(int $fromGameId, int $toGameId, array $maps): bool
    {
        $rows = $this->fetchAll('SELECT * FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ' . (int) $fromGameId . ' ORDER BY sort, layout_id');
        $ctx  = $rows ? $this->gameContext($toGameId) : null;
        foreach ($rows as $r) {
            $doc = json_decode((string) $r['doc'], true);
            if (!is_array($doc)) {
                continue;
            }
            [$out, $dropped] = BattleGameMap::remapRefs($doc, $maps);
            $row = ['acks' => '[]', 'base_field_id' => $r['base_field_id'], 'base_version' => $r['base_version'], 'battlegame_id' => $toGameId];
            $review = $dropped > 0 || ($r['base_field_id'] !== null && $this->evaluate($row, $ctx)['unacked'] !== []);
            $docJson = $this->encode($out);
            if ($docJson === null) {
                return false;
            }
            $now = self::nowSql();
            if (!$this->exec(
                'INSERT INTO ' . DB_PREFIX . 'battlegame_layout (battlegame_id, sort, name, kind, variant_id, base_field_id, base_version, grid_w, grid_h, doc, doc_schema, element_count, needs_review, site_rules, acks, dismissed_version, rev, created_at, updated_at) VALUES ('
                . (int) $toGameId . ', ' . (int) $r['sort'] . ', \'' . $this->esc($r['name']) . '\', \'' . $this->esc($r['kind']) . '\', NULL, '
                . ($r['base_field_id'] === null ? 'NULL' : (int) $r['base_field_id']) . ', ' . ($r['base_version'] === null ? 'NULL' : (int) $r['base_version']) . ', '
                . (int) $r['grid_w'] . ', ' . (int) $r['grid_h'] . ', \'' . $this->esc($docJson) . '\', ' . (int) $r['doc_schema'] . ', '
                . (int) $r['element_count'] . ', ' . ($review ? 1 : 0) . ', \'' . $this->esc($r['site_rules']) . '\', \'[]\', NULL, 1, ' . $now . ', ' . $now . ')'
            )) {
                return false;
            }
        }
        return $this->recountLayouts($toGameId) && $this->recomputeRollUp($toGameId);
    }

    /** Element reference => [the document's list, the ref kind]. */
    private const STARTER_REFS = ['team_id' => ['teams', 'team'], 'objective_id' => ['objectives', 'objective'], 'zone_id' => ['zones', 'zone']];

    /** Whether addStarterMap would draw: 'add', 'has_map', or 'counts_differ' (the game's children no longer pair with the file). Reads only. */
    public function starterMapState(int $gameId, array $doc): string
    {
        if ($this->fetchRow('SELECT 1 AS x FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ' . (int) $gameId . ' LIMIT 1') !== null) {
            return 'has_map';
        }
        $refs = $this->gameContext($gameId)['refs'];
        foreach (self::STARTER_REFS as [$list, $kind]) {
            if (count($doc[$list] ?? []) !== count($refs[$kind])) {
                return 'counts_differ';
            }
        }
        return 'add';
    }

    /**
     * Give a starter game its map, when it has none. `$map` is {name, grid, layers} with team_id, objective_id and zone_id
     * naming the keys of `$doc`'s teams, objectives and zones; the game's rows are paired with them by position. Runs inside the
     * caller's transaction; only BattleGame::importStandard calls it.
     *
     * @return ?bool true added, false nothing to do (a map already, or the game's children no longer match), null failed
     */
    public function addStarterMap(int $gameId, array $map, array $doc): ?bool
    {
        $g = (int) $gameId;
        if ($this->starterMapState($g, $doc) !== 'add') {
            return false;
        }
        $ctx = $this->gameContext($g);
        $ids = [];
        foreach (self::STARTER_REFS as $ref => [$list, $kind]) {
            $keys = array_column(array_values($doc[$list] ?? []), 'key');
            $ids[$ref] = $keys ? array_combine($keys, $ctx['refs'][$kind]) : [];
        }
        $layers = $map['layers'] ?? [];
        foreach ($layers as $li => $layer) {
            foreach ($layer['elements'] ?? [] as $ei => $el) {
                foreach ($ids as $ref => $byKey) {
                    if (isset($el[$ref], $byKey[$el[$ref]])) {
                        $layers[$li]['elements'][$ei][$ref] = $byKey[$el[$ref]];
                    }
                }
            }
        }
        [$clean, $errors, , $summary] = BattleGameMap::validateLayout([
            'schema' => 1, 'kind' => 'layout', 'cell_ft' => BattleGameCatalog::CELL_FT, 'grid' => $map['grid'] ?? null,
            'base' => null, 'playable' => null, 'layers' => $layers, 'labels' => [], 'annotations' => [],
        ], null, $ctx['refs']);
        if ($errors) {
            return null;
        }
        $docJson = $this->encode($clean);
        if ($docJson === null) {
            return null;
        }
        $now = self::nowSql();
        if (!$this->exec(
            'INSERT INTO ' . DB_PREFIX . 'battlegame_layout (battlegame_id, sort, name, kind, variant_id, base_field_id, base_version, grid_w, grid_h, doc, doc_schema, element_count, needs_review, site_rules, acks, rev, created_at, updated_at) VALUES ('
            . $g . ', 0, \'' . $this->esc($this->cleanName((string) ($map['name'] ?? ''))) . '\', \'generic\', NULL, NULL, NULL, ' . (int) $clean['grid']['w'] . ', ' . (int) $clean['grid']['h']
            . ', \'' . $this->esc($docJson) . '\', 1, ' . (int) $summary['element_count'] . ', 0, \'' . $this->esc(BattleGameFit::layoutSiteRules([])) . '\', \'[]\', 1, ' . $now . ', ' . $now . ')'
        )) {
            return null;
        }
        return $this->recountLayouts($g) && $this->recomputeRollUp($g) ? true : null;
    }

    /**
     * A field's site rules changed: refresh the snapshot on each layout pinned to it, drop acks whose rule changed, mark layouts
     * now in unacknowledged conflict, and rebuild the roll-up of each affected game. The game rows are locked first, in ascending
     * order (root then row). Batches of `field_rule_batch`. Returns ['layouts' => n, 'conflicts' => n] or layouts = -1 on a failed
     * statement. Runs inside the caller's transaction.
     */
    public function recomputeForField(int $fieldId): array
    {
        $fid = (int) $fieldId;
        $p   = DB_PREFIX;
        $games = array_map(static fn ($r) => (int) $r['battlegame_id'], $this->fetchAll(
            'SELECT battlegame_id FROM ' . $p . 'battlegame WHERE battlegame_id IN (SELECT battlegame_id FROM ' . $p . 'battlegame_layout WHERE base_field_id = ' . $fid . ') ORDER BY battlegame_id FOR UPDATE'
        ));
        if (!$games) {
            return ['layouts' => 0, 'conflicts' => 0];
        }
        $rules = $this->rulesOf($fid);
        $ctxs  = [];
        $n = 0;
        $c = 0;
        $last = 0;
        $batch = max(1, (int) BattleGameCatalog::LIMITS['field_rule_batch']);
        while (true) {
            $rows = $this->fetchAll('SELECT * FROM ' . $p . 'battlegame_layout WHERE base_field_id = ' . $fid . ' AND layout_id > ' . $last . ' ORDER BY layout_id LIMIT ' . $batch . ' FOR UPDATE');
            if (!$rows) {
                break;
            }
            foreach ($rows as $r) {
                $last = (int) $r['layout_id'];
                $gid  = (int) $r['battlegame_id'];
                $ctxs[$gid] ??= $this->gameContext($gid);
                $acks = BattleGameFit::validAcks($this->acksOf($r), $rules);
                $site = $this->siteOf($fid, $this->versionDoc($fid, (int) $r['base_version']));
                $conf = BattleGameFit::siteConflicts($ctxs[$gid]['fit'], $rules, $site);
                $bad  = BattleGameFit::unackedConflicts($conf, $acks) !== [];
                $acksJson = $this->encode($acks, false);
                if ($acksJson === null) {
                    return ['layouts' => -1, 'conflicts' => 0];
                }
                if (!$this->exec(
                    'UPDATE ' . $p . 'battlegame_layout SET site_rules = \'' . $this->esc(BattleGameFit::layoutSiteRules($rules)) . '\', acks = \'' . $this->esc($acksJson) . '\''
                    . ($bad ? ', needs_review = 1' : '') . ' WHERE layout_id = ' . $last
                )) {
                    return ['layouts' => -1, 'conflicts' => 0];
                }
                $n++;
                $c += $bad ? 1 : 0;
            }
            if (count($rows) < $batch) {
                break;
            }
        }
        foreach ($games as $gid) {
            if (!$this->recomputeRollUp($gid)) {
                return ['layouts' => -1, 'conflicts' => 0];
            }
        }
        return ['layouts' => $n, 'conflicts' => $c];
    }

    /** Rebuild the game's site-rule roll-up by upsert and delete of the rules no layout carries any more (no delete-all: gap locks). */
    public function recomputeRollUp(int $gameId): bool
    {
        $g = (int) $gameId;
        $p = DB_PREFIX;
        $roll = BattleGameFit::rollUp(array_map(static fn ($r) => (string) $r['site_rules'], $this->fetchAll('SELECT site_rules FROM ' . $p . 'battlegame_layout WHERE battlegame_id = ' . $g)));
        foreach ($roll as $rule => $n) {
            if (!$this->exec('INSERT INTO ' . $p . 'battlegame_site_rule (battlegame_id, rule, layouts) VALUES (' . $g . ', \'' . $this->esc($rule) . '\', ' . (int) $n . ') ON DUPLICATE KEY UPDATE layouts = VALUES(layouts)')) {
                return false;
            }
        }
        $keep = $roll ? ' AND rule NOT IN (' . implode(',', array_map(fn ($k) => '\'' . $this->esc($k) . '\'', array_keys($roll))) . ')' : '';
        return $this->exec('DELETE FROM ' . $p . 'battlegame_site_rule WHERE battlegame_id = ' . $g . $keep);
    }

    /** layout_count := the number of layout rows. Recounted, never incremented. Runs inside the caller's transaction. */
    private function recountLayouts(int $gameId): bool
    {
        $g = (int) $gameId;
        return $this->exec('UPDATE ' . DB_PREFIX . 'battlegame SET layout_count = (SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ' . $g . ') WHERE battlegame_id = ' . $g);
    }

    // -----------------------------------------------------------------------
    // Context helpers
    // -----------------------------------------------------------------------

    /**
     * The game row for a write: [row, viewer, null] or [null, null, envelope]. Not found before not allowed.
     */
    private function ownedGame(int $gameId, int $uid): array
    {
        $g = $this->game()->getRow($gameId);
        $viewer = $this->game()->viewer($uid);
        if ($g === null || !BattleGame::canView($g, $viewer) || $g['status'] !== 'active') {
            return [null, null, $this->fail('Game not found.')];
        }
        if (!empty($viewer['read_only'])) {
            return [null, null, $this->denied("Your account can't change games right now.")];
        }
        if (!BattleGame::canEdit($g, $viewer)) {
            return [null, null, $this->denied("You can't change this game.")];
        }
        return [$g, $viewer, null];
    }

    /** [layout row, game row, viewer, null] or [null, null, null, envelope]. */
    private function ownedLayout(int $layoutId, int $uid): array
    {
        $row = $this->getRow($layoutId);
        if ($row === null) {
            return [null, null, null, $this->fail(self::NOT_FOUND)];
        }
        [$g, $viewer, $refused] = $this->ownedGame((int) $row['battlegame_id'], $uid);
        if ($refused !== null) {
            return [null, null, null, $refused['Status'] === 1 ? $this->fail(self::NOT_FOUND) : $refused];
        }
        return [$row, $g, $viewer, null];
    }

    /** Inside a transaction: lock the game row and re-check it is still active and that the caller still manages it (phase 11). Null when not. */
    private function lockGame(int $gameId, int $uid): ?array
    {
        $g = $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . (int) $gameId . ' FOR UPDATE');
        if ($g === null || $g['status'] !== 'active' || !BattleGame::canEdit($g, $this->game()->viewer($uid))) {
            return null;
        }
        return $g;
    }

    /**
     * The game's references and the parts BattleGameFit and layoutWarnings read.
     *
     * @return array{refs: array, game: array, fit: array}
     */
    private function gameContext(int $gameId): array
    {
        $p = DB_PREFIX;
        $g = (int) $gameId;
        $teams = [];
        $teamIds = [];
        foreach ($this->fetchAll('SELECT team_id, name, side FROM ' . $p . 'battlegame_team WHERE battlegame_id = ' . $g . ' ORDER BY sort, team_id') as $r) {
            $teams[] = ['id' => (int) $r['team_id'], 'name' => (string) $r['name'], 'side' => isset($r['side']) ? (string) $r['side'] : null];
            $teamIds[] = (int) $r['team_id'];
        }
        $objs = [];
        $objTypes = [];
        $objStages = [];
        // SELECT *: the stage column arrives with migration 2026-12-20-battle-game-objective-stage.sql; before it, no stage is read.
        foreach ($this->fetchAll('SELECT * FROM ' . $p . 'battlegame_objective WHERE battlegame_id = ' . $g . ' ORDER BY sort, objective_id') as $r) {
            $objs[] = (int) $r['objective_id'];
            $objTypes[(int) $r['objective_id']] = (string) $r['type'];
            if (isset($r['stage']) && (int) $r['stage'] > 0) {
                $objStages[(int) $r['objective_id']] = (int) $r['stage'];
            }
        }
        $zones = array_map(static fn ($r) => (int) $r['zone_id'], $this->fetchAll('SELECT zone_id FROM ' . $p . 'battlegame_zone WHERE battlegame_id = ' . $g . ' ORDER BY sort, zone_id'));
        $row = $this->game()->getRow($gameId) ?? [];
        $props = [];
        foreach ($this->fetchAll('SELECT kind, required FROM ' . $p . 'battlegame_prop WHERE battlegame_id = ' . $g) as $r) {
            $props[] = ['kind' => (string) $r['kind'], 'required' => (int) $r['required']];
        }
        if (method_exists('BattleGameFit', 'gameFrom')) {
            $fit = BattleGameFit::gameFrom($row, $props);
        } else {
            $fit = ['props' => $props];
            foreach (['projectiles', 'spell_balls', 'siege', 'anchored_props', 'running_heavy', 'intensity', 'total_min', 'total_max', 'field_w_ft', 'field_h_ft', 'battle_category'] as $k) {
                $fit[$k] = $row[$k] ?? null;
            }
        }
        return [
            'refs' => ['team' => $teamIds, 'objective' => $objs, 'zone' => $zones, 'objective_stage' => $objStages],
            'game' => ['teams' => $teams, 'objective_ids' => $objs, 'objective_types' => $objTypes, 'team_structure' => $row['team_structure'] ?? null,
                'players_max' => ($row['total_max'] ?? null) === null ? null : (int) $row['total_max']],
            'fit'  => $fit,
        ];
    }

    /** @return list<array{rule: string, value_int: ?int, value_text: string, note: string}> */
    private function rulesOf(int $fieldId): array
    {
        $out = [];
        foreach ($this->fetchAll('SELECT rule, value_int, value_text, note FROM ' . DB_PREFIX . 'battlegame_field_rule WHERE field_id = ' . (int) $fieldId . ' ORDER BY rule') as $r) {
            $out[] = ['rule' => (string) $r['rule'], 'value_int' => $r['value_int'] === null ? null : (int) $r['value_int'], 'value_text' => (string) $r['value_text'], 'note' => (string) $r['note']];
        }
        return $out;
    }

    /**
     * The stored (clean) drawing of a field version, or null. `$share` takes a share lock on the version row and reads its latest
     * committed state: inside a transaction that is about to pin or validate against the version, so a concurrent field save cannot
     * overwrite it in place until we commit (phase 6 review M1; the field save locks the same row first).
     */
    private function versionDoc(int $fieldId, ?int $version, bool $share = false): ?array
    {
        if ($version === null) {
            return null;
        }
        $r = $this->fetchRow('SELECT doc FROM ' . DB_PREFIX . 'battlegame_field_version WHERE field_id = ' . (int) $fieldId . ' AND version = ' . (int) $version . ($share ? ' LOCK IN SHARE MODE' : ''));
        $d = $r === null ? null : json_decode((string) $r['doc'], true);
        return is_array($d) ? $d : null;
    }

    /** ['name' => ?string, 'playable_box' => ?[wFt, hFt], 'has_water' => bool] for a field version. */
    private function siteOf(int $fieldId, ?array $baseDoc, bool $showName = true): array
    {
        $fr = $this->field()->getRow($fieldId);
        $site = ['name' => $fr === null || !$showName ? null : (string) $fr['name'], 'surface' => $fr === null ? null : (string) ($fr['surface'] ?? ''),
            'playable_box' => null, 'has_water' => false];
        if ($baseDoc === null) {
            return $site;
        }
        $minX = PHP_INT_MAX;
        $maxX = -1;
        $minY = PHP_INT_MAX;
        $maxY = -1;
        foreach ($baseDoc['playable'] ?? [] as [$y, $x0, $x1]) {
            $minX = min($minX, $x0);
            $maxX = max($maxX, $x1);
            $minY = min($minY, $y);
            $maxY = max($maxY, $y);
        }
        if ($maxX >= 0) {
            $site['playable_box'] = [($maxX - $minX + 1) * BattleGameCatalog::CELL_FT, ($maxY - $minY + 1) * BattleGameCatalog::CELL_FT];
        }
        foreach ($baseDoc['layers'] ?? [] as $layer) {
            foreach ($layer['elements'] ?? [] as $e) {
                if (($e['type'] ?? '') === 'water') {
                    $site['has_water'] = true;
                }
            }
        }
        return $site;
    }

    /**
     * Site conflicts of a layout row against its pinned base and the game's current switches.
     *
     * @return array{conflicts: list<array>, unacked: list<array>, rules: array, acks: array}
     */
    private function evaluate(array $layout, array $ctx, ?int $viewerUid = null): array
    {
        if (empty($layout['base_field_id'])) {
            return ['conflicts' => [], 'unacked' => [], 'rules' => [], 'acks' => []];
        }
        $fid   = (int) $layout['base_field_id'];
        $rules = $this->rulesOf($fid);
        $acks  = BattleGameFit::validAcks($this->acksOf($layout), $rules);
        // With a viewer: a site they cannot see gets no name and no free text (review I1). Acks are judged on the real rules above.
        $show  = $viewerUid === null || $this->siteVisibleTo($fid, $viewerUid);
        $shown = $show ? $rules : self::redactRules($rules);
        $conf  = BattleGameFit::siteConflicts($ctx['fit'], $shown, $this->siteOf($fid, $this->versionDoc($fid, (int) $layout['base_version']), $show));
        return ['conflicts' => $conf, 'unacked' => BattleGameFit::unackedConflicts($conf, $acks), 'rules' => $shown, 'acks' => $acks];
    }

    /** Whether `$uid` may see the field named by a layout's pin: it is active and `canViewField` says so (the test `listForGame` uses). */
    private function siteVisibleTo(int $fieldId, int $uid): bool
    {
        $fr = $this->field()->getRow($fieldId);
        if ($fr === null || $fr['status'] !== 'active') {
            return false;
        }
        $viewer = $this->game()->viewer($uid);
        return BattleGameField::canViewField($fr, $viewer, $this->field()->administers($viewer, $fr));
    }

    /** The rules with their free text blanked (keys and numbers stay, so conflicts still compute). */
    private static function redactRules(array $rules): array
    {
        return array_map(static fn ($r) => array_merge($r, ['value_text' => '', 'note' => '']), $rules);
    }

    private function acksOf(array $row): array
    {
        $a = json_decode((string) ($row['acks'] ?? '[]'), true);
        return is_array($a) ? array_values($a) : [];
    }

    private function cleanName(string $s): string
    {
        $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';
        return trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    }

    public const FIELD_NAME_MESSAGE = 'This map carries the name of a field that is not public. Rename the map before the game is shared.';

    /**
     * A layout pinned to a field that is not public must not carry that field's name once the game is shared: the layout's name
     * shows to everyone who can see the game, and a private or park-only field's name is often a street or a backyard (review
     * gatekeeper-04; adopt() already names such layouts "At <park>" or "At my field"). Returns a refusal keyed $path, or null.
     */
    private function fieldNameRefusal(string $name, $baseFieldId, string $path = 'name'): ?array
    {
        if ($baseFieldId === null || (int) $baseFieldId <= 0) {
            return null;
        }
        $f = $this->fetchRow('SELECT name, visibility FROM ' . DB_PREFIX . 'battlegame_field WHERE field_id = ' . (int) $baseFieldId);
        if ($f === null || (string) $f['visibility'] === 'public') {
            return null;
        }
        $limit = (int) BattleGameCatalog::LIMITS['layout_name'];
        $field = mb_strtolower(mb_substr($this->cleanName((string) $f['name']), 0, $limit));
        if ($field === '' || mb_strtolower($this->cleanName($name)) !== $field) {
            return null;
        }
        return $this->fail(self::FIELD_NAME_MESSAGE) + ['Errors' => [$path => self::FIELD_NAME_MESSAGE]];
    }

    /** True when the game row is seen by anyone but its keepers: visibility above private, or a share link on. */
    private static function gameShared(array $gameRow): bool
    {
        return ($gameRow['visibility'] ?? 'private') !== 'private' || !empty($gameRow['share_slug']);
    }

    /**
     * Profanity over the layout's name and, when given, the cleaned drawing's label texts, element names and notes. Only for a
     * game that is shared (visibility above private, or a share link on), as game and field texts are (review M3).
     * Returns the refusal envelope, or null.
     */
    private function profanityRefusal(array $gameRow, array $meta, ?array $doc, ?array $baseDoc = null): ?array
    {
        if (($gameRow['visibility'] ?? 'private') === 'private' && empty($gameRow['share_slug'])) {
            return null;
        }
        $pf = new ProfanityFilter();
        foreach (BattleGameField::documentTexts($meta, $doc ?? []) + self::baseTexts($baseDoc) as $path => $text) {
            if ($text !== '' && $pf->containsProfanity($text)) {
                return $this->fail(ProfanityFilter::ERROR_MESSAGE) + ['Errors' => [$path => ProfanityFilter::ERROR_MESSAGE]];
            }
        }
        return null;
    }

    /**
     * The texts of a pinned field drawing that a reader of the game sees drawn: labels and element or no-go names, under a
     * `base.` path. Notes are never drawn for outsiders, so they are not checked (review gatekeeper-02).
     *
     * @return array<string, string>
     */
    private static function baseTexts(?array $baseDoc): array
    {
        $out = [];
        foreach (BattleGameField::documentTexts([], $baseDoc ?? []) as $path => $text) {
            if ($path !== 'name' && substr($path, -5) !== '.note') {
                $out['base.' . $path] = $text;
            }
        }
        return $out;
    }

    /**
     * The profanity check over every layout of a game (name, label texts, element names and notes), for the moment a private game
     * is shared (visibility above private, or a share link on): `profanityRefusal` only runs on saves once the game is shared
     * (phase 7 review M8). Returns the refusal envelope, or null.
     */
    public function textsRefusal(int $gameId): ?array
    {
        $pf = new ProfanityFilter();
        foreach ($this->fetchAll('SELECT layout_id, name, doc, base_field_id, base_version FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ' . (int) $gameId . ' ORDER BY sort, layout_id') as $r) {
            if (($bad = $this->fieldNameRefusal((string) $r['name'], $r['base_field_id'], 'layouts.' . (int) $r['layout_id'] . '.name')) !== null) {
                return $bad;
            }
            $doc = json_decode((string) $r['doc'], true);
            $baseDoc = $r['base_field_id'] === null ? null : $this->versionDoc((int) $r['base_field_id'], (int) $r['base_version']);
            foreach (BattleGameField::documentTexts(['name' => (string) $r['name']], is_array($doc) ? $doc : []) + self::baseTexts($baseDoc) as $path => $text) {
                if ($text !== '' && $pf->containsProfanity($text)) {
                    return $this->fail(ProfanityFilter::ERROR_MESSAGE) + ['Errors' => ['layouts.' . (int) $r['layout_id'] . '.' . $path => ProfanityFilter::ERROR_MESSAGE]];
                }
            }
        }
        return null;
    }

    /** JSON for a document or acks column, or null when it cannot be encoded (bad UTF-8, INF or NAN). */
    private function encode(array $v, bool $doc = true): ?string
    {
        try {
            return json_encode($v, ($doc ? JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES : 0) | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return null;
        }
    }

    /** @param list<array{code: string, path: string}> $errors */
    private function docRefusal(array $errors): array
    {
        $list = array_map(static fn ($e) => trim($e['code'] . ' ' . $e['path']), $errors);
        return $this->fail('This map has a problem: ' . ($list[0] ?? 'invalid') . '.') + ['Errors' => $list];
    }

    // -----------------------------------------------------------------------
    // Plumbing (copied per class, README 5.3)
    // -----------------------------------------------------------------------

    private static function nowSql(): string
    {
        return '\'' . date('Y-m-d H:i:s') . '\'';
    }

    /** @return list<array<string, mixed>> */
    private function fetchAll(string $sql): array
    {
        $this->db->Clear();
        $rs  = $this->db->DataSet($sql);
        $out = [];
        if ($rs) {
            while ($rs->Next()) {
                $out[] = $rs->CurrentFieldSet();
            }
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    private function fetchRow(string $sql): ?array
    {
        $this->db->Clear();
        $rs = $this->db->DataSet($sql);
        if ($rs && $rs->Next()) {
            return $rs->CurrentFieldSet();
        }
        return null;
    }

    private function exec(string $sql): bool
    {
        $this->db->Clear();
        if (method_exists($this->db, 'BeginTrans')) {
            switch ($sql) {
                case 'START TRANSACTION':
                    if ($this->db->BeginTrans() && $this->db->InTrans()) {
                        return true;
                    }
                    $this->db->RollbackTrans();
                    return false;
                case 'COMMIT':
                    return (bool) $this->db->CommitTrans();
                case 'ROLLBACK':
                    return $this->db->RollbackTrans() || !$this->db->InTrans() || (bool) $this->db->ExecuteChecked('ROLLBACK');
            }
        }
        if (method_exists($this->db, 'ExecuteChecked')) {
            return (bool) $this->db->ExecuteChecked($sql);
        }
        $this->db->Execute($sql);
        return true;
    }

    private function abort(string $error): array
    {
        $this->exec('ROLLBACK');
        return $this->fail($error);
    }

    private function abortWith(array $envelope): array
    {
        $this->exec('ROLLBACK');
        return $envelope;
    }

    private function lastInsertId(): int
    {
        $r = $this->fetchRow('SELECT LAST_INSERT_ID() AS new_id');
        return $r === null ? 0 : (int) $r['new_id'];
    }

    /** @param array<string, mixed> $payload */
    private function ok(array $payload = []): array
    {
        return ['Status' => 0, 'Error' => ''] + $payload;
    }

    private function fail(string $error): array
    {
        return ['Status' => 1, 'Error' => $error];
    }

    private function denied(string $error): array
    {
        return ['Status' => 3, 'Error' => $error];
    }

    private function esc($v)
    {
        return str_replace(["'", '\\'], ["''", '\\\\'], (string) $v);
    }
}
