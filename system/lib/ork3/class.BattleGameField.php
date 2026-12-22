<?php

require_once __DIR__ . '/BattleGameDb.php';

/**
 * BattleGameField: reusable playing-site drawings ("field bases"), their versions, site rules, sharing,
 * clone, transfer and moderation (phase 5, spec 7.1, 7.3, 11.1).
 *
 * All field SQL lives here. The drawing itself is validated by BattleGameMap (pure); who may see or
 * change a field reuses BattleGame's pure rules: canViewRow() with "manages" as the owner test,
 * visibleWhere() with a field owner predicate, holdLevelFor() and canRelease() on the field's scope
 * columns. Envelope as README 5.3: Status 0 ok; 1 bad request, validation and not found ("Field not
 * found." for a missing, hidden or deleted row alike); 3 not allowed for a row the caller can see.
 *
 * pinnedVersions() and onRulesChanged() are filled by phase 6 (BattleGameLayout); they run inside the caller's
 * transaction when called from a write and never begin or commit.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with no arguments: public no-arg
 * constructor, no I/O beyond `global $DB`.
 */
class BattleGameField
{
    use BattleGameDb;   // fetchAll, fetchRow, exec, execAll, abort, lastInsertId, ok, fail, denied, esc (review domain-engineer-06)

    private $db;
    private ?BattleGame $game = null;
    /** @var array<int, array> */
    private array $ownersCache = [];

    private const HOLD_MESSAGE = "An officer has unshared this field. It can't be shared again until they release it.";
    private const HOLD_CLONE_MESSAGE = "This field is on hold. It can't be cloned until the hold is released.";
    private const NOT_FOUND = 'Field not found.';

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    /** The game class supplies the viewer array, hold payloads and names. */
    private function game(): BattleGame
    {
        return $this->game ??= new BattleGame();
    }

    // -----------------------------------------------------------------------
    // Pure rules
    // -----------------------------------------------------------------------

    /**
     * May this viewer read this field row? README 5.7's rule, with "manages" (owner, or officer of the
     * owning park or kingdom) as the owner test. An ORK admin gets no private read (spec Q23); they see
     * deleted and removed rows only.
     */
    public static function canViewField(array $row, array $viewer, bool $manages): bool
    {
        return BattleGame::canViewRow($row, $viewer, $manages);
    }

    /**
     * [scope_park_id, scope_kingdom_id] snapshot when a field is shared. A player field takes the owner's home
     * park and kingdom now; a park field its park and that park's kingdom; a kingdom field only the kingdom.
     *
     * @return array{int, int}
     */
    public static function scopeFor(string $ownerType, int $ownerId, int $ownerParkId, int $ownerKingdomId, string $visibility): array
    {
        if ($visibility === 'private') {
            return [0, 0];
        }
        switch ($ownerType) {
            case 'park':
                return [$ownerId, $ownerKingdomId];
            case 'kingdom':
                return [0, $ownerId];
            default:
                return [$ownerParkId, $ownerKingdomId];
        }
    }

    private static function cleanLine(string $s): string
    {
        $s = (string) preg_replace('/[\x00-\x1F\x7F]/', '', $s);
        return (string) preg_replace('/^\p{Z}+|\p{Z}+$/u', '', $s);
    }

    private static function cleanBlock(string $s): string
    {
        $s = str_replace("\r\n", "\n", $s);
        $s = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $s);
        return (string) preg_replace('/^\p{Z}+|\p{Z}+$/u', '', trim($s));
    }

    /**
     * Name, address, notes, surface, environment and park_id of a field, cleaned and checked.
     *
     * @return array{0: array, 1: array<string, string>} [clean, errors keyed by field]
     */
    public static function normalizeMeta(array $meta): array
    {
        $L = BattleGameCatalog::LIMITS;
        $errors = [];
        $str = static fn ($v) => is_string($v) ? $v : '';
        $name = self::cleanLine($str($meta['name'] ?? ''));
        if ($name === '') {
            $errors['name'] = 'Give the field a name.';
        } elseif (mb_strlen($name) > (int) $L['field_name']) {
            $errors['name'] = 'Use at most ' . (int) $L['field_name'] . ' characters.';
        }
        $address = self::cleanLine($str($meta['address'] ?? ''));
        if (mb_strlen($address) > (int) $L['field_address']) {
            $errors['address'] = 'Use at most ' . (int) $L['field_address'] . ' characters.';
        }
        $notes = self::cleanBlock($str($meta['notes'] ?? ''));
        if (mb_strlen($notes) > (int) $L['field_notes']) {
            $errors['notes'] = 'Use at most ' . (int) $L['field_notes'] . ' characters.';
        }
        $surface = $meta['surface'] ?? 'unset';
        if (!is_string($surface) || ($surface !== 'unset' && !isset(BattleGameCatalog::FIELD_SURFACES[$surface]))) {
            $errors['surface'] = 'Pick a surface from the list.';
            $surface = 'unset';
        }
        $env = $meta['environment'] ?? 'outdoor';
        if (!is_string($env) || !isset(BattleGameCatalog::FIELD_ENVIRONMENTS[$env])) {
            $errors['environment'] = 'Pick outdoor or indoor.';
            $env = 'outdoor';
        }
        $parkRaw = $meta['park_id'] ?? 0;
        $park = 0;
        if ($parkRaw !== null && $parkRaw !== '' && $parkRaw !== 0 && $parkRaw !== '0') {
            if (is_int($parkRaw) || (is_string($parkRaw) && ctype_digit($parkRaw) && strlen($parkRaw) < 10)) {
                $park = (int) $parkRaw;
            } else {
                $errors['park_id'] = 'Pick a park from the list.';
            }
        }
        return [['name' => $name, 'address' => $address, 'notes' => $notes, 'surface' => (string) $surface, 'environment' => (string) $env, 'park_id' => $park], $errors];
    }

    /**
     * Site rules: at most field_rules, each key from SITE_RULES once, with the value its kind needs.
     *
     * @return array{0: list<array{rule: string, value_int: ?int, value_text: string, note: string}>, 1: array<string, string>}
     */
    public static function normalizeRules(array $rules): array
    {
        $L = BattleGameCatalog::LIMITS;
        $errors = [];
        $out = [];
        if (!array_is_list($rules)) {
            return [[], ['rules' => 'Bad list.']];
        }
        if (count($rules) > (int) $L['field_rules']) {
            return [[], ['rules' => 'Use at most ' . (int) $L['field_rules'] . ' site rules.']];
        }
        $seen = [];
        foreach ($rules as $i => $r) {
            $p = 'rules.' . $i;
            if (!is_array($r) || !is_string($r['rule'] ?? null) || !isset(BattleGameCatalog::SITE_RULES[$r['rule']])) {
                $errors[$p . '.rule'] = 'Pick a rule from the list.';
                continue;
            }
            $key = $r['rule'];
            if (isset($seen[$key])) {
                $errors[$p . '.rule'] = 'That rule is already on the list.';
                continue;
            }
            $seen[$key] = true;
            $kind = BattleGameCatalog::SITE_RULES[$key][2];
            $valueInt = null;
            $valueText = '';
            if ($kind === 'int') {
                $v = $r['value_int'] ?? null;
                if (is_string($v) && preg_match('/^\d{1,5}$/', $v)) {
                    $v = (int) $v;
                }
                if (!is_int($v) || $v < 1 || $v > (int) $L['max_players_cap']) {
                    $errors[$p . '.value_int'] = 'Enter a number from 1 to ' . (int) $L['max_players_cap'] . '.';
                } else {
                    $valueInt = $v;
                }
            } elseif ($kind === 'text') {
                $t = self::cleanLine(is_string($r['value_text'] ?? null) ? $r['value_text'] : '');
                if ($t === '') {
                    $errors[$p . '.value_text'] = 'Say what applies.';
                } elseif (mb_strlen($t) > (int) $L['rule_value_text']) {
                    $errors[$p . '.value_text'] = 'Use at most ' . (int) $L['rule_value_text'] . ' characters.';
                } else {
                    $valueText = $t;
                }
            }
            $note = self::cleanLine(is_string($r['note'] ?? null) ? $r['note'] : '');
            if (mb_strlen($note) > (int) $L['rule_note']) {
                $errors[$p . '.note'] = 'Use at most ' . (int) $L['rule_note'] . ' characters.';
            }
            $out[] = ['rule' => $key, 'value_int' => $valueInt, 'value_text' => $valueText, 'note' => $note];
        }
        return [$out, $errors];
    }

    /** Every short text of a cleaned document, for the profanity check: [path => text]. */
    public static function documentTexts(array $meta, array $doc): array
    {
        $t = ['name' => (string) ($meta['name'] ?? '')];
        foreach ($doc['nogo'] ?? [] as $i => $z) {
            $t['nogo.' . $i . '.name'] = (string) ($z['name'] ?? '');
            $t['nogo.' . $i . '.note'] = (string) ($z['note'] ?? '');
        }
        foreach ($doc['layers'] ?? [] as $l => $layer) {
            foreach ($layer['elements'] ?? [] as $i => $e) {
                $t['layers.' . $l . '.elements.' . $i . '.name'] = (string) ($e['name'] ?? '');
                $t['layers.' . $l . '.elements.' . $i . '.note'] = (string) ($e['note'] ?? '');
            }
        }
        foreach ($doc['labels'] ?? [] as $i => $lab) {
            $t['labels.' . $i . '.text'] = (string) ($lab['text'] ?? '');
        }
        return $t;
    }

    // -----------------------------------------------------------------------
    // Reads
    // -----------------------------------------------------------------------

    public function getRow(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        return $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame_field WHERE field_id = ' . (int) $id);
    }

    /** The raw row a share link names, or null. The slug must be 16 lowercase letters and digits. */
    public function getBySlug(string $slug): ?array
    {
        if (!preg_match('/^[a-z0-9]{16}$/', $slug)) {
            return null;
        }
        return $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame_field WHERE share_slug = \'' . $this->esc($slug) . '\'');
    }

    /**
     * Owner or officer of the owning park or kingdom, ignoring the read-only flag (it decides what a viewer
     * reads, not what they may change). A kingdom officer reaches the parks of their kingdom and its
     * principalities, the way HasAuthority walks park to kingdom.
     */
    public function administers(array $viewer, array $row): bool
    {
        $uid = (int) ($viewer['uid'] ?? 0);
        if ($uid <= 0) {
            return false;
        }
        switch ((string) $row['owner_type']) {
            case 'player':
                return (int) $row['owner_id'] === $uid;
            case 'park':
                return in_array((int) $row['owner_id'], $this->officerParkIds($viewer), true);
            case 'kingdom':
                return in_array((int) $row['owner_id'], array_map('intval', $viewer['officer_kingdom_ids'] ?? []), true);
        }
        return false;
    }

    /** Shared means above private OR reachable by a link: both put the texts in front of other people. */
    private function isShared(array $row): bool
    {
        return (string) $row['visibility'] !== 'private' || ($row['share_slug'] ?? null) !== null;
    }

    /** JSON for a document column, or null when it cannot be encoded (bad UTF-8, INF or NAN). */
    private function encodeDoc(array $doc): ?string
    {
        try {
            return json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return null;
        }
    }

    /**
     * Parks the viewer holds directly, plus every park of a kingdom they hold (principalities included).
     * Retired parks count for managing what they already own (review n6); `$activeOnly` drops them, for the
     * places a new field may be made.
     */
    private function officerParkIds(array $viewer, bool $activeOnly = false): array
    {
        $uid = (int) ($viewer['uid'] ?? 0);
        if ($uid <= 0) {
            return [];
        }
        $cacheKey = $activeOnly ? 'parks_active' : 'parks';
        if (isset($this->ownersCache[$uid][$cacheKey])) {
            return $this->ownersCache[$uid][$cacheKey];
        }
        $ids = [];
        if (isset($viewer['manage_park_ids']) && is_array($viewer['manage_park_ids'])) {
            // BattleGame::viewer() already worked out held parks plus every park of a held kingdom.
            foreach ($viewer['manage_park_ids'] as $p) {
                if ((int) $p > 0) {
                    $ids[(int) $p] = true;
                }
            }
            $kingdoms = [];
        } else {
            foreach ((array) ($viewer['officer_park_ids'] ?? []) as $p) {
                if ((int) $p > 0) {
                    $ids[(int) $p] = true;
                }
            }
            $kingdoms = array_values(array_filter(array_map('intval', (array) ($viewer['officer_kingdom_ids'] ?? [])), static fn ($k) => $k > 0));
        }
        if ($kingdoms) {
            foreach ($this->fetchAll('SELECT park_id FROM ' . DB_PREFIX . 'park WHERE kingdom_id IN (' . implode(',', $kingdoms) . ')') as $r) {
                $ids[(int) $r['park_id']] = true;
            }
        }
        if ($activeOnly && $ids) {
            $ids = [];
            // Re-read which of the candidates are active (a directly held park may be retired too).
            foreach ($this->fetchAll('SELECT park_id FROM ' . DB_PREFIX . 'park WHERE active = \'Active\' AND park_id IN (' . implode(',', $this->officerParkIds($viewer)) . ')') as $r) {
                $ids[(int) $r['park_id']] = true;
            }
        }
        return $this->ownersCache[$uid][$cacheKey] = array_keys($ids);
    }

    /** May this user change this field? Read-only players (suspended or penalty-boxed) never may. */
    public function canManage(int $uid, array $row): bool
    {
        $viewer = $this->game()->viewer($uid);
        return !$viewer['read_only'] && $this->administers($viewer, $row);
    }

    /**
     * Where this user may create or move a field: themselves, each park they officer (directly or through a
     * kingdom) and each kingdom they officer. [{type, id, label}]
     */
    public function ownersFor(int $uid): array
    {
        $viewer = $this->game()->viewer($uid);
        if ($uid <= 0 || $viewer['uid'] <= 0) {
            return [];
        }
        $out = [['type' => 'player', 'id' => $uid, 'label' => 'Me']];
        $parkIds = $this->officerParkIds($viewer, true);
        if ($parkIds) {
            foreach ($this->fetchAll('SELECT p.park_id, p.name, p.kingdom_id, k.name AS kingdom_name FROM ' . DB_PREFIX . 'park p LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = p.kingdom_id WHERE p.park_id IN (' . implode(',', $parkIds) . ') ORDER BY p.name') as $r) {
                // kingdom_id and kingdom say which kingdom a park belongs to, so a picker can group a kingdom officer's parks under it.
                $out[] = ['type' => 'park', 'id' => (int) $r['park_id'], 'label' => (string) $r['name'], 'kingdom_id' => (int) $r['kingdom_id'], 'kingdom' => (string) ($r['kingdom_name'] ?? '')];
            }
        }
        $kids = array_values(array_filter(array_map('intval', $viewer['officer_kingdom_ids']), static fn ($k) => $k > 0));
        if ($kids) {
            foreach ($this->fetchAll('SELECT kingdom_id, name FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id IN (' . implode(',', $kids) . ') ORDER BY name') as $r) {
                $out[] = ['type' => 'kingdom', 'id' => (int) $r['kingdom_id'], 'label' => (string) $r['name']];
            }
        }
        return $out;
    }

    private function ownerAllowed(int $uid, string $type, int $id): bool
    {
        foreach ($this->ownersFor($uid) as $o) {
            if ($o['type'] === $type && (int) $o['id'] === $id) {
                return true;
            }
        }
        return false;
    }

    /** Owner label of a raw row: a persona, a park name or a kingdom name. */
    private function ownerLabel(array $row): string
    {
        $id = (int) $row['owner_id'];
        switch ((string) $row['owner_type']) {
            case 'park':
                return (string) ($this->game()->parkName($id) ?? '');
            case 'kingdom':
                return (string) ($this->game()->kingdomName($id) ?? '');
        }
        return $this->game()->persona($id);
    }

    /** The visibility rule as one SQL boolean for the alias (default f): README 5.7 with a field owner predicate. */
    public function visibleWhere(array $viewer, string $alias = 'f'): string
    {
        $uid = (int) ($viewer['uid'] ?? 0);
        $ownerSql = null;
        if ($uid > 0) {
            $parts = ['(' . $alias . '.owner_type = \'player\' AND ' . $alias . '.owner_id = ' . $uid . ')'];
            if ($parks = $this->officerParkIds($viewer)) {
                $parts[] = '(' . $alias . '.owner_type = \'park\' AND ' . $alias . '.owner_id IN (' . implode(',', array_map('intval', $parks)) . '))';
            }
            if ($kingdoms = array_values(array_filter(array_map('intval', (array) $viewer['officer_kingdom_ids']), static fn ($k) => $k > 0))) {
                $parts[] = '(' . $alias . '.owner_type = \'kingdom\' AND ' . $alias . '.owner_id IN (' . implode(',', $kingdoms) . '))';
            }
            $ownerSql = '(' . implode(' OR ', $parts) . ')';
        }
        return $this->game()->visibleWhere($viewer, $alias, false, $ownerSql);
    }

    /**
     * Versions of the field that a layout pins; saving over one makes a new version instead. A locking read (share mode): it
     * must see a pin another transaction has just committed, and `saveDoc` holds the version row first so a pin in progress
     * is waited for (phase 6 review M1).
     */
    protected function pinnedVersions(int $fieldId): array
    {
        return array_map(
            static fn ($r) => (int) $r['base_version'],
            $this->fetchAll('SELECT DISTINCT base_version FROM ' . DB_PREFIX . 'battlegame_layout WHERE base_field_id = ' . (int) $fieldId . ' LOCK IN SHARE MODE')
        );
    }

    /** Called after the site rules change: layouts on this field refresh their snapshot and conflicts. Runs inside the caller's transaction. */
    protected function onRulesChanged(int $fieldId): array
    {
        return (new BattleGameLayout())->recomputeForField($fieldId);
    }

    private function notFound(): array
    {
        return $this->fail(self::NOT_FOUND);
    }

    /** The row, the viewer and whether the viewer manages it; [null, null, false] when it may not be seen. */
    private function resolve(int $id, int $uid, ?string $slug = null): array
    {
        $row = $this->getRow($id);
        $viewer = $this->game()->viewer($uid, $slug);
        if ($row === null) {
            return [null, $viewer, false];
        }
        $manages = $this->administers($viewer, $row);
        if (!self::canViewField($row, $viewer, $manages) && !$this->mayRead($row, $viewer)) {
            return [null, $viewer, false];
        }
        return [$row, $viewer, $manages];
    }

    /** An officer who may release a hold, or an admin for an admin hold, reads the held private field (D21). */
    private function mayRead(array $row, array $viewer): bool
    {
        return BattleGame::mayReadHeld($row, $viewer);
    }

    private function docRow(int $fieldId, int $version): ?array
    {
        return $this->fetchRow('SELECT doc, change_note, created_at FROM ' . DB_PREFIX . 'battlegame_field_version WHERE field_id = ' . (int) $fieldId . ' AND version = ' . (int) $version);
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
     * The field, its drawing and everything the page needs. `$version` null is the current one; another
     * version is readable only by a manager. A row the caller may not see is answered as missing.
     */
    public function get(int $id, int $uid, ?string $slug = null, ?int $version = null): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        [$row, $viewer, $manages] = $this->resolve($id, $uid, $slug);
        if ($row === null) {
            return $this->notFound();
        }
        // An admin reading a removed or deleted field (private ones included) is on the record (review gatekeeper-10).
        $this->game()->recordAdminRead('field', (int) $id, $row, $viewer, $manages);
        $canManage = $manages && !$viewer['read_only'] && $row['status'] === 'active';
        $current = (int) $row['current_version'];
        $want = $version ?? $current;
        if ($want !== $current && !$canManage) {
            return $this->notFound();
        }
        $vr = $this->docRow($id, $want);
        if ($vr === null) {
            return $this->notFound();
        }
        $doc = json_decode((string) $vr['doc'], true);
        if (!is_array($doc)) {
            return $this->fail('This field could not be read.');
        }
        $active = $row['status'] === 'active';
        $held = $row['hold_by'] !== null;
        $versions = [];
        if ($canManage) {
            foreach ($this->fetchAll('SELECT version, created_at, change_note FROM ' . DB_PREFIX . 'battlegame_field_version WHERE field_id = ' . (int) $id . ' ORDER BY version DESC') as $v) {
                $versions[] = ['version' => (int) $v['version'], 'created_at' => (string) $v['created_at'], 'change_note' => (string) $v['change_note']];
            }
        }
        $parent = null;
        if ($row['parent_id'] !== null) {
            $p = $this->getRow((int) $row['parent_id']);
            if ($p !== null && self::canViewField($p, $viewer, $this->administers($viewer, $p))) {
                $parent = ['id' => (int) $p['field_id'], 'name' => (string) $p['name']];
            }
        }
        $parkName = (int) $row['park_id'] > 0 ? (string) ($this->game()->parkName((int) $row['park_id']) ?? '') : '';
        $viewable = self::canViewField($row, $viewer, $manages);
        $field = [
            'id'              => (int) $row['field_id'],
            'meta'            => [
                'name' => (string) $row['name'], 'address' => (string) $row['address'], 'notes' => (string) $row['notes'],
                'surface' => (string) $row['surface'], 'environment' => (string) $row['environment'],
                'park_id' => (int) $row['park_id'], 'park_name' => $parkName,
            ],
            'owner'           => ['type' => (string) $row['owner_type'], 'id' => (int) $row['owner_id'], 'label' => $this->ownerLabel($row)],
            'created_by_me'   => (int) $row['created_by'] === (int) $viewer['uid'],
            'visibility'      => (string) $row['visibility'],
            'scope_label'     => $this->game()->scopeLabel($row),
            'status'          => (string) $row['status'],
            'version'         => $want,
            'rev'             => (int) $row['rev'],
            'current_version' => $current,
            'versions'        => $versions,
            'doc'             => $doc,
            'rules'           => $this->rulesOf($id),
            'summary'         => [
                'grid_w' => (int) $row['grid_w'], 'grid_h' => (int) $row['grid_h'],
                'playable_cells' => (int) $row['playable_cells'], 'nogo_cells' => (int) $row['nogo_cells'],
                'playable_sqft' => (int) $row['playable_cells'] * 25,
            ],
            'change_note'     => (string) $vr['change_note'],
            'can_manage'      => $canManage,
            'can_clone'       => $viewable && $active && !$held && $viewer['uid'] > 0 && !$viewer['read_only'],
            'can_unshare'     => $active && !$held && BattleGame::holdLevelFor($row, $viewer) !== null,
            'can_release'     => $active && BattleGame::canRelease($row, $viewer),
            'can_moderate'    => false,
            'can_remove'      => !empty($viewer['is_admin']) && $active,
            'can_restore'     => !empty($viewer['is_admin']) && $row['status'] === 'removed',
            'can_link_off'    => $this->game()->linkOffReach($row, $viewer),
            'pinned_by'       => (int) ($this->fetchRow('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'battlegame_layout WHERE base_field_id = ' . (int) $id)['n'] ?? 0),
            'parent'          => $parent,
            'via_slug'        => $slug !== null && $slug !== '' && $row['share_slug'] !== null && hash_equals((string) $row['share_slug'], $slug),
            'hold'            => null,
            'created_at'      => (string) $row['created_at'],
            'updated_at'      => (string) $row['updated_at'],
        ];
        $field['can_moderate'] = $field['can_unshare'] || $field['can_release'];
        if ($held && ($manages || BattleGame::canRelease($row, $viewer))) {
            $field['hold'] = $this->game()->holdPayload($row);
        }
        if ($canManage) {
            $field['share_slug'] = $row['share_slug'] === null ? null : (string) $row['share_slug'];
        }
        return $this->ok(['Field' => $field]);
    }

    /**
     * Fields the viewer may see, for the list page and pickers. Filters: scope (mine | park | kingdom | public |
     * all | removed | held), q, park_id. Newest edit first.
     *
     * @return array Status, Total, Rows [{id, name, owner_label, grid_w, grid_h, playable_sqft, visibility, version, is_mine}]
     */
    public function listFor(array $viewer, array $filters, int $offset = 0, int $limit = 25): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        $L = BattleGameCatalog::LIMITS;
        $limit = max(1, min((int) $L['page_size_max'], $limit));
        $offset = max(0, $offset);
        $uid = (int) ($viewer['uid'] ?? 0);
        $scope = is_string($filters['scope'] ?? null) ? $filters['scope'] : 'all';
        $w = ['f.status = \'active\'', $this->visibleWhere($viewer, 'f')];
        $admin = !empty($viewer['is_admin']) && $uid > 0;
        switch ($scope) {
            case 'mine':
                $w[] = $uid > 0 ? $this->manageSql($viewer, 'f') : '0 = 1';
                break;
            case 'park':
                $park = (int) ($filters['scope_park_id'] ?? 0) ?: (int) ($viewer['park_id'] ?? 0);
                $w[] = $park > 0 ? 'f.scope_park_id = ' . $park . ' AND f.visibility <> \'private\'' : '0 = 1';
                break;
            case 'kingdom':
                $kid = (int) ($filters['scope_kingdom_id'] ?? 0);
                $ks  = $kid > 0
                    ? array_merge([$kid], $this->game()->principalitiesOf($kid))
                    : array_values(array_filter(array_map('intval', $viewer['kingdom_match_ids'] ?? []), static fn ($i) => $i > 0));
                $w[] = $ks ? 'f.scope_kingdom_id IN (' . implode(',', $ks) . ') AND f.visibility <> \'private\'' : '0 = 1';
                break;
            case 'public':
                $w[] = 'f.visibility = \'public\'';
                break;
            case 'removed':
                $w = $admin ? ['f.status = \'removed\''] : ['0 = 1'];
                break;
            case 'held':
                $w = $admin ? ['f.status = \'active\'', 'f.hold_by IS NOT NULL', 'f.hold_level = \'admin\''] : ['0 = 1'];
                break;
        }
        $parkFilter = (int) ($filters['park_id'] ?? 0);
        if ($parkFilter > 0) {
            $w[] = '(f.park_id = ' . $parkFilter . ' OR (f.owner_type = \'park\' AND f.owner_id = ' . $parkFilter . '))';
        }
        $q = is_string($filters['q'] ?? null) ? trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', mb_scrub($filters['q']))) : '';
        $q = mb_substr($q, 0, (int) $L['q_chars']);
        if ($q !== '') {
            $ft = BattleGame::fulltextQuery($q);
            if ($ft !== null) {
                $w[] = 'MATCH(f.name, f.address) AGAINST (\'' . $this->esc($ft) . '\' IN BOOLEAN MODE)';
            } else {
                $w[] = 'f.name LIKE \'' . $this->esc(addcslashes($q, '%_\\')) . '%\'';
            }
        }
        $where = implode(' AND ', $w);
        $total = $this->fetchRow('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'battlegame_field f WHERE ' . $where);
        if ($total === null) {
            return $this->fail('Could not load the fields.');
        }
        $rows = [];
        foreach ($this->fetchAll(
            'SELECT f.* FROM ' . DB_PREFIX . 'battlegame_field f WHERE ' . $where . ' ORDER BY f.updated_at DESC, f.field_id DESC LIMIT ' . $limit . ' OFFSET ' . $offset
        ) as $r) {
            $rows[] = [
                'id' => (int) $r['field_id'], 'name' => (string) $r['name'], 'owner_label' => $this->ownerLabel($r),
                'owner_type' => (string) $r['owner_type'],
                'grid_w' => (int) $r['grid_w'], 'grid_h' => (int) $r['grid_h'], 'playable_sqft' => (int) $r['playable_cells'] * 25,
                'visibility' => (string) $r['visibility'], 'version' => (int) $r['current_version'],
                'updated_at' => (string) $r['updated_at'],
                'is_mine' => $this->administers($viewer, $r),
                'url' => 'index.php?Route=BattleGame/field/' . (int) $r['field_id'],
            ];
        }
        return $this->ok(['Total' => (int) $total['n'], 'Rows' => $rows]);
    }

    /** The "viewer manages this row" test as SQL (the same rule as administers()). */
    private function manageSql(array $viewer, string $alias): string
    {
        $uid = (int) $viewer['uid'];
        $parts = ['(' . $alias . '.owner_type = \'player\' AND ' . $alias . '.owner_id = ' . $uid . ')'];
        if ($parks = $this->officerParkIds($viewer)) {
            $parts[] = '(' . $alias . '.owner_type = \'park\' AND ' . $alias . '.owner_id IN (' . implode(',', array_map('intval', $parks)) . '))';
        }
        if ($kingdoms = array_values(array_filter(array_map('intval', (array) $viewer['officer_kingdom_ids']), static fn ($k) => $k > 0))) {
            $parts[] = '(' . $alias . '.owner_type = \'kingdom\' AND ' . $alias . '.owner_id IN (' . implode(',', $kingdoms) . '))';
        }
        return '(' . implode(' OR ', $parts) . ')';
    }

    // -----------------------------------------------------------------------
    // Writes
    // -----------------------------------------------------------------------

    /** Decode and validate a raw document string. Returns [clean, summary, warnings, null] or [null, null, null, envelope]. */
    private function checkDoc(string $rawDoc): array
    {
        $d = BattleGameMap::decode($rawDoc);
        if (!$d['ok']) {
            return [null, null, null, $this->docRefusal($d['errors'])];
        }
        [$clean, $errors, $warnings, $summary] = BattleGameMap::validateField($d['doc']);
        if ($errors) {
            return [null, null, null, $this->docRefusal($errors)];
        }
        return [$clean, $summary, $warnings, null];
    }

    /** @param list<array{code: string, path: string}> $errors */
    private function docRefusal(array $errors): array
    {
        $list = array_map(static fn ($e) => trim($e['code'] . ' ' . $e['path']), $errors);
        return $this->fail('This drawing has a problem: ' . ($list[0] ?? 'invalid') . '.') + ['Errors' => $list];
    }

    private function createLimitRefusal(int $uid, string $ownerType, int $ownerId): ?array
    {
        $L = BattleGameCatalog::LIMITS;
        $n = (int) ($this->fetchRow('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'battlegame_field WHERE owner_type = \'' . $this->esc($ownerType) . '\' AND owner_id = ' . (int) $ownerId . ' AND status = \'active\'')['n'] ?? 0);
        $cap = $ownerType === 'player' ? (int) $L['fields_per_player'] : (int) $L['fields_per_org'];
        $perDay = (int) ($L['fields_per_day'] ?? 20);
        $today = (int) ($this->fetchRow('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'battlegame_field WHERE created_by = ' . (int) $uid . ' AND created_at > \'' . date('Y-m-d H:i:s', time() - 86400) . '\'')['n'] ?? 0);
        if ($today >= $perDay) {
            return $this->fail('You have made ' . $perDay . ' fields in the last day. Try again tomorrow.');
        }
        if ($n >= $cap) {
            return $this->fail($ownerType === 'player'
                ? 'You have ' . $cap . ' fields already. Delete one to make room.'
                : 'That ' . $ownerType . ' has ' . $cap . ' fields already. Delete one to make room.');
        }
        return null;
    }

    /**
     * Inside the write transaction: lock the author's row (it serialises the daily cap) and, for a park or kingdom owner, that
     * row too (it serialises the owner cap), then count again, so two requests at cap minus one cannot both pass. Always lock in
     * this order (author, then org), as BattleGame::lockedLimitRefusal does. Returns a refusal envelope, or null when there is room.
     */
    private function lockedCreateLimitRefusal(int $uid, string $ownerType, int $ownerId): ?array
    {
        $p     = DB_PREFIX;
        $locks = ['SELECT mundane_id AS id FROM ' . $p . 'mundane WHERE mundane_id = ' . (int) $uid . ' FOR UPDATE'];
        if ($ownerType === 'park') {
            $locks[] = 'SELECT park_id AS id FROM ' . $p . 'park WHERE park_id = ' . (int) $ownerId . ' FOR UPDATE';
        } elseif ($ownerType === 'kingdom') {
            $locks[] = 'SELECT kingdom_id AS id FROM ' . $p . 'kingdom WHERE kingdom_id = ' . (int) $ownerId . ' FOR UPDATE';
        }
        foreach ($locks as $sql) {
            if ($this->fetchRow($sql) === null) {
                return $this->fail('Could not save the field.');
            }
        }
        return $this->createLimitRefusal($uid, $ownerType, $ownerId);
    }

    /**
     * New field with its first drawing. The owner is the caller or a park or kingdom they officer.
     *
     * @return array Status, Id, Warnings | Errors (meta keyed by field, or the drawing's "code path" list)
     */
    public function create(int $uid, string $ownerType, int $ownerId, array $meta, string $rawDoc): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        $viewer = $this->game()->viewer($uid);
        if ($uid <= 0 || $viewer['uid'] <= 0) {
            return $this->denied('Sign in to make a field.');
        }
        if ($viewer['read_only']) {
            return $this->denied("Your account can't make fields right now.");
        }
        if (!in_array($ownerType, ['player', 'park', 'kingdom'], true)) {
            return $this->fail('Pick who owns this field.');
        }
        if ($ownerType === 'player' ? $ownerId !== $uid : !$this->ownerAllowed($uid, $ownerType, $ownerId)) {
            return $this->denied("You can't make fields for that " . $ownerType . '.');
        }
        [$m, $errors] = self::normalizeMeta($meta);
        if (!$errors && $m['park_id'] > 0 && $this->game()->parkName($m['park_id']) === null) {
            $errors['park_id'] = 'Pick a park from the list.';
        }
        if ($errors) {
            return $this->fail('Please fix the highlighted fields.') + ['Errors' => $errors];
        }
        if (($refusal = $this->createLimitRefusal($uid, $ownerType, $ownerId)) !== null) {
            return $refusal;
        }
        [$clean, $summary, $warnings, $bad] = $this->checkDoc($rawDoc);
        if ($bad !== null) {
            return $bad;
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not save the field.');
        }
        // Lock the author row, then the owner's org row, and run the caps again (review gatekeeper-15, domain-engineer-13).
        if (($refusal = $this->lockedCreateLimitRefusal($uid, $ownerType, $ownerId)) !== null) {
            return $this->abortWith($refusal);
        }
        $now = self::nowSql();
        if (!$this->exec(
            'INSERT INTO ' . DB_PREFIX . 'battlegame_field (owner_type, owner_id, created_by, name, park_id, address, notes, surface, environment,
                current_version, grid_w, grid_h, playable_cells, nogo_cells, visibility, status, created_at, updated_at)
             VALUES (\'' . $ownerType . '\', ' . (int) $ownerId . ', ' . (int) $uid . ', \'' . $this->esc($m['name']) . '\', ' . (int) $m['park_id'] . ', \''
            . $this->esc($m['address']) . '\', \'' . $this->esc($m['notes']) . '\', \'' . $this->esc($m['surface']) . '\', \'' . $this->esc($m['environment'])
            . '\', 1, ' . (int) $summary['grid_w'] . ', ' . (int) $summary['grid_h'] . ', ' . (int) $summary['playable_cells'] . ', ' . (int) $summary['nogo_cells']
            . ', \'private\', \'active\', ' . $now . ', ' . $now . ')'
        )) {
            return $this->abort('Could not save the field.');
        }
        $id = $this->lastInsertId();
        if ($id <= 0
            || !$this->insertVersion($id, 1, $clean, 'First drawing', $uid)
            || !$this->logActivity($id, $uid, 'create', null)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not save the field.');
        }
        return $this->ok(['Id' => $id, 'Warnings' => array_map(static fn ($e) => trim($e['code'] . ' ' . $e['path']), $warnings)]);
    }

    private function insertVersion(int $fieldId, int $version, array $clean, string $note, int $uid): bool
    {
        $json = $this->encodeDoc($clean);
        if ($json === null) {
            return false;
        }
        return $this->exec(
            'INSERT INTO ' . DB_PREFIX . 'battlegame_field_version (field_id, version, doc, doc_schema, change_note, created_by, created_at)
             VALUES (' . (int) $fieldId . ', ' . (int) $version . ', \'' . $this->esc($json) . '\', 1, \''
            . $this->esc(mb_substr($note, 0, (int) BattleGameCatalog::LIMITS['field_change_note'])) . '\', ' . (int) $uid . ', ' . self::nowSql() . ')'
        );
    }

    /** Resolve the row for a write: [row, null] or [null, envelope]. Not found before not allowed. */
    private function manageable(int $id, int $uid): array
    {
        [$row, $viewer, $manages] = $this->resolve($id, $uid);
        if ($row === null) {
            return [null, $this->notFound()];
        }
        if ($row['status'] !== 'active') {
            return [null, $this->notFound()];
        }
        if ($viewer['read_only']) {
            return [null, $this->denied("Your account can't change fields right now.")];
        }
        if (!$manages) {
            return [null, $this->denied("You can't change this field.")];
        }
        return [$row, null];
    }

    /**
     * Save the drawing. An unpinned version is overwritten; a pinned one (a layout uses it) gets a new
     * version. The posted `loadedRev` is the `rev` the editor last saw; it must equal the stored one under
     * the row lock (else Stale), and every successful save adds 1 (review I1: current_version alone cannot
     * tell two managers apart while saves overwrite in place).
     *
     * @return array Status, Version, Rev, Created (bool), Warnings | Status 1 with Stale
     */
    public function saveDoc(int $id, int $uid, string $rawDoc, int $loadedRev, string $note = ''): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        [$row, $refused] = $this->manageable($id, $uid);
        if ($refused !== null) {
            return $refused;
        }
        $note = self::cleanLine($note);
        if (mb_strlen($note) > (int) BattleGameCatalog::LIMITS['field_change_note']) {
            return $this->fail('Use at most ' . (int) BattleGameCatalog::LIMITS['field_change_note'] . ' characters for the note.') + ['Errors' => ['note' => 'Too long.']];
        }
        [$clean, $summary, $warnings, $bad] = $this->checkDoc($rawDoc);
        if ($bad !== null) {
            return $bad;
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not save the field.');
        }
        $locked = $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame_field WHERE field_id = ' . (int) $id . ' FOR UPDATE');
        if ($locked === null || $locked['status'] !== 'active') {
            return $this->abortWith($this->notFound());
        }
        if (!$this->administers($this->game()->viewer($uid), $locked)) {   // review n7: re-check on the locked row
            return $this->abortWith($this->denied("You can't change this field."));
        }
        $current = (int) $locked['current_version'];
        $rev = (int) $locked['rev'];
        if ($rev !== $loadedRev) {
            return $this->abortWith($this->fail('This field was changed elsewhere. Reload to see it.') + ['Stale' => true]);
        }
        // Lock the current version row before asking who pins it: a layout being pinned to it holds this row (share) until its
        // transaction ends, so we wait for it and then see its pin (phase 6 review M1). Lock order: field row, version row.
        $this->fetchRow('SELECT version FROM ' . DB_PREFIX . 'battlegame_field_version WHERE field_id = ' . (int) $id . ' AND version = ' . $current . ' FOR UPDATE');
        $created = in_array($current, array_map('intval', $this->pinnedVersions($id)), true);
        $version = $created ? $current + 1 : $current;
        if ($this->isShared($locked) && ($bad = $this->profanityRefusal($row, $clean)) !== null) {
            return $this->abortWith($bad);
        }
        $encoded = $this->encodeDoc($clean);
        if ($encoded === null) {
            return $this->abort('Could not save the field.');
        }
        $json = $this->esc($encoded);
        if ($created && $this->versionCount($id) >= (int) (BattleGameCatalog::LIMITS['field_versions_max'] ?? 200)) {
            return $this->abortWith($this->fail('This field has too many versions; clone it to start fresh.'));
        }
        $ok = $created
            ? $this->insertVersion($id, $version, $clean, $note, $uid)
            : $this->exec('UPDATE ' . DB_PREFIX . 'battlegame_field_version SET doc = \'' . $json . '\', change_note = \'' . $this->esc($note) . '\', created_by = ' . (int) $uid
                . ', created_at = ' . self::nowSql() . ' WHERE field_id = ' . (int) $id . ' AND version = ' . (int) $current);
        if (!$ok || !$this->exec(
            'UPDATE ' . DB_PREFIX . 'battlegame_field SET rev = rev + 1, current_version = ' . (int) $version . ', grid_w = ' . (int) $summary['grid_w'] . ', grid_h = ' . (int) $summary['grid_h']
            . ', playable_cells = ' . (int) $summary['playable_cells'] . ', nogo_cells = ' . (int) $summary['nogo_cells'] . ', updated_at = ' . self::nowSql() . ' WHERE field_id = ' . (int) $id
        ) || !$this->exec('COMMIT')) {
            return $this->abort('Could not save the field.');
        }
        return $this->ok([
            'Version' => $version, 'Rev' => $rev + 1, 'Created' => $created,
            'Warnings' => array_map(static fn ($e) => trim($e['code'] . ' ' . $e['path']), $warnings),
        ]);
    }

    private function versionCount(int $fieldId): int
    {
        return (int) ($this->fetchRow('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'battlegame_field_version WHERE field_id = ' . (int) $fieldId)['n'] ?? 0);
    }

    /** ROLLBACK and return an envelope. */
    private function abortWith(array $envelope): array
    {
        $this->exec('ROLLBACK');
        return $envelope;
    }

    /**
     * Inside an open transaction: lock the row and check, on the locked row, that it is still active and the
     * caller still manages it (a concurrent transfer may have changed the owner since manageable(); review n7).
     * Returns [locked row, null] or [null, envelope] with the transaction already rolled back.
     */
    private function lockManaged(int $id, int $uid): array
    {
        $locked = $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame_field WHERE field_id = ' . (int) $id . ' FOR UPDATE');
        if ($locked === null || $locked['status'] !== 'active') {
            return [null, $this->abortWith($this->notFound())];
        }
        if (!$this->administers($this->game()->viewer($uid), $locked)) {
            return [null, $this->abortWith($this->denied("You can't change this field."))];
        }
        return [$locked, null];
    }

    /** Name, address, notes, surface, environment and park. Never touches versions. */
    public function updateMeta(int $id, int $uid, array $meta): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        [$row, $refused] = $this->manageable($id, $uid);
        if ($refused !== null) {
            return $refused;
        }
        [$m, $errors] = self::normalizeMeta($meta);
        if (!$errors && $m['park_id'] > 0 && $this->game()->parkName($m['park_id']) === null) {
            $errors['park_id'] = 'Pick a park from the list.';
        }
        if ($errors) {
            return $this->fail('Please fix the highlighted fields.') + ['Errors' => $errors];
        }
        if ($this->isShared($row)) {
            $pf = new ProfanityFilter();
            foreach (['name' => $m['name'], 'address' => $m['address'], 'notes' => $m['notes']] as $k => $t) {
                if ($t !== '' && $pf->containsProfanity($t)) {
                    return $this->fail(ProfanityFilter::ERROR_MESSAGE) + ['Errors' => [$k => ProfanityFilter::ERROR_MESSAGE]];
                }
            }
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not save the field.');
        }
        [$locked, $refusal] = $this->lockManaged($id, $uid);
        if ($refusal !== null) {
            return $refusal;
        }
        if (!$this->exec(
            'UPDATE ' . DB_PREFIX . 'battlegame_field SET name = \'' . $this->esc($m['name']) . '\', address = \'' . $this->esc($m['address']) . '\', notes = \'' . $this->esc($m['notes'])
            . '\', surface = \'' . $this->esc($m['surface']) . '\', environment = \'' . $this->esc($m['environment']) . '\', park_id = ' . (int) $m['park_id']
            . ', updated_at = ' . self::nowSql() . ' WHERE field_id = ' . (int) $id . ' AND status = \'active\''
        ) || !$this->exec('COMMIT')) {
            return $this->abort('Could not save the field.');
        }
        return $this->ok();
    }

    /**
     * Replace the site rules. Runs onRulesChanged() in the same transaction.
     *
     * @return array Status, Rules, LayoutsAffected, NewConflicts
     */
    public function setRules(int $id, int $uid, array $rules): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        [$row, $refused] = $this->manageable($id, $uid);
        if ($refused !== null) {
            return $refused;
        }
        [$clean, $errors] = self::normalizeRules($rules);
        if ($errors) {
            return $this->fail('Please fix the highlighted fields.') + ['Errors' => $errors];
        }
        if ($this->isShared($row) && ($bad = $this->firstProfane($this->ruleTexts($clean))) !== null) {
            return $bad;
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not save the site rules.');
        }
        [$locked, $refusal] = $this->lockManaged($id, $uid);
        if ($refusal !== null) {
            return $refusal;
        }
        if (!$this->exec('DELETE FROM ' . DB_PREFIX . 'battlegame_field_rule WHERE field_id = ' . (int) $id)) {
            return $this->abort('Could not save the site rules.');
        }
        foreach ($clean as $r) {
            if (!$this->exec(
                'INSERT INTO ' . DB_PREFIX . 'battlegame_field_rule (field_id, rule, value_int, value_text, note) VALUES (' . (int) $id . ', \'' . $this->esc($r['rule']) . '\', '
                . ($r['value_int'] === null ? 'NULL' : (int) $r['value_int']) . ', \'' . $this->esc($r['value_text']) . '\', \'' . $this->esc($r['note']) . '\')'
            )) {
                return $this->abort('Could not save the site rules.');
            }
        }
        $effects = $this->onRulesChanged($id);
        if ((int) ($effects['layouts'] ?? 0) < 0) {
            return $this->abort('Could not save the site rules.');
        }
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame_field SET updated_at = ' . self::nowSql() . ' WHERE field_id = ' . (int) $id) || !$this->exec('COMMIT')) {
            return $this->abort('Could not save the site rules.');
        }
        return $this->ok(['Rules' => $clean, 'LayoutsAffected' => (int) ($effects['layouts'] ?? 0), 'NewConflicts' => (int) ($effects['conflicts'] ?? 0)]);
    }

    /**
     * Profanity over the name, address, notes, no-go names and notes, element names, label texts and every rule
     * note and value text (review m7); null when clean. `$row` carries the stored name, address and notes,
     * `$rules` defaults to the stored site rules.
     */
    private function profanityRefusal(array $row, array $doc, ?array $rules = null): ?array
    {
        $texts = self::documentTexts(['name' => (string) $row['name']], $doc);
        $texts['address'] = (string) ($row['address'] ?? '');
        $texts['notes'] = (string) ($row['notes'] ?? '');
        return $this->firstProfane($texts + $this->ruleTexts($rules ?? $this->rulesOf((int) $row['field_id'])));
    }

    /** @return array<string, string> rules.<i>.note / rules.<i>.value_text => text */
    private function ruleTexts(array $rules): array
    {
        $t = [];
        foreach (array_values($rules) as $i => $r) {
            $t['rules.' . $i . '.note'] = (string) ($r['note'] ?? '');
            $t['rules.' . $i . '.value_text'] = (string) ($r['value_text'] ?? '');
        }
        return $t;
    }

    private function firstProfane(array $texts): ?array
    {
        $pf = new ProfanityFilter();
        foreach ($texts as $path => $text) {
            if ($text !== '' && $pf->containsProfanity($text)) {
                return $this->fail(ProfanityFilter::ERROR_MESSAGE) + ['Errors' => [$path => ProfanityFilter::ERROR_MESSAGE]];
            }
        }
        return null;
    }

    /** The current drawing of a field, decoded; null when missing or unreadable. */
    private function currentDoc(array $row): ?array
    {
        $vr = $this->docRow((int) $row['field_id'], (int) $row['current_version']);
        $doc = $vr === null ? null : json_decode((string) $vr['doc'], true);
        return is_array($doc) ? $doc : null;
    }

    /** A home park and kingdom of the caller (an owner's, for a player field). */
    private function homeOf(int $uid): array
    {
        $v = $this->game()->viewer($uid);
        return [(int) $v['park_id'], (int) $v['kingdom_id']];
    }

    /**
     * Change who can see a field. Sharing above private needs the profanity check, a home park or
     * kingdom for the level asked, and no hold. The scope is snapshotted now (scopeFor()).
     *
     * @return array Status, Visibility, ScopeLabel
     */
    public function setVisibility(int $id, int $uid, string $visibility): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        [$row, $refused] = $this->manageable($id, $uid);
        if ($refused !== null) {
            return $refused;
        }
        if (!isset(BattleGameCatalog::VISIBILITIES[$visibility])) {
            return $this->fail('Pick who can see this field.');
        }
        $old = (string) $row['visibility'];
        if ($visibility === $old) {
            return $this->ok(['Visibility' => $old, 'ScopeLabel' => $this->game()->scopeLabel($row)]);
        }
        $raising = $visibility !== 'private';
        if ($raising && $row['hold_by'] !== null) {
            return $this->denied(self::HOLD_MESSAGE);
        }
        $ownerType = (string) $row['owner_type'];
        [$homePark, $homeKingdom] = $this->homeOf($uid);
        $scope = [0, 0];
        if ($raising) {
            $parkId = $homePark;
            $kingdomId = $homeKingdom;
            if ($ownerType === 'park') {
                $parkId = (int) $row['owner_id'];
                $kingdomId = (int) (($this->fetchRow('SELECT kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $parkId)['kingdom_id'] ?? 0));
            } elseif ($ownerType === 'kingdom') {
                $kingdomId = (int) $row['owner_id'];
            }
            if ($visibility === 'park' && $ownerType === 'kingdom') {
                return $this->fail("A kingdom's field can be shared with the kingdom or everyone.");
            }
            if ($visibility === 'park' && $parkId <= 0) {
                return $this->fail('You need a home park to share with your park.');
            }
            if ($visibility === 'kingdom' && $kingdomId <= 0) {
                return $this->fail('You need a home kingdom to share with your kingdom.');
            }
            $doc = $this->currentDoc($row);
            if ($doc === null) {
                return $this->fail('This field could not be read.');
            }
            if (($bad = $this->profanityRefusal($row, $doc)) !== null) {
                return $bad;
            }
            $scope = self::scopeFor($ownerType, (int) $row['owner_id'], $parkId, $kingdomId, $visibility);
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not change who can see this field.');
        }
        [$locked, $refusal] = $this->lockManaged($id, $uid);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($raising && $locked['hold_by'] !== null) {
            return $this->abortWith($this->denied(self::HOLD_MESSAGE));
        }
        $set = ['visibility = \'' . $this->esc($visibility) . '\''];
        if ($raising) {
            $set[] = 'scope_park_id = ' . (int) $scope[0];
            $set[] = 'scope_kingdom_id = ' . (int) $scope[1];
        }
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame_field SET ' . implode(', ', $set) . ' WHERE field_id = ' . (int) $id)
            || !$this->logActivity($id, $uid, 'visibility', $old . ' -> ' . $visibility)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not change who can see this field.');
        }
        return $this->ok(['Visibility' => $visibility, 'ScopeLabel' => $this->game()->scopeLabel($this->getRow($id) ?? $row)]);
    }

    private function newSlug(): string
    {
        $chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $out = '';
        for ($i = 0; $i < 16; $i++) {
            $out .= $chars[random_int(0, 35)];
        }
        return $out;
    }

    /**
     * Switch the share link on, off, or make a new one (on | off | regenerate).
     *
     * @return array Status, Slug (null when off)
     */
    public function setShareLink(int $id, int $uid, string $mode): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        [$row, $refused] = $this->manageable($id, $uid);
        if ($refused !== null) {
            return $refused;
        }
        if (!in_array($mode, ['on', 'off', 'regenerate'], true)) {
            return $this->fail('Pick on, off or a new link.');
        }
        $current = $row['share_slug'] === null ? null : (string) $row['share_slug'];
        if ($mode === 'regenerate' && $current === null) {
            $mode = 'on';
        }
        if ($mode === 'off' && $current === null) {
            return $this->ok(['Slug' => null]);
        }
        if ($mode !== 'off' && $row['hold_by'] !== null) {
            return $this->denied(self::HOLD_MESSAGE);
        }
        if ($mode === 'on' && $current !== null) {
            return $this->ok(['Slug' => $current]);
        }
        if ($mode !== 'off') {
            $doc = $this->currentDoc($row);
            if ($doc === null) {
                return $this->fail('This field could not be read.');
            }
            if (($bad = $this->profanityRefusal($row, $doc)) !== null) {
                return $bad;
            }
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not change the share link.');
        }
        [$locked, $refusal] = $this->lockManaged($id, $uid);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($mode !== 'off' && $locked['hold_by'] !== null) {
            return $this->abortWith($this->denied(self::HOLD_MESSAGE));
        }
        $slug = null;
        if ($mode !== 'off') {
            for ($i = 0; $i < 5 && $slug === null; $i++) {
                $try = $this->newSlug();
                if ($this->fetchRow('SELECT 1 AS x FROM ' . DB_PREFIX . 'battlegame_field WHERE share_slug = \'' . $try . '\'') === null) {
                    $slug = $try;
                }
            }
            if ($slug === null) {
                return $this->abort('Could not make a link. Try again.');
            }
        }
        $action = $mode === 'off' ? 'link_off' : ($mode === 'on' ? 'link_on' : 'link_regen');
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame_field SET share_slug = ' . ($slug === null ? 'NULL' : '\'' . $slug . '\'') . ' WHERE field_id = ' . (int) $id)
            || !$this->logActivity($id, $uid, $action, null)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not change the share link.');
        }
        return $this->ok(['Slug' => $slug]);
    }

    /**
     * Copy a field the caller can see (a link counts) into a private field of their own: meta, the current
     * drawing as version 1 and the site rules; `parent_id` names the source. A held field cannot be cloned.
     *
     * @return array Status, Id
     */
    public function cloneField(int $id, int $uid, string $ownerType, int $ownerId, ?string $slug = null): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        $viewer = $this->game()->viewer($uid, $slug);
        if ($uid <= 0 || $viewer['uid'] <= 0) {
            return $this->denied('Sign in to clone fields.');
        }
        if ($viewer['read_only']) {
            return $this->denied("Your account can't clone fields right now.");
        }
        $row = $this->getRow($id);
        if ($row === null || $row['status'] !== 'active' || !(self::canViewField($row, $viewer, $this->administers($viewer, $row)) || BattleGame::mayReadHeld($row, $viewer))) {
            return $this->notFound();
        }
        if ($row['hold_by'] !== null) {
            return $this->denied(self::HOLD_CLONE_MESSAGE);
        }
        if (!in_array($ownerType, ['player', 'park', 'kingdom'], true)) {
            return $this->fail('Pick who owns the copy.');
        }
        if ($ownerType === 'player' ? $ownerId !== $uid : !$this->ownerAllowed($uid, $ownerType, $ownerId)) {
            return $this->denied("You can't make fields for that " . $ownerType . '.');
        }
        if (($refusal = $this->createLimitRefusal($uid, $ownerType, $ownerId)) !== null) {
            return $refusal;
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not clone the field.');
        }
        if (($refusal = $this->lockedCreateLimitRefusal($uid, $ownerType, $ownerId)) !== null) {
            return $this->abortWith($refusal);
        }
        $locked = $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame_field WHERE field_id = ' . (int) $id . ' FOR UPDATE');
        if ($locked === null || $locked['status'] !== 'active' || !(self::canViewField($locked, $viewer, $this->administers($viewer, $locked)) || BattleGame::mayReadHeld($locked, $viewer))) {
            return $this->abortWith($this->notFound());
        }
        if ($locked['hold_by'] !== null) {
            return $this->abortWith($this->denied(self::HOLD_CLONE_MESSAGE));
        }
        $vr = $this->docRow($id, (int) $locked['current_version']);
        $doc = $vr === null ? null : json_decode((string) $vr['doc'], true);
        if (!is_array($doc)) {
            return $this->abort('Could not clone the field.');
        }
        $now = self::nowSql();
        if (!$this->exec(
            'INSERT INTO ' . DB_PREFIX . 'battlegame_field (owner_type, owner_id, created_by, name, park_id, address, notes, surface, environment, current_version,
                grid_w, grid_h, playable_cells, nogo_cells, visibility, parent_id, status, created_at, updated_at)
             SELECT \'' . $ownerType . '\', ' . (int) $ownerId . ', ' . (int) $uid . ', name, park_id, address, notes, surface, environment, 1,
                grid_w, grid_h, playable_cells, nogo_cells, \'private\', ' . (int) $id . ', \'active\', ' . $now . ', ' . $now . '
             FROM ' . DB_PREFIX . 'battlegame_field WHERE field_id = ' . (int) $id
        )) {
            return $this->abort('Could not clone the field.');
        }
        $newId = $this->lastInsertId();
        if ($newId <= 0
            || !$this->insertVersion($newId, 1, $doc, 'Cloned from #' . (int) $id, $uid)
            || !$this->exec(
                'INSERT INTO ' . DB_PREFIX . 'battlegame_field_rule (field_id, rule, value_int, value_text, note)
                 SELECT ' . $newId . ', rule, value_int, value_text, note FROM ' . DB_PREFIX . 'battlegame_field_rule WHERE field_id = ' . (int) $id
            )
            || !$this->logActivity($newId, $uid, 'copy', 'from #' . (int) $id)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not clone the field.');
        }
        return $this->ok(['Id' => $newId]);
    }

    /**
     * Move a field between the owners the caller holds: Personal, a park they officer or a kingdom they officer (a kingdom
     * officer reaches the kingdom's parks). Only someone who manages the field as it stands may move it, so an officer who
     * stops being one can no longer edit or move an org field. Back to Personal is only for the player who made it. The
     * scope is re-snapshotted for the new owner when the field is shared.
     */
    public function transfer(int $id, int $uid, string $ownerType, int $ownerId): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        [$row, $refused] = $this->manageable($id, $uid);
        if ($refused !== null) {
            return $refused;
        }
        if (!in_array($ownerType, ['player', 'park', 'kingdom'], true)) {
            return $this->denied("You can't move fields to that owner.");
        }
        if ($ownerType === 'player') {
            if ($ownerId !== $uid) {
                return $this->denied('A field can only be moved to yourself.');
            }
            if ((int) $row['created_by'] !== $uid && !($row['owner_type'] === 'player' && (int) $row['owner_id'] === $uid)) {
                return $this->denied('Only the player who made a field can take it back as personal.');
            }
        } elseif (!$this->ownerAllowed($uid, $ownerType, $ownerId)) {
            return $this->denied("You can't move fields to that " . ($ownerType === 'kingdom' ? 'kingdom' : 'park') . '.');
        }
        if ((string) $row['owner_type'] === $ownerType && (int) $row['owner_id'] === $ownerId) {
            return $this->ok();
        }
        if (($refusal = $this->createLimitRefusal($uid, $ownerType, $ownerId)) !== null) {
            return $refusal;
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not move the field.');
        }
        if (($refusal = $this->lockedCreateLimitRefusal($uid, $ownerType, $ownerId)) !== null) {
            return $this->abortWith($refusal);
        }
        $locked = $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame_field WHERE field_id = ' . (int) $id . ' FOR UPDATE');
        if ($locked === null || $locked['status'] !== 'active'
            || $locked['owner_type'] !== $row['owner_type'] || (int) $locked['owner_id'] !== (int) $row['owner_id']
            || !$this->administers($this->game()->viewer($uid), $locked)) {
            return $this->abortWith($this->notFound());
        }
        $set = ['owner_type = \'' . $ownerType . '\'', 'owner_id = ' . (int) $ownerId];
        if ($locked['visibility'] !== 'private') {
            $visibility = (string) $locked['visibility'];
            if ($ownerType === 'player') {
                [$homePark, $homeKingdom] = $this->homeOf($uid);
                $kingdomId = $homeKingdom;
                if (($visibility === 'park' && $homePark <= 0) || ($visibility === 'kingdom' && $homeKingdom <= 0)) {
                    $visibility = 'private';
                    $set[] = 'visibility = \'private\'';
                }
                [$sp, $sk] = self::scopeFor('player', $uid, $homePark, $kingdomId, $visibility);
            } else {
                $kingdomId = $ownerType === 'kingdom' ? $ownerId : (int) ($this->fetchRow('SELECT kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = ' . (int) $ownerId)['kingdom_id'] ?? 0);
                [$sp, $sk] = self::scopeFor($ownerType, $ownerId, $ownerType === 'park' ? $ownerId : 0, $kingdomId, $visibility);
                if ($ownerType === 'kingdom' && $visibility === 'park') {
                    $set[] = 'visibility = \'kingdom\'';
                }
            }
            $set[] = 'scope_park_id = ' . (int) $sp;
            $set[] = 'scope_kingdom_id = ' . (int) $sk;
        }
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame_field SET ' . implode(', ', $set) . ' WHERE field_id = ' . (int) $id)
            || !$this->logActivity($id, $uid, 'transfer', $row['owner_type'] . ' -> ' . $ownerType . ' #' . (int) $ownerId)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not move the field.');
        }
        return $this->ok();
    }

    /** Soft delete: status 'deleted'. Version rows stay. Clears the share link. */
    public function delete(int $id, int $uid): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        [$row, $refused] = $this->manageable($id, $uid);
        if ($refused !== null) {
            return $refused;
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not delete the field.');
        }
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame_field SET status = \'deleted\', share_slug = NULL, updated_at = ' . self::nowSql() . ' WHERE field_id = ' . (int) $id . ' AND status = \'active\'')
            || !$this->logActivity($id, $uid, 'delete', null)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not delete the field.');
        }
        return $this->ok();
    }

    // -----------------------------------------------------------------------
    // Moderation (the phase 4 actions with subject 'field')
    // -----------------------------------------------------------------------

    private function reasonProblem(string $reason): ?array
    {
        $len = mb_strlen($reason);
        $cap = (int) BattleGameCatalog::LIMITS['reason_chars'];
        if ($len < 1 || $len > $cap) {
            return ['Status' => 1, 'Error' => 'Please fix the highlighted fields.', 'Errors' => ['reason' => 'Say why, for the owner (up to ' . $cap . ' characters).']];
        }
        return null;
    }

    /**
     * Switch off the share link of a field someone else keeps (review gatekeeper-07): an officer of its keeper or an ORK admin
     * (BattleGame::linkOffReach), with a reason the keeper reads in the history. Nothing else changes and no hold is placed.
     *
     * @return array Status, Slug (null) | Errors['reason'] | 3 not allowed
     */
    public function linkOff(int $id, int $uid, string $reason): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        $viewer = $this->game()->viewer($uid);
        $row = $this->getRow($id);
        if ($uid <= 0 || $row === null || $row['status'] !== 'active') {
            return $this->notFound();
        }
        if (!$this->game()->linkOffReach($row, $viewer)) {
            if (!self::canViewField($row, $viewer, $this->administers($viewer, $row))) {
                return $this->notFound();
            }
            return $row['share_slug'] === null ? $this->ok(['Slug' => null]) : $this->denied("You can't turn off this field's link.");
        }
        $reason = self::cleanLine($reason);
        if (($bad = $this->reasonProblem($reason)) !== null) {
            return $bad;
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not turn off the link.');
        }
        $locked = $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame_field WHERE field_id = ' . (int) $id . ' FOR UPDATE');
        if ($locked === null || $locked['status'] !== 'active') {
            return $this->abortWith($this->notFound());
        }
        if ($locked['share_slug'] === null) {
            return $this->abortWith($this->ok(['Slug' => null]));
        }
        if (!$this->game()->linkOffReach($locked, $viewer)) {
            return $this->abortWith($this->denied("You can't turn off this field's link."));
        }
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame_field SET share_slug = NULL WHERE field_id = ' . (int) $id)
            || !$this->logActivity($id, $uid, 'mod_link_off', $reason)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not turn off the link.');
        }
        return $this->ok(['Slug' => null]);
    }

    /** Take a shared field back to private and hold it there (officers of its scope, and admins for public ones). */
    public function unshare(int $id, int $uid, string $reason): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        $viewer = $this->game()->viewer($uid);
        $row = $this->getRow($id);
        $adminReach = !empty($viewer['is_admin']) && $row !== null && $row['status'] === 'active' && $row['visibility'] !== 'private';
        if ($uid <= 0 || $row === null || !(self::canViewField($row, $viewer, $this->administers($viewer, $row)) || $adminReach || BattleGame::mayReadHeld($row, $viewer))) {
            return $this->notFound();
        }
        if ($row['hold_by'] !== null && $row['status'] === 'active') {
            return $this->fail('This field is already unshared.');
        }
        if (BattleGame::holdLevelFor($row, $viewer) === null) {
            return $this->denied("You can't unshare this field.");
        }
        $reason = self::cleanLine($reason);
        if (($bad = $this->reasonProblem($reason)) !== null) {
            return $bad;
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not unshare the field.');
        }
        $locked = $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame_field WHERE field_id = ' . (int) $id . ' FOR UPDATE');
        if ($locked === null || $locked['status'] !== 'active') {
            return $this->abortWith($this->notFound());
        }
        $level = BattleGame::holdLevelFor($locked, $viewer);
        if ($level === null) {
            return $this->abortWith($this->denied("You can't unshare this field."));
        }
        if ($locked['hold_by'] !== null) {
            return $this->abortWith($this->fail('This field is already unshared.'));
        }
        if (!$this->exec(
            'UPDATE ' . DB_PREFIX . 'battlegame_field SET visibility = \'private\', share_slug = NULL, hold_by = ' . (int) $uid . ', hold_at = ' . self::nowSql()
            . ', hold_reason = \'' . $this->esc($reason) . '\', hold_level = \'' . $this->esc($level) . '\' WHERE field_id = ' . (int) $id
        )
            || !$this->logActivity($id, $uid, 'unshare', $reason)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not unshare the field.');
        }
        return $this->ok(['Visibility' => 'private', 'GameStatus' => 'active']);
    }

    /** Clear a hold. The field stays private. */
    public function release(int $id, int $uid): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        $viewer = $this->game()->viewer($uid);
        $row = $this->getRow($id);
        if ($uid <= 0 || $row === null || $row['status'] !== 'active') {
            return $this->notFound();
        }
        if (!BattleGame::canRelease($row, $viewer)) {
            // Review m1: someone who can read the row is told why not; everyone else sees it as missing.
            if (!(self::canViewField($row, $viewer, $this->administers($viewer, $row)) || BattleGame::mayReadHeld($row, $viewer))) {
                return $this->notFound();
            }
            if ($row['hold_by'] === null) {
                return $this->fail('This field is not on hold.');
            }
            $who = ['park' => 'an officer of the park or its kingdom', 'kingdom' => 'a kingdom officer', 'parent' => 'an officer of the parent kingdom', 'admin' => 'an ORK admin'][(string) $row['hold_level']] ?? 'an officer of the level that placed it';
            return $this->denied('Only ' . $who . ' can release this hold.');
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not release the field.');
        }
        $locked = $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame_field WHERE field_id = ' . (int) $id . ' FOR UPDATE');
        if ($locked === null || $locked['status'] !== 'active' || !BattleGame::canRelease($locked, $viewer)) {
            return $this->abortWith($this->notFound());
        }
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame_field SET hold_by = NULL, hold_at = NULL, hold_reason = NULL, hold_level = NULL WHERE field_id = ' . (int) $id)
            || !$this->logActivity($id, $uid, 'release', null)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not release the field.');
        }
        return $this->ok(['Visibility' => (string) $locked['visibility'], 'GameStatus' => 'active']);
    }

    /** Admin only: take an active field out of the library for everyone but admins. */
    public function remove(int $id, int $uid, string $reason): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        $viewer = $this->game()->viewer($uid);
        $row = $this->getRow($id);
        if ($uid <= 0 || $row === null || !(!empty($viewer['is_admin']) || self::canViewField($row, $viewer, $this->administers($viewer, $row)))) {
            return $this->notFound();
        }
        if (empty($viewer['is_admin'])) {
            return $this->denied("You can't remove this field.");
        }
        $reason = self::cleanLine($reason);
        if (($bad = $this->reasonProblem($reason)) !== null) {
            return $bad;
        }
        if ($row['status'] !== 'active') {
            return $this->fail('Only active fields can be removed.');
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not remove the field.');
        }
        $locked = $this->fetchRow('SELECT status FROM ' . DB_PREFIX . 'battlegame_field WHERE field_id = ' . (int) $id . ' FOR UPDATE');
        if ($locked === null || $locked['status'] !== 'active') {
            return $this->abortWith($this->fail('Only active fields can be removed.'));
        }
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame_field SET status = \'removed\', share_slug = NULL WHERE field_id = ' . (int) $id)
            || !$this->logActivity($id, $uid, 'remove', $reason)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not remove the field.');
        }
        return $this->ok(['Visibility' => (string) $row['visibility'], 'GameStatus' => 'removed']);
    }

    /** Admin only: bring a removed field back (visibility and any hold as they were; the link stays off). */
    public function restore(int $id, int $uid): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        $viewer = $this->game()->viewer($uid);
        $row = $this->getRow($id);
        if ($uid <= 0 || $row === null || !(!empty($viewer['is_admin']) || self::canViewField($row, $viewer, $this->administers($viewer, $row)))) {
            return $this->notFound();
        }
        if (empty($viewer['is_admin'])) {
            return $this->denied("You can't restore this field.");
        }
        if ($row['status'] !== 'removed') {
            return $this->fail('Only removed fields can be restored.');
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not restore the field.');
        }
        $locked = $this->fetchRow('SELECT status FROM ' . DB_PREFIX . 'battlegame_field WHERE field_id = ' . (int) $id . ' FOR UPDATE');
        if ($locked === null || $locked['status'] !== 'removed') {
            return $this->abortWith($this->fail('Only removed fields can be restored.'));
        }
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame_field SET status = \'active\' WHERE field_id = ' . (int) $id)
            || !$this->logActivity($id, $uid, 'restore', null)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not restore the field.');
        }
        return $this->ok(['Visibility' => (string) $row['visibility'], 'GameStatus' => 'active']);
    }

    /**
     * Sharing and moderation history of a field, newest first: the managers, anyone who may moderate it or
     * release its hold, and admins. A field that is not active shows its history to admins only.
     *
     * @return array Status, Rows [{action, detail, at, by: {id, persona}}]
     */
    public function activity(int $id, int $uid): array
    {
        if (!BattleGame::enabled()) {
            return $this->fail('Not available.');
        }
        $viewer = $this->game()->viewer($uid);
        $row = $this->getRow($id);
        if ($uid <= 0 || $row === null) {
            return $this->notFound();
        }
        $allowed = !empty($viewer['is_admin'])
            || ($row['status'] === 'active' && ($this->administers($viewer, $row) || BattleGame::holdLevelFor($row, $viewer) !== null || BattleGame::canRelease($row, $viewer)));
        if (!$allowed) {
            return $this->notFound();
        }
        $out = [];
        foreach ($this->fetchAll(
            'SELECT a.action, a.detail, a.created_at, a.mundane_id, m.persona FROM ' . DB_PREFIX . 'battlegame_activity a
             LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = a.mundane_id
             WHERE a.subject_type = \'field\' AND a.subject_id = ' . (int) $id . '
             ORDER BY a.created_at DESC, a.activity_id DESC LIMIT 100'
        ) as $r) {
            $detail = $r['detail'] === null ? null : (string) $r['detail'];
            if ($r['action'] === 'copy' && $detail !== null && preg_match('/^from #(\d+)$/', $detail, $m)) {
                $src = $this->getRow((int) $m[1]);
                if ($src === null || !self::canViewField($src, $viewer, $this->administers($viewer, $src))) {
                    $detail = null;
                }
            }
            $out[] = [
                'action' => (string) $r['action'], 'detail' => $detail, 'at' => (string) $r['created_at'],
                'by' => ['id' => (int) $r['mundane_id'], 'persona' => (string) ($r['persona'] ?? '')],
            ];
        }
        return $this->ok(['Rows' => $out]);
    }

    private function logActivity(int $fieldId, int $uid, string $action, ?string $detail): bool
    {
        $detailSql = $detail === null ? 'NULL' : '\'' . $this->esc(mb_substr($detail, 0, (int) BattleGameCatalog::LIMITS['reason_chars'])) . '\'';
        return $this->exec(
            'INSERT INTO ' . DB_PREFIX . 'battlegame_activity (subject_type, subject_id, mundane_id, action, detail, created_at)
             VALUES (\'field\', ' . (int) $fieldId . ', ' . (int) $uid . ', \'' . $this->esc($action) . '\', ' . $detailSql . ', ' . self::nowSql() . ')'
        );
    }

    // -----------------------------------------------------------------------
    // DB helpers (README 5.2)
    // -----------------------------------------------------------------------

    private static function nowSql(): string
    {
        return '\'' . date('Y-m-d H:i:s') . '\'';
    }
}
