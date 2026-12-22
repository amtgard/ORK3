<?php

require_once __DIR__ . '/BattleGameDb.php';

/**
 * BattleGame — the battle game library's domain class: all SQL and all authorization.
 *
 * Spec sections 4 (calls), 6 (data), 9 (sharing and visibility), 11 (rules). The pure
 * vocabulary, validation and derived values live in BattleGameCatalog; this class
 * persists them and decides who may see and change what.
 *
 * Every public method that can fail returns the domain envelope
 * ['Status' => 0, 'Error' => ''] + payload (README 5.3). The `$uid` argument is the
 * session user, passed down by the controller; 0 means signed out. Because methods
 * trust `$uid`, no BattleGame class may ever be added to the JsonServer list.
 *
 * NOTE: startup.php instantiates every class in system/lib/ork3 with `new BattleGame()`,
 * so the constructor must stay argument-free and do no I/O.
 */
class BattleGame
{
    use BattleGameDb;   // fetchAll, fetchRow, exec, execAll, abort, lastInsertId, ok, fail, denied, esc (review domain-engineer-06)

    private $db;

    /** @var BattleGameField|null one helper per request for suggest(), made on first use */
    private ?BattleGameField $fieldHelper = null;

    private function fieldHelper(): BattleGameField
    {
        return $this->fieldHelper ??= new BattleGameField();
    }

    /** @var array<string, array> viewer arrays by "uid|slug" */
    private array $viewerCache = [];

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // -----------------------------------------------------------------------
    // Kill switch (README 5.10)
    // -----------------------------------------------------------------------

    /** Undefined means off: config.dist.php opts in. */
    public static function enabled(): bool
    {
        return defined('BGL_ENABLED') && (bool) constant('BGL_ENABLED');
    }

    /**
     * Games kept by a park or kingdom (phase 11, D97). Undefined means on. Off stops new org games, copies to an
     * org and transfers; it never stops the read or manage rules (an existing org game stays with its org).
     */
    public static function orgGamesEnabled(): bool
    {
        return !defined('BGL_ORG_GAMES') || (bool) constant('BGL_ORG_GAMES');
    }

    // -----------------------------------------------------------------------
    // Visibility (README 5.7): pure
    // -----------------------------------------------------------------------

    /** The viewer array of a signed-out visitor presenting no link. */
    public static function emptyViewer(): array
    {
        return [
            'uid'                 => 0,
            'park_id'             => 0,
            'kingdom_id'          => 0,
            'parent_kingdom_id'   => 0,
            'kingdom_match_ids'   => [],
            'officer_park_ids'    => [],
            'officer_kingdom_ids' => [],
            // Kingdoms the viewer reaches only as an ancestor's officer (a principality under a kingdom they hold).
            'officer_via_parent_kingdom_ids' => [],
            // officer_park_ids plus every park (any status) whose kingdom is in officer_kingdom_ids: the parks the viewer manages (phase 11).
            'manage_park_ids'     => [],
            'is_admin'            => false,
            'read_only'           => false,
            'via_slug'            => null,
        ];
    }

    /** Does the viewer manage the row (README 5.7 rule 2, phase 11)? See manages(). */
    private static function isOwnerOf(array $row, array $viewer): bool
    {
        return self::manages($row, $viewer);
    }

    /**
     * [type, id] of the row's owner (README D90). A row with no owner_type key (a collection row, a test row) is a player's,
     * owned by owner_mundane_id. A player row whose owner_id is 0 (written before the phase 11 backfill) is its
     * owner_mundane_id's. An unknown type owns nothing: ['none', 0].
     */
    public static function ownerRef(array $row): array
    {
        if (!array_key_exists('owner_type', $row)) {
            return ['player', (int) ($row['owner_mundane_id'] ?? 0)];   // legacy owner
        }
        $type = (string) $row['owner_type'];
        $id   = (int) ($row['owner_id'] ?? 0);
        if ($type === 'player' && $id === 0) {
            $id = (int) ($row['owner_mundane_id'] ?? 0);                // legacy owner
        }
        return isset(BattleGameCatalog::OWNER_TYPES[$type]) ? [$type, $id] : ['none', 0];
    }

    /**
     * Does the viewer manage this row (README 5.7 rule 2)? Its player-owner, or an officer of the owning park (directly, or
     * through the park's kingdom or a kingdom above it) or of the owning kingdom (or a kingdom above it). Ignores read_only: it
     * decides what a viewer reads; canEdit adds read_only.
     */
    public static function manages(array $row, array $viewer): bool
    {
        $uid = (int) ($viewer['uid'] ?? 0);
        [$type, $id] = self::ownerRef($row);
        if ($uid <= 0 || $id <= 0) {
            return false;
        }
        $ints = static fn ($l): array => array_map('intval', (array) $l);
        switch ($type) {
            case 'player':
                return $id === $uid;
            case 'park':
                return in_array($id, $ints($viewer['officer_park_ids'] ?? []), true) || in_array($id, $ints($viewer['manage_park_ids'] ?? []), true);
            case 'kingdom':
                return in_array($id, $ints($viewer['officer_kingdom_ids'] ?? []), true);
        }
        return false;
    }

    /** The viewer is this row's player-owner (not an officer of an owning org). "Mine", "Yours", the save refusal. */
    public static function isPersonalOwner(array $row, array $viewer): bool
    {
        [$type, $id] = self::ownerRef($row);
        return $type === 'player' && $id > 0 && $id === (int) ($viewer['uid'] ?? 0);
    }

    /**
     * May a hold be placed on this row at this level? Not at or below the owning org's own level: its officers manage the game and
     * would simply change who sees it (and could lift their own hold). Player rows: any level (unchanged).
     */
    public static function holdAllowedFor(array $row, string $level): bool
    {
        [$type] = self::ownerRef($row);
        if ($type === 'park') {
            return $level !== 'park';
        }
        if ($type === 'kingdom') {
            return $level === 'parent' || $level === 'admin';
        }
        return true;
    }

    /** May this viewer read this row? The row needs owner_mundane_id, visibility, scope ids, share_slug, status. */
    public static function canView(array $row, array $viewer): bool
    {
        return self::canViewRow($row, $viewer, self::isOwnerOf($row, $viewer));
    }

    /** The visibility rules in README 5.7 order. $isOwner lets later phases pass their own owner test. */
    public static function canViewRow(array $row, array $viewer, bool $isOwner): bool
    {
        // 1. Anything not active is for admins only.
        if (($row['status'] ?? 'active') !== 'active') {
            return !empty($viewer['is_admin']);
        }
        // 2. The owner.
        if ($isOwner) {
            return true;
        }
        // 3. A share link.
        $via  = $viewer['via_slug'] ?? null;
        $slug = $row['share_slug'] ?? null;
        if (is_string($via) && $via !== '' && is_string($slug) && $slug !== '' && hash_equals($slug, $via)) {
            return true;
        }
        $visibility = (string) ($row['visibility'] ?? 'private');
        // 4. Public.
        if ($visibility === 'public') {
            return true;
        }
        if ((int) ($viewer['uid'] ?? 0) <= 0) {
            return false;
        }
        // 5. Kingdom (own, parent, principalities).
        $scopeKingdom = (int) ($row['scope_kingdom_id'] ?? 0);
        if ($visibility === 'kingdom' && $scopeKingdom > 0
            && in_array($scopeKingdom, array_map('intval', $viewer['kingdom_match_ids'] ?? []), true)) {
            return true;
        }
        // 6. Park-mates, for a park or a kingdom share.
        $scopePark = (int) ($row['scope_park_id'] ?? 0);
        if (($visibility === 'park' || $visibility === 'kingdom') && $scopePark > 0
            && $scopePark === (int) ($viewer['park_id'] ?? 0)) {
            return true;
        }
        // 7. Officers of the scope.
        return self::officerOfScope($row, $viewer);
    }

    /** Is the viewer an officer of the park or kingdom this row is shared with? */
    public static function officerOfScope(array $row, array $viewer): bool
    {
        $visibility   = (string) ($row['visibility'] ?? 'private');
        $scopePark    = (int) ($row['scope_park_id'] ?? 0);
        $scopeKingdom = (int) ($row['scope_kingdom_id'] ?? 0);
        $parks        = array_map('intval', $viewer['officer_park_ids'] ?? []);
        $kingdoms     = array_map('intval', $viewer['officer_kingdom_ids'] ?? []);
        if ($visibility === 'park') {
            return ($scopePark > 0 && in_array($scopePark, $parks, true))
                || ($scopeKingdom > 0 && in_array($scopeKingdom, $kingdoms, true));
        }
        if ($visibility === 'kingdom') {
            return $scopeKingdom > 0 && in_array($scopeKingdom, $kingdoms, true);
        }
        return false;
    }

    /** Manages the row (owner, or officer of the owning org), active, not read-only. */
    public static function canEdit(array $row, array $viewer): bool
    {
        return self::isOwnerOf($row, $viewer)
            && ($row['status'] ?? 'active') === 'active'
            && empty($viewer['read_only']);
    }

    // -----------------------------------------------------------------------
    // Viewer
    // -----------------------------------------------------------------------

    /** Site-wide ORK admin: an authorization row with no scope attached. */
    public function isOrkAdmin(int $uid): bool
    {
        if ($uid <= 0) {
            return false;
        }
        return (bool) Ork3::$Lib->authorization->HasAuthority($uid, AUTH_ADMIN, 0, AUTH_ADMIN);
    }

    /**
     * Everything the visibility rules need to know about the signed-in user (README 5.7).
     * Computed once per instance and cached by uid and slug.
     */
    public function viewer(int $uid, ?string $slug = null): array
    {
        $slug = ($slug === null || $slug === '') ? null : $slug;
        $ck   = $uid . '|' . ($slug ?? '');
        if (isset($this->viewerCache[$ck])) {
            return $this->viewerCache[$ck];
        }
        $v = self::emptyViewer();
        $v['via_slug'] = $slug;
        if ($uid > 0) {
            $row = $this->fetchRow(
                'SELECT m.park_id, m.kingdom_id, m.suspended, m.penalty_box, k.parent_kingdom_id
                 FROM ' . DB_PREFIX . 'mundane m
                 LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = m.kingdom_id
                 WHERE m.mundane_id = ' . (int) $uid
            );
            if ($row !== null) {
                $v['uid']               = $uid;
                $v['park_id']           = (int) $row['park_id'];
                $v['kingdom_id']        = (int) $row['kingdom_id'];
                $v['parent_kingdom_id'] = (int) ($row['parent_kingdom_id'] ?? 0);
                $v['read_only']         = (int) $row['suspended'] === 1 || (int) $row['penalty_box'] === 1;
                $v['kingdom_match_ids'] = $this->kingdomMatchIds($v['kingdom_id'], $v['parent_kingdom_id']);
                $v['is_admin']          = $this->isOrkAdmin($uid);
                [$v['officer_park_ids'], $v['officer_kingdom_ids'], $v['officer_via_parent_kingdom_ids']] = $this->officerScopes($uid);
                $v['manage_park_ids']   = $this->managedParkIds($v['officer_park_ids'], $v['officer_kingdom_ids']);
            }
        }
        return $this->viewerCache[$ck] = $v;
    }

    /**
     * The parks a viewer manages: the ones they hold plus every park (any status, as BattleGameField::officerParkIds: an
     * officer keeps managing what a retired park already owns) whose kingdom they hold. Ints > 0, unique, ascending.
     */
    private function managedParkIds(array $parkIds, array $kingdomIds): array
    {
        $ids = [];
        foreach ($parkIds as $p) {
            if ((int) $p > 0) {
                $ids[(int) $p] = true;
            }
        }
        $kingdoms = array_values(array_filter(array_map('intval', $kingdomIds), static fn ($k) => $k > 0));
        if ($kingdoms) {
            foreach ($this->fetchAll('SELECT park_id FROM ' . DB_PREFIX . 'park WHERE kingdom_id IN (' . implode(',', $kingdoms) . ')') as $r) {
                if ((int) $r['park_id'] > 0) {
                    $ids[(int) $r['park_id']] = true;
                }
            }
        }
        $out = array_keys($ids);
        sort($out);
        return $out;
    }

    /** The kingdom, its parent, and every kingdom that names it as parent. */
    private function kingdomMatchIds(int $kingdomId, int $parentId): array
    {
        if ($kingdomId <= 0) {
            return [];
        }
        $ids = [$kingdomId => true];
        if ($parentId > 0) {
            $ids[$parentId] = true;
        }
        foreach ($this->fetchAll('SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE parent_kingdom_id = ' . (int) $kingdomId) as $r) {
            if ((int) $r['kingdom_id'] > 0) {
                $ids[(int) $r['kingdom_id']] = true;
            }
        }
        return array_keys($ids);
    }

    /**
     * [park ids held directly with create authority, kingdom ids held plus their principalities,
     * kingdom ids reached only through an ancestor the viewer holds (the principalities)].
     * Grant rows only nominate candidates; HasAuthority decides (as Survey::manageableScopes does).
     */
    private function officerScopes(int $uid): array
    {
        $rows = $this->fetchAll(
            'SELECT park_id, kingdom_id FROM ' . DB_PREFIX . 'authorization
             WHERE mundane_id = ' . (int) $uid . ' AND role IN (\'create\', \'admin\')'
        );
        $parkIds    = [];
        $kingdomIds = [];
        foreach ($rows as $r) {
            if ((int) $r['park_id'] > 0) {
                $parkIds[(int) $r['park_id']] = true;
            } elseif ((int) $r['kingdom_id'] > 0) {
                $kingdomIds[(int) $r['kingdom_id']] = true;
            }
        }
        $frontier = array_keys($kingdomIds);
        $viaParent = [];
        for ($depth = 0; $frontier && $depth < 5; $depth++) {
            $next = [];
            foreach ($this->fetchAll('SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdom
                                      WHERE parent_kingdom_id IN (' . implode(',', array_map('intval', $frontier)) . ')') as $c) {
                $cid = (int) $c['kingdom_id'];
                $viaParent[$cid] = true;
                if (!isset($kingdomIds[$cid])) {
                    $kingdomIds[$cid] = true;
                    $next[] = $cid;
                }
            }
            $frontier = $next;
        }
        $parks = [];
        foreach (array_keys($parkIds) as $pid) {
            if (Ork3::$Lib->authorization->HasAuthority($uid, AUTH_PARK, $pid, AUTH_CREATE)) {
                $parks[] = $pid;
            }
        }
        $kingdoms = [];
        foreach (array_keys($kingdomIds) as $kid) {
            if (Ork3::$Lib->authorization->HasAuthority($uid, AUTH_KINGDOM, $kid, AUTH_CREATE)) {
                $kingdoms[] = $kid;
            }
        }
        // Only ids the viewer really has authority over count as "through a parent".
        $via = array_values(array_filter(array_keys($viaParent), static fn ($k) => in_array($k, $kingdoms, true)));
        return [$parks, $kingdoms, $via];
    }

    // -----------------------------------------------------------------------
    // Markdown (README 5.8)
    // -----------------------------------------------------------------------

    /**
     * Render Markdown to safe HTML. Safe mode (no raw HTML), no images (each becomes its
     * escaped alt text), only http, https and mailto links, every link rel="noopener nofollow noreferrer ugc".
     * Anything else that looks like a link is shown as text. PURE (no DB).
     */
    public function renderMarkdown(?string $md): string
    {
        $md = trim((string) $md);
        if ($md === '') {
            return '';
        }
        require_once DIR_SYSTEM . 'lib/Parsedown.php';
        $pd = new class () extends Parsedown {
            protected $safeLinksWhitelist = ['http://', 'https://', 'mailto:'];

            private function allowed(string $href): bool
            {
                $h = strtolower(ltrim($href));
                return strpos($h, 'http://') === 0 || strpos($h, 'https://') === 0 || strpos($h, 'mailto:') === 0;
            }

            /** Keep a safe link (adding rel); turn any other into plain text. */
            private function guard($inline)
            {
                if (!is_array($inline) || !isset($inline['element'])) {
                    return $inline;
                }
                $href = (string) ($inline['element']['attributes']['href'] ?? '');
                if ($this->allowed($href)) {
                    $inline['element']['attributes']['rel'] = 'noopener nofollow noreferrer ugc';
                    unset($inline['element']['attributes']['title']);
                    return $inline;
                }
                if (isset($inline['element']['handler'])) {
                    // [label](bad:url): keep the label, drop the anchor.
                    $inline['element']['name'] = 'span';
                    $inline['element']['attributes'] = [];
                    return $inline;
                }
                $inline['element'] = ['text' => (string) ($inline['element']['text'] ?? $href)];
                return $inline;
            }

            protected function inlineImage($Excerpt)
            {
                if (!isset($Excerpt['text'][1]) || $Excerpt['text'][1] !== '[') {
                    return null;
                }
                $Excerpt['text'] = substr($Excerpt['text'], 1);
                // Parsedown's own link parser, not the guarded override: an image is never kept, so
                // the guard must not rewrite its anchor first (that raised an undefined-key warning).
                $Link = parent::inlineLink($Excerpt);
                if (!is_array($Link)) {
                    return null;
                }
                return [
                    'extent'  => $Link['extent'] + 1,
                    'element' => ['text' => (string) ($Link['element']['handler']['argument'] ?? '')],
                ];
            }

            protected function inlineLink($Excerpt)
            {
                return $this->guard(parent::inlineLink($Excerpt));
            }

            protected function inlineUrl($Excerpt)
            {
                return $this->guard(parent::inlineUrl($Excerpt));
            }

            protected function inlineUrlTag($Excerpt)
            {
                return $this->guard(parent::inlineUrlTag($Excerpt));
            }

            protected function inlineEmailTag($Excerpt)
            {
                return $this->guard(parent::inlineEmailTag($Excerpt));
            }
        };
        $pd->setSafeMode(true);
        $pd->setBreaksEnabled(true);

        return (string) $pd->text($md);
    }

    // -----------------------------------------------------------------------
    // The SQL twin of canView (phase 2, README 5.7)
    // -----------------------------------------------------------------------

    /**
     * The visibility rule as one SQL boolean, rule for rule the same as canViewRow(). Empty IN lists are
     * omitted (an empty list is a syntax error). $ownerSql replaces the owner test (phase 5 passes its own);
     * $includeInactive adds rule 1's admin branch. Library lists pass false: a deleted or removed row
     * never appears there, even for its owner.
     */
    public function visibleWhere(array $viewer, string $alias = 'g', bool $includeInactive = false, ?string $ownerSql = null): string
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,15}$/', $alias)) {
            throw new InvalidArgumentException('Bad table alias.');
        }
        $a   = $alias;
        $uid = (int) ($viewer['uid'] ?? 0);
        $ids = static function ($list): string {
            $out = [];
            foreach ((array) $list as $v) {
                if ((int) $v > 0) {
                    $out[(int) $v] = (int) $v;
                }
            }
            return implode(',', $out);
        };
        $or = [];
        if ($uid > 0) {
            $or[] = $ownerSql ?? $this->ownerSql($viewer, $a);
        }
        $via = $viewer['via_slug'] ?? null;
        if (is_string($via) && preg_match('/^[a-z0-9]{16}$/', $via)) {
            $or[] = $a . '.share_slug = \'' . $this->esc($via) . '\'';
        }
        $or[] = $a . '.visibility = \'public\'';
        if ($uid > 0) {
            if (($list = $ids($viewer['kingdom_match_ids'] ?? [])) !== '') {
                $or[] = '(' . $a . '.visibility = \'kingdom\' AND ' . $a . '.scope_kingdom_id IN (' . $list . '))';
            }
            $park = (int) ($viewer['park_id'] ?? 0);
            if ($park > 0) {
                $or[] = '(' . $a . '.visibility IN (\'park\', \'kingdom\') AND ' . $a . '.scope_park_id > 0 AND ' . $a . '.scope_park_id = ' . $park . ')';
            }
            $parks    = $ids($viewer['officer_park_ids'] ?? []);
            $kingdoms = $ids($viewer['officer_kingdom_ids'] ?? []);
            $parkOfficer = [];
            if ($parks !== '') {
                $parkOfficer[] = $a . '.scope_park_id IN (' . $parks . ')';
            }
            if ($kingdoms !== '') {
                $parkOfficer[] = $a . '.scope_kingdom_id IN (' . $kingdoms . ')';
                $or[] = '(' . $a . '.visibility = \'kingdom\' AND ' . $a . '.scope_kingdom_id IN (' . $kingdoms . '))';
            }
            if ($parkOfficer) {
                $or[] = '(' . $a . '.visibility = \'park\' AND (' . implode(' OR ', $parkOfficer) . '))';
            }
        }
        $sql = '(' . $a . '.status = \'active\' AND (' . implode(' OR ', $or) . '))';
        if ($includeInactive && !empty($viewer['is_admin'])) {
            $sql = '(' . $sql . ' OR ' . $a . '.status <> \'active\')';
        }
        return $sql;
    }

    /** The alias rule every SQL builder here shares. */
    private function checkAlias(string $alias): void
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,15}$/', $alias)) {
            throw new InvalidArgumentException('Bad table alias.');
        }
    }

    /**
     * The player-owner test as SQL, with the legacy rule (D90: a player row whose owner_id is 0 is its author's).
     * '0 = 1' when $uid <= 0.
     */
    public function personalOwnerSql(int $uid, string $alias = 'g'): string
    {
        $this->checkAlias($alias);
        if ($uid <= 0) {
            return '0 = 1';
        }
        $a = $alias;
        return '(' . $a . '.owner_type = \'player\' AND (' . $a . '.owner_id = ' . $uid . ' OR (' . $a . '.owner_id = 0 AND ' . $a . '.owner_mundane_id = ' . $uid . ')))';   // legacy owner
    }

    /** The org part of manages() as SQL, or null when the viewer manages no park and no kingdom. */
    public function orgOwnerSql(array $viewer, string $alias = 'g'): ?string
    {
        $this->checkAlias($alias);
        if ((int) ($viewer['uid'] ?? 0) <= 0) {
            return null;
        }
        $ids = static function (array ...$lists): string {
            $out = [];
            foreach ($lists as $list) {
                foreach ($list as $v) {
                    if ((int) $v > 0) {
                        $out[(int) $v] = (int) $v;
                    }
                }
            }
            return implode(',', $out);
        };
        $parks    = $ids((array) ($viewer['officer_park_ids'] ?? []), (array) ($viewer['manage_park_ids'] ?? []));
        $kingdoms = $ids((array) ($viewer['officer_kingdom_ids'] ?? []));
        $or = [];
        if ($parks !== '') {
            $or[] = '(' . $alias . '.owner_type = \'park\' AND ' . $alias . '.owner_id IN (' . $parks . '))';
        }
        if ($kingdoms !== '') {
            $or[] = '(' . $alias . '.owner_type = \'kingdom\' AND ' . $alias . '.owner_id IN (' . $kingdoms . '))';
        }
        return $or ? '(' . implode(' OR ', $or) . ')' : null;
    }

    /** manages() as SQL: personal OR org. '0 = 1' when signed out. */
    public function ownerSql(array $viewer, string $alias = 'g'): string
    {
        $this->checkAlias($alias);
        $uid = (int) ($viewer['uid'] ?? 0);
        if ($uid <= 0) {
            return '0 = 1';
        }
        $org = $this->orgOwnerSql($viewer, $alias);
        return $org === null ? $this->personalOwnerSql($uid, $alias) : '(' . $this->personalOwnerSql($uid, $alias) . ' OR ' . $org . ')';
    }

    // -----------------------------------------------------------------------
    // Sharing and searching: pure helpers (phase 2, README 6)
    // -----------------------------------------------------------------------

    /** Words InnoDB's default stopword list (plus a few site words) would make a `+word*` term match nothing. */
    private const FT_STOPWORDS = ['a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i', 'in', 'is', 'it',
        'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'und', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'www'];

    /** Switches the filter form offers (all boolean). */
    private const FILTER_SWITCHES = ['no_archery', 'nothing_thrown', 'no_siege', 'no_casters', 'wants_archery', 'nothing_staked', 'youth', 'newcomer', 'include_unset', 'hide_modifiers'];

    /** Scenario and quest modes name a game's shape, not its equipment, so the magic filters read the game's own magic switch for them. */
    private const QUEST_MODES = ['scenario', 'team_quest', 'adventure_quest'];

    /** Single-choice filters: filter key => catalogue constant of its keys. */
    private const FILTER_ENUMS = [
        'team_structure' => 'TEAM_STRUCTURES', 'lives_mode' => 'LIVES_MODES', 'win_metric' => 'WIN_METRICS',
        'battle_category' => 'BATTLE_CATEGORIES', 'setup_effort' => 'SETUP_EFFORT',
    ];

    /**
     * What a game needs before a share link can be made: less than shareProblems(), because the person
     * handing out the link picks who reads it. Same row shape.
     */
    public static function linkProblems(array $doc): array
    {
        $core = is_array($doc['core'] ?? null) ? $doc['core'] : [];
        $out = [];
        foreach ([
            'title' => 'Add a title.', 'summary' => 'Add the objective in one line.', 'rules_md' => 'Write the rules text.',
        ] as $field => $message) {
            if (trim((string) ($core[$field] ?? '')) === '') {
                $out[] = ['field' => 'core.' . $field, 'message' => $message];
            }
        }
        return $out;
    }

    /**
     * What a game needs before it can leave "private" (README 6). $doc is a get() payload or a stored
     * document (core plus lists). Returns [['field' => 'core.summary', 'message' => '...'], ...].
     */
    public static function shareProblems(array $doc): array
    {
        $core = is_array($doc['core'] ?? null) ? $doc['core'] : [];
        $unset = static fn ($v): bool => $v === null || $v === '' || $v === BattleGameCatalog::UNSET;
        $out = [];
        $add = static function (string $field, string $message) use (&$out): void {
            $out[] = ['field' => $field, 'message' => $message];
        };
        if (trim((string) ($core['title'] ?? '')) === '') {
            $add('core.title', 'Add a title.');
        }
        if (trim((string) ($core['summary'] ?? '')) === '') {
            $add('core.summary', 'Add the objective in one line.');
        }
        if (empty($doc['modes']) || !is_array($doc['modes'])) {
            $add('modes', 'Pick at least one mode.');
        }
        // A modifier ("Blood and Steel", "one-handed only") changes a base game; it has no teams, lives or objective of its own.
        if (($core['is_modifier'] ?? 0) === 1 || ($core['is_modifier'] ?? 0) === '1' || ($core['is_modifier'] ?? 0) === true) {
            return $out;
        }
        if (!isset($core['players_min']) || $core['players_min'] === '') {
            $add('core.players_min', 'Say the minimum number of players.');
        }
        if ($unset($core['team_structure'] ?? null)) {
            $add('core.team_structure', 'Say how the teams work.');
        }
        if ($unset($core['lives_mode'] ?? null)) {
            $add('core.lives_mode', 'Say how many lives players have.');
        }
        if ($unset($core['respawn_trigger'] ?? null)) {
            $add('core.respawn_trigger', "Say how players come back (or that they don't).");
        }
        // The numbers a reeve asks first: how many lives, how long the count is.
        $has = static fn ($v): bool => $v !== null && $v !== '' && (int) $v > 0;
        $lives = (string) ($core['lives_mode'] ?? '');
        if ($lives === 'fixed_per_player' && !$has($core['lives_count'] ?? null)) {
            $add('core.lives_count', 'Say how many lives.');
        }
        if ($lives === 'team_pool' && !$has($core['lives_count'] ?? null) && trim((string) ($core['lives_formula'] ?? '')) === '') {
            $add('core.lives_count', 'Say how big the pool is.');
        }
        $trigger = (string) ($core['respawn_trigger'] ?? '');
        if (in_array($trigger, ['count', 'count_by_hit_severity', 'timed_wave'], true) && ($core['respawn_seconds'] ?? null) === null) {
            $add('core.respawn_seconds', 'Say how long the count is.');
        }
        if ($trigger === 'group_size' && !$has($core['respawn_group'] ?? null)) {
            $add('core.respawn_group', 'Say how many dead gather.');
        }
        if (empty($doc['objectives']) || !is_array($doc['objectives'])) {
            $add('objectives', 'Add at least one objective.');
        }
        return $out;
    }

    /** A list from the request: an array or a comma-separated string, as trimmed strings (no cleaning beyond that). */
    private static function rawList($raw): array
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $v) {
            if (is_string($v) || is_int($v)) {
                $t = trim((string) $v);
                if ($t !== '') {
                    $out[] = $t;
                }
            }
        }
        return $out;
    }

    /** Tag list from the request: "a, b" or an array; each normalised, unique, at most the tag cap. */
    public static function normalizeTags($raw): array
    {
        $out = [];
        foreach (self::rawList($raw) as $t) {
            $n = BattleGameCatalog::normalizeTag($t);
            if ($n !== null && !in_array($n, $out, true)) {
                $out[] = $n;
            }
        }
        return array_slice($out, 0, (int) BattleGameCatalog::SET_LISTS['tags']['max']);
    }

    /** A list of catalogue keys: unknown keys dropped, unique, at most 20. */
    private static function keyList($raw, array $allowed): array
    {
        $out = [];
        foreach (self::rawList($raw) as $k) {
            if (isset($allowed[$k]) && !in_array($k, $out, true)) {
                $out[] = $k;
            }
        }
        return array_slice($out, 0, 20);
    }

    private static function intIn($v, int $min, int $max): ?int
    {
        if (!is_string($v) && !is_int($v)) {
            return null;
        }
        $s = trim((string) $v);
        if (!preg_match('/^-?\d{1,9}$/', $s)) {
            return null;
        }
        $n = (int) $s;
        return ($n >= $min && $n <= $max) ? $n : null;
    }

    /** An integer string clamped into min..max (a huge value becomes max), or null when it is not a positive number. */
    private static function clampedInt($v, int $min, int $max): ?int
    {
        if ((!is_string($v) && !is_int($v)) || !preg_match('/^\s*\d+\s*$/', (string) $v)) {
            return null;
        }
        $n = ltrim(trim((string) $v), '0');
        if ($n === '' || strlen($n) > 12) {
            return $n === '' ? null : $max;
        }
        return max($min, min($max, (int) $n));
    }

    /**
     * Whitelisted, typed library filters (README D15). Unknown keys are dropped and bad values become
     * their default. Idempotent: normalising a clean array returns it unchanged.
     */
    public static function normalizeFilters(array $raw): array
    {
        $L = BattleGameCatalog::LIMITS;
        $f = [];

        $q = is_string($raw['q'] ?? null) ? mb_scrub($raw['q']) : '';
        $q = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $q));
        $f['q'] = trim(mb_substr($q, 0, (int) $L['q_chars']));

        $scope = (string) ($raw['scope'] ?? 'all');
        $f['scope'] = in_array($scope, ['all', 'mine', 'ours', 'saved', 'park', 'kingdom', 'public', 'removed', 'held'], true) ? $scope : 'all';
        // owner=park:12 or owner=kingdom:3 (phase 11): only the games that park or kingdom keeps. Not a "My constraints" switch (D41).
        $f['owner_type'] = null;
        $f['owner_id']   = 0;
        if (is_string($raw['owner'] ?? null) && preg_match('/^(park|kingdom):([1-9][0-9]{0,9})$/', $raw['owner'], $om)) {
            $f['owner_type'] = $om[1];
            $f['owner_id']   = (int) $om[2];
        }
        $f['scope_park_id']    = (int) (self::intIn($raw['scope_park_id'] ?? null, 1, PHP_INT_MAX >> 32) ?? 0);
        $f['scope_kingdom_id'] = (int) (self::intIn($raw['scope_kingdom_id'] ?? null, 1, PHP_INT_MAX >> 32) ?? 0);

        $f['purpose'] = self::keyList($raw['purpose'] ?? [], BattleGameCatalog::PURPOSES);
        $f['tag']     = self::normalizeTags($raw['tag'] ?? []);
        $f['players'] = self::intIn($raw['players'] ?? null, 1, (int) $L['players_max']);

        foreach (self::FILTER_ENUMS as $key => $const) {
            $v = $raw[$key] ?? null;
            $f[$key] = (is_string($v) && isset(constant('BattleGameCatalog::' . $const)[$v])) ? $v : null;
        }

        $hl = $raw['has_layout'] ?? false;
        $f['has_layout'] = $hl === true || $hl === 1 || $hl === '1' || $hl === 'on' || $hl === 'true';
        $f['site_rule']  = self::keyList($raw['site_rule'] ?? [], BattleGameCatalog::SITE_RULES);
        $f['mode']       = self::keyList($raw['mode'] ?? [], BattleGameCatalog::MODES);
        $f['mode_group'] = self::keyList($raw['mode_group'] ?? [], BattleGameCatalog::MODE_GROUPS);
        foreach (self::FILTER_SWITCHES as $name) {
            $v = $raw[$name] ?? false;
            $f[$name] = $v === true || $v === 1 || $v === '1' || $v === 'on' || $v === 'true';
        }

        $f['complexity_max'] = self::intIn($raw['complexity_max'] ?? null, 1, 5);
        $f['intensity_max']  = self::intIn($raw['intensity_max'] ?? null, 1, 5);
        $f['reeves']         = self::intIn($raw['reeves'] ?? null, 0, 50);

        $credit = is_string($raw['credit'] ?? null) ? trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', mb_scrub($raw['credit']))) : '';
        $f['credit']    = trim(mb_substr($credit, 0, 80));
        $f['credit_id'] = self::intIn($raw['credit_id'] ?? null, 1, PHP_INT_MAX >> 32);

        $f['objective'] = self::keyList($raw['objective'] ?? [], BattleGameCatalog::OBJECTIVE_TYPES);
        $f['class_id']  = self::intIn($raw['class_id'] ?? null, 1, PHP_INT_MAX >> 32);
        $rule = $raw['class_rule'] ?? null;
        $f['class_rule']  = (is_string($rule) && isset(BattleGameCatalog::RESTRICTION_RULES[$rule])) ? $rule : null;
        $f['max_minutes'] = self::intIn($raw['max_minutes'] ?? null, 1, (int) $L['minutes_max']);

        $auto = $f['players'] !== null ? 'fit' : 'recent';
        $sort = (string) ($raw['sort'] ?? '');
        if (!in_array($sort, ['recent', 'title', 'fit', 'copies', 'saves'], true) || ($sort === 'fit' && $f['players'] === null)) {
            $sort = $auto;
        }
        $f['sort'] = $sort;
        $f['page']     = self::clampedInt($raw['page'] ?? null, 1, 100000) ?? 1;
        $f['per_page'] = self::clampedInt($raw['per_page'] ?? null, 1, (int) $L['page_size_max']) ?? (int) $L['page_size'];
        return $f;
    }

    /**
     * A FULLTEXT boolean-mode string from free text, or null when nothing searchable remains (the caller
     * then falls back to a title prefix LIKE). Every term is `+word*`; words shorter than 3 letters and
     * InnoDB stopwords are dropped because they make a required term match nothing (README D13).
     */
    public static function fulltextQuery(string $q): ?string
    {
        $s = mb_strtolower(mb_scrub($q));
        $s = (string) preg_replace("/[^\\p{L}\\p{N}\\s'\\-]/u", ' ', $s); // operators first ...
        $s = str_replace('-', ' ', $s);                                   // ... hyphens second
        $words = [];
        foreach (preg_split('/\s+/u', trim($s)) ?: [] as $w) {
            $w = trim($w, "'");
            if (mb_strlen($w) < 3 || in_array($w, self::FT_STOPWORDS, true)) {
                continue;
            }
            $words[] = '+' . $w . '*';
            if (count($words) >= 8) {
                break;
            }
        }
        return $words ? implode(' ', $words) : null;
    }

    /**
     * Profanity in the shared short text of a document (README 6). Returns [errorKey => message].
     * Markdown and most notes are never scanned (team and role notes are).
     */
    public static function profanityErrors(array $doc): array
    {
        $pf  = new ProfanityFilter();
        $err = [];
        $bad = static fn ($v): bool => is_string($v) && $v !== '' && $pf->firstMatch($v) !== null;
        $core = is_array($doc['core'] ?? null) ? $doc['core'] : [];
        foreach (['title', 'aliases', 'summary', 'origin_text', 'tie_breaker', 'out_term', 'alive_call'] as $f) {
            if ($bad($core[$f] ?? null)) {
                $err['core.' . $f] = ProfanityFilter::ERROR_MESSAGE;
            }
        }
        foreach (array_values(is_array($doc['tags'] ?? null) ? $doc['tags'] : []) as $i => $t) {
            if ($bad($t)) {
                $err['tags.' . $i] = ProfanityFilter::ERROR_MESSAGE;
            }
        }
        $fields = [
            'teams' => ['name', 'note'], 'roles' => ['name', 'note'], 'objects' => ['name'], 'zones' => ['name', 'effect'],
            'objectives' => ['label'], 'props' => ['label'], 'variants' => ['title'], 'restrictions' => ['subject'],
            'credits' => ['person_name', 'person_title', 'group_text'],
        ];
        foreach ($fields as $list => $names) {
            foreach (array_values(is_array($doc[$list] ?? null) ? $doc[$list] : []) as $i => $row) {
                foreach ($names as $n) {
                    if (is_array($row) && $bad($row[$n] ?? null)) {
                        $err[$list . '.' . $i . '.' . $n] = ProfanityFilter::ERROR_MESSAGE;
                    }
                }
            }
        }
        // Objective text parameters (vip_role, carrier_rule, capture_by, ...) reach the card, the summary and the read-aloud pitch.
        foreach (array_values(is_array($doc['objectives'] ?? null) ? $doc['objectives'] : []) as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            $def    = BattleGameCatalog::OBJECTIVE_TYPES[(string) ($row['type'] ?? '')]['params'] ?? [];
            $params = $row['params'] ?? [];
            if (is_object($params)) {
                $params = (array) $params;
            }
            foreach (is_array($params) ? $params : [] as $k => $v) {
                if (($def[$k]['type'] ?? '') === 'text' && $bad($v)) {
                    $err['objectives.' . $i . '.params.' . $k] = ProfanityFilter::ERROR_MESSAGE;
                }
            }
        }
        return $err;
    }

    // -----------------------------------------------------------------------
    // Reads
    // -----------------------------------------------------------------------

    /** @var bool|null does ork_battlegame_objective have the stage column yet (migration 2026-12-20-battle-game-objective-stage.sql)? */
    private static ?bool $stageColumn = null;

    /** Does ork_battlegame_credit have confirmed_at yet (2026-12-22-battle-game-credit-confirm.sql)? Null until first asked. */
    private static ?bool $creditConfirmColumn = null;

    /** Credit consent (review gatekeeper-18) needs the confirmed_at column; until the migration runs every credit reads as confirmed. */
    private function creditConfirmColumn(): bool
    {
        if (self::$creditConfirmColumn === null) {
            self::$creditConfirmColumn = $this->fetchRow('SHOW COLUMNS FROM ' . DB_PREFIX . 'battlegame_credit LIKE \'confirmed_at\'') !== null;
        }
        return self::$creditConfirmColumn;
    }

    /**
     * The writable fields of a child list. Until the objective stage migration has run, `stage` is left out of the objective
     * writes and copy, so code that deploys first keeps saving games (the stage is then not stored).
     */
    private function childFields(string $list): array
    {
        $fields = BattleGameCatalog::CHILD_LISTS[$list]['fields'];
        if ($list === 'objectives' && isset($fields['stage'])) {
            if (self::$stageColumn === null) {
                $r = $this->fetchRow('SHOW COLUMNS FROM ' . DB_PREFIX . 'battlegame_objective LIKE \'stage\'');
                self::$stageColumn = $r !== null;
            }
            if (!self::$stageColumn) {
                unset($fields['stage']);
            }
        }
        return $fields;
    }

    /** The child lists in the order they are written: teams first so new team ids exist for references. */
    private const WRITE_ORDER = ['teams', 'roles', 'objectives', 'restrictions', 'props', 'variants', 'credits', 'objects', 'zones', 'staff'];

    /** The Markdown core fields, and the key each takes in the get() html map. */
    private const MD_HTML_KEYS = [
        'flavor_md' => 'flavor', 'description_md' => 'description', 'setup_md' => 'setup', 'rules_md' => 'rules',
        'win_md' => 'win', 'reeve_md' => 'reeve', 'safety_md' => 'safety', 'balance_md' => 'balance',
    ];

    /** NOT NULL columns whose clean value may be null: stored as ''. */
    private const NULL_AS_EMPTY = ['teams.color', 'variants.description_md'];

    /** A player's persona name, or ''. */
    public function persona(int $uid): string
    {
        return $this->personas([$uid])[$uid] ?? '';
    }

    /**
     * Where this user may create, copy or move a game: themselves, each park they officer (directly or through a kingdom)
     * and each kingdom they officer. The same list as fields (BattleGameField::ownersFor); only 'Me' when org games are
     * switched off. [{type, id, label}]
     */
    public function ownersFor(int $uid): array
    {
        $all = (new BattleGameField())->ownersFor($uid);
        if (self::orgGamesEnabled()) {
            return $all;
        }
        return array_values(array_filter($all, static fn ($o) => $o['type'] === 'player'));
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

    /** The owner's name: a persona, a park name or a kingdom name ('' when it is gone). */
    public function ownerLabel(array $row): string
    {
        [$type, $id] = self::ownerRef($row);
        switch ($type) {
            case 'park':
                return (string) ($this->parkName($id) ?? '');
            case 'kingdom':
                return (string) ($this->kingdomName($id) ?? '');
            case 'player':
                if ($id <= 0) {
                    // A starter game from the admin import (importStandard) has no owner: it is the Amtgard standard game.
                    return ($row['origin_kind'] ?? '') === 'amtgard_standard' ? 'Amtgard standard' : '';
                }
                return $this->persona($id);
        }
        return '';
    }

    /** {type, id, label, persona} of a row's owner (persona is the label, kept for old consumers). */
    public function ownerPayload(array $row): array
    {
        [$type, $id] = self::ownerRef($row);
        $label = $this->ownerLabel($row);
        return ['type' => $type, 'id' => $id, 'label' => $label, 'persona' => $label];
    }

    /** Park and kingdom names for many ids, one query each: [parks => [id => name], kingdoms => [id => name]]. */
    private function orgNames(array $rows): array
    {
        $ids = ['park' => [], 'kingdom' => []];
        foreach ($rows as $r) {
            [$type, $id] = self::ownerRef($r);
            if (isset($ids[$type]) && $id > 0) {
                $ids[$type][$id] = $id;
            }
        }
        $out = ['park' => [], 'kingdom' => []];
        if ($ids['park']) {
            foreach ($this->fetchAll('SELECT park_id, name FROM ' . DB_PREFIX . 'park WHERE park_id IN (' . implode(',', $ids['park']) . ')') as $r) {
                $out['park'][(int) $r['park_id']] = (string) $r['name'];
            }
        }
        if ($ids['kingdom']) {
            foreach ($this->fetchAll('SELECT kingdom_id, name FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id IN (' . implode(',', $ids['kingdom']) . ')') as $r) {
                $out['kingdom'][(int) $r['kingdom_id']] = (string) $r['name'];
            }
        }
        return $out;
    }

    /** The raw ork_battlegame row, or null. No visibility check. */
    public function getRow(int $gameId): ?array
    {
        if ($gameId <= 0) {
            return null;
        }
        return $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . (int) $gameId);
    }

    /** Active ork_class rows for the restriction form and reference checks. */
    public function activeClasses(): array
    {
        $out = [];
        foreach ($this->fetchAll('SELECT class_id, name FROM ' . DB_PREFIX . 'class WHERE active = 1 ORDER BY name') as $r) {
            $out[] = ['id' => (int) $r['class_id'], 'name' => (string) $r['name']];
        }
        return $out;
    }

    private function notFound(): array
    {
        return $this->fail('Battle game not found.');
    }

    /** Cast one DB value to the PHP type its spec calls for. */
    private function castValue(array $spec, $v)
    {
        switch ($spec[0]) {
            case 'int':
            case 'class':
            case 'player':
            case 'park':
            case 'kingdom':
            case 'ref':
                return $v === null ? null : (int) $v;
            case 'flag':
                return (int) $v;
            case 'bool':
                return $v === null ? null : (int) $v;
            case 'md':
                return $v === null ? null : (string) $v;
            case 'enum':
                return $v === null ? null : (string) $v;
            default:
                return (string) $v;
        }
    }

    private function typedCore(array $row): array
    {
        $out = [];
        foreach (BattleGameCatalog::CORE_FIELDS as $name => $spec) {
            $out[$name] = $this->castValue($spec, $row[$name] ?? null);
        }
        return $out;
    }

    /** Every child list and set list of a game, sorted, typed, objectives' params decoded. */
    private function loadChildren(int $gameId): array
    {
        $out = [];
        $g   = (int) $gameId;
        foreach (BattleGameCatalog::CHILD_LISTS as $list => $def) {
            $rows = [];
            foreach ($this->fetchAll('SELECT * FROM ' . DB_PREFIX . $def['table'] . ' WHERE battlegame_id = ' . $g . ' ORDER BY sort, ' . $def['id']) as $r) {
                $row = ['id' => (int) $r[$def['id']]];
                foreach ($def['fields'] as $name => $spec) {
                    if ($spec[0] === 'params') {
                        $p = json_decode((string) ($r[$name] ?? '{}'), true);
                        $row[$name] = is_array($p) ? $p : [];
                        continue;
                    }
                    $row[$name] = $this->castValue($spec, $r[$name] ?? null);
                }
                $rows[] = $row;
            }
            $out[$list] = $rows;
        }
        $modes = [];
        foreach ($this->fetchAll('SELECT * FROM ' . DB_PREFIX . 'battlegame_mode WHERE battlegame_id = ' . $g) as $r) {
            $modes[(string) $r['mode']] = [
                'mode' => (string) $r['mode'], 'fit' => (string) $r['fit'], 'rule_note' => (string) $r['rule_note'],
                'respawn_seconds' => $r['respawn_seconds'] === null ? null : (int) $r['respawn_seconds'],
            ];
        }
        $out['modes'] = [];
        foreach (array_keys(BattleGameCatalog::MODES) as $k) {
            if (isset($modes[$k])) {
                $out['modes'][] = $modes[$k];
            }
        }
        $out['purposes'] = [];
        foreach ($this->fetchAll('SELECT purpose FROM ' . DB_PREFIX . 'battlegame_purpose WHERE battlegame_id = ' . $g) as $r) {
            $out['purposes'][] = (string) $r['purpose'];
        }
        $out['tags'] = [];
        foreach ($this->fetchAll('SELECT tag FROM ' . DB_PREFIX . 'battlegame_tag WHERE battlegame_id = ' . $g . ' ORDER BY tag') as $r) {
            $out['tags'][] = (string) $r['tag'];
        }
        return $out;
    }

    /** persona by mundane id, one query. */
    private function personas(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($i) => $i > 0)));
        $out = [];
        if ($ids) {
            foreach ($this->fetchAll('SELECT mundane_id, persona FROM ' . DB_PREFIX . 'mundane WHERE mundane_id IN (' . implode(',', $ids) . ')') as $r) {
                $out[(int) $r['mundane_id']] = (string) $r['persona'];
            }
        }
        return $out;
    }

    /**
     * The officer who unshared a game keeps reading it while the hold stands (it is private now, so
     * canView says no, but they need to judge it and may release it): park, kingdom and parent-kingdom
     * holds, through officer rights only. An ORK admin reads a game held at admin level (D21), and no
     * other private game through this path: their authority alone never makes a private game readable.
     */
    public static function mayReadHeld(array $row, array $viewer): bool
    {
        if ($row['status'] !== 'active' || $row['hold_by'] === null) {
            return false;
        }
        $level = (string) $row['hold_level'];
        // An admin reads a game held at admin level (they placed that hold and must be able to release it).
        if ($level === 'admin') {
            return !empty($viewer['is_admin']) && (int) ($viewer['uid'] ?? 0) > 0;
        }
        if (!in_array($level, ['park', 'kingdom', 'parent'], true)) {
            return false;
        }
        return self::canRelease($row, ['is_admin' => false] + $viewer);
    }

    /** {level, reason, at, by_persona, scope_label} for a held row. */
    public function holdPayload(array $row): array
    {
        $level = (string) $row['hold_level'];
        $label = '';
        if ($level === 'park') {
            $label = (string) ($this->parkName((int) $row['scope_park_id']) ?? '');
        }
        if (($level === 'kingdom' || ($level === 'park' && $label === '')) && (int) $row['scope_kingdom_id'] > 0) {
            $label = (string) ($this->kingdomName((int) $row['scope_kingdom_id']) ?? '');
        }
        if ($level === 'parent' && (int) $row['scope_kingdom_id'] > 0) {
            // The hold was placed by an officer of the kingdom above the game's own (principality) kingdom.
            $up = $this->fetchRow('SELECT parent_kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . (int) $row['scope_kingdom_id']);
            $label = (string) ($this->kingdomName((int) ($up['parent_kingdom_id'] ?? 0)) ?? '');
        }
        return [
            'level'       => $level,
            'reason'      => (string) ($row['hold_reason'] ?? ''),
            'at'          => (string) ($row['hold_at'] ?? ''),
            'by_persona'  => $this->personas([(int) $row['hold_by']])[(int) $row['hold_by']] ?? '',
            'scope_label' => $label,
        ];
    }

    /**
     * The README 5.5 game payload. A row the caller may not view is answered exactly as a
     * missing row. Markdown source is included only for the editor.
     */
    public function get(int $gameId, int $uid, ?string $slug = null): array
    {
        $row = $this->getRow($gameId);
        if ($row === null) {
            return $this->notFound();
        }
        $viewer = $this->viewer($uid, $slug);
        if (!self::canView($row, $viewer) && !$this->mayReadHeld($row, $viewer)) {
            return $this->notFound();
        }
        // An admin reading a removed or deleted game (private ones included) is written down for its owner (review gatekeeper-10).
        $this->recordAdminRead('game', (int) $gameId, $row, $viewer, self::isOwnerOf($row, $viewer));
        $canEdit  = self::canEdit($row, $viewer);
        $core     = $this->typedCore($row);
        $children = $this->loadChildren($gameId);
        // Credit consent (review gatekeeper-18): a credit naming a player shows only once they confirm it, except to the game's
        // keepers and to that player.
        $children['credits'] = self::creditsForViewer($children['credits'], $this->creditConsent($gameId), (int) $viewer['uid'], self::isOwnerOf($row, $viewer));

        $html = [];
        foreach (self::MD_HTML_KEYS as $col => $key) {
            $html[$key] = $this->renderMarkdown($core[$col]);
        }
        $html['variants'] = [];
        foreach ($children['variants'] as $i => $v) {
            $html['variants'][$v['id']] = $this->renderMarkdown($v['description_md']);
            if (!$canEdit) {
                unset($children['variants'][$i]['description_md']);
            }
        }
        if (!$canEdit) {
            foreach (array_keys(self::MD_HTML_KEYS) as $col) {
                unset($core[$col]);
            }
        }
        $authorId = (int) $row['owner_mundane_id'];   // author
        $editorId = $row['updated_by'] === null ? 0 : (int) $row['updated_by'];
        $persona = $this->personas([$authorId, $editorId]);   // author
        $line    = BattleGameCatalog::summaryLine(
            $this->typedCore($row) + ['total_min' => $row['total_min'], 'total_max' => $row['total_max']],
            $children['modes'],
            $children['teams'],
            $children['objectives']
        );
        $active  = $row['status'] === 'active';
        $held    = $row['hold_by'] !== null;
        // Copy and save need a game the caller may really view: a releasing officer reads a held game
        // through mayReadHeld only, and a held game cannot be copied by anyone (review I1).
        $viewable = self::canView($row, $viewer);
        $canCopy  = $viewable && $active && !$held && $viewer['uid'] > 0 && !$viewer['read_only'];
        $isOwner  = self::isOwnerOf($row, $viewer);
        $isPersonal = self::isPersonalOwner($row, $viewer);
        // Saving needs the game to be visible without the link (review M4). An org's officers may save its games (D94).
        $saveable = $canCopy && !$isPersonal && ($slug === null || $slug === '' || self::canView($row, $this->viewer($uid)));
        $credit  = null;
        if ($row['parent_id'] !== null) {
            $parent = $this->getRow((int) $row['parent_id']);
            if ($parent !== null) {
                $parent['persona'] = $this->ownerLabel($parent);
            }
            // Parent hidden from this viewer, deleted outright, or removed: never named.
            $credit = self::creditLine($parent, $parent !== null && self::canView($parent, $viewer));
        }
        $saved = false;
        if ($viewer['uid'] > 0 && !$isPersonal) {
            $saved = $this->fetchRow('SELECT 1 AS x FROM ' . DB_PREFIX . 'battlegame_save WHERE mundane_id = ' . (int) $viewer['uid'] . ' AND battlegame_id = ' . (int) $gameId) !== null;
        }
        $game = [
            'id'           => (int) $row['battlegame_id'],
            'rev'          => (int) $row['rev'],
            'core'         => $core,
        ] + $children + [
            'html'         => $html,
            'summary_line' => $line,
            'totals'       => [
                'min' => $row['total_min'] === null ? null : (int) $row['total_min'],
                'max' => $row['total_max'] === null ? null : (int) $row['total_max'],
            ],
            'owner'        => $this->ownerPayload($row),
            'author'       => ['id' => $authorId, 'persona' => $persona[$authorId] ?? ''],   // author
            'last_edited'  => $editorId > 0 ? ['id' => $editorId, 'persona' => $persona[$editorId] ?? '', 'at' => (string) $row['updated_at']] : null,
            'is_personal_owner' => $isPersonal,
            'can_transfer' => $canEdit && self::orgGamesEnabled() && !$held,
            'visibility'   => (string) $row['visibility'],
            'scope_label'  => $this->scopeLabel($row),
            'via_slug'     => $slug !== null && $slug !== '' && $row['share_slug'] !== null && hash_equals((string) $row['share_slug'], $slug),
            'status'       => (string) $row['status'],
            'created_at'   => (string) $row['created_at'],
            'updated_at'   => (string) $row['updated_at'],
            'can_edit'     => $canEdit,
            'can_copy'     => $canCopy,
            'can_save'     => $saveable,
            'saved'        => $saved,
            'credit'       => $credit,
            'save_count'   => (int) $row['save_count'],
            'copy_count'   => (int) $row['copy_count'],
            'play_count'   => (new BattleGamePlay())->countForGame($gameId),
            'layouts_summary' => $this->layoutsSummary($gameId),
            'site_notes'   => $canEdit ? (new BattleGameLayout())->siteNotesForGame($gameId) : [],
            'can_moderate' => false,
            'can_unshare'  => false,
            'can_release'  => false,
            'can_remove'   => false,
            'can_restore'  => false,
            'hold'         => null,
        ];
        // The hold is shown to the owner and to anyone who may release it, never to anyone else.
        if ($row['hold_by'] !== null && ($canEdit || self::isOwnerOf($row, $viewer) || self::canRelease($row, $viewer))) {
            $game['hold'] = $this->holdPayload($row);
        }
        $game['can_unshare']  = $active && !$held && self::holdLevelFor($row, $viewer) !== null;
        $game['can_release']  = self::canRelease($row, $viewer) && $active;
        $game['can_moderate'] = $game['can_unshare'] || $game['can_release'];
        $game['can_remove']   = !empty($viewer['is_admin']) && $row['status'] === 'active';
        $game['can_restore']  = !empty($viewer['is_admin']) && $row['status'] === 'removed';
        // Officers of the keeper and admins may switch off the link of a game they do not keep (review gatekeeper-07).
        $game['can_link_off'] = $this->linkOffReach($row, $viewer);
        $game['my_credits']   = [];
        foreach ($children['credits'] as $c) {
            if ($c['is_me']) {
                $game['my_credits'][] = ['id' => (int) $c['id'], 'role' => (string) $c['role'], 'pending' => (bool) $c['pending']];
            }
        }
        if ($canEdit) {
            // Only the owner learns the slug (the controller turns it into share_url).
            $game['share_slug'] = $row['share_slug'] === null ? null : (string) $row['share_slug'];
        }
        return $this->ok(['Game' => $game]);
    }

    /** The caller's own active games, newest edit first. */
    public function listMine(int $uid, int $offset = 0, int $limit = 25): array
    {
        if ($uid <= 0) {
            return $this->denied('Sign in to see your battle games.');
        }
        $limit  = max(1, min($limit, BattleGameCatalog::LIMITS['page_size_max']));
        $offset = max(0, $offset);
        $where  = $this->personalOwnerSql($uid, 'g') . ' AND g.status = \'active\'';
        $total  = $this->fetchRow('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'battlegame g WHERE ' . $where);
        $rows   = $this->fetchAll(
            'SELECT g.* FROM ' . DB_PREFIX . 'battlegame g WHERE ' . $where
            . ' ORDER BY g.updated_at DESC, g.battlegame_id DESC LIMIT ' . $offset . ', ' . $limit
        );
        return $this->ok(['Rows' => $this->cards($rows, $uid), 'Total' => (int) ($total['n'] ?? 0)]);
    }

    /**
     * README 5.6 cards for raw ork_battlegame rows. Batch-loads modes, purposes, tags, teams,
     * objectives and owner personas (one query each).
     */
    private function cards(array $rows, int $uid): array
    {
        if (!$rows) {
            return [];
        }
        $ids = array_map(static fn ($r) => (int) $r['battlegame_id'], $rows);
        $in  = implode(',', $ids);
        $modes = $purposes = $tags = $teams = $objectives = [];
        foreach ($this->fetchAll('SELECT battlegame_id, mode, fit FROM ' . DB_PREFIX . 'battlegame_mode WHERE battlegame_id IN (' . $in . ')') as $r) {
            $modes[(int) $r['battlegame_id']][] = ['mode' => (string) $r['mode'], 'fit' => (string) $r['fit']];
        }
        foreach ($this->fetchAll('SELECT battlegame_id, purpose FROM ' . DB_PREFIX . 'battlegame_purpose WHERE battlegame_id IN (' . $in . ')') as $r) {
            $purposes[(int) $r['battlegame_id']][] = (string) $r['purpose'];
        }
        foreach ($this->fetchAll('SELECT battlegame_id, tag FROM ' . DB_PREFIX . 'battlegame_tag WHERE battlegame_id IN (' . $in . ') ORDER BY tag') as $r) {
            $tags[(int) $r['battlegame_id']][] = (string) $r['tag'];
        }
        foreach ($this->fetchAll('SELECT battlegame_id, size_mode FROM ' . DB_PREFIX . 'battlegame_team WHERE battlegame_id IN (' . $in . ') ORDER BY sort, team_id') as $r) {
            $teams[(int) $r['battlegame_id']][] = ['size_mode' => (string) $r['size_mode']];
        }
        foreach ($this->fetchAll('SELECT battlegame_id, type, role, label, params FROM ' . DB_PREFIX . 'battlegame_objective WHERE battlegame_id IN (' . $in . ') ORDER BY sort, objective_id') as $r) {
            $p = json_decode((string) $r['params'], true);
            $objectives[(int) $r['battlegame_id']][] = ['type' => (string) $r['type'], 'role' => (string) $r['role'], 'label' => (string) $r['label'], 'params' => is_array($p) ? $p : []];
        }
        $viewer   = $this->viewer($uid);
        $personas = $this->personas(array_map(static fn ($r) => self::ownerRef($r)[0] === 'player' ? self::ownerRef($r)[1] : 0, $rows));
        $orgNames = $this->orgNames($rows);
        $saved = [];
        if ($uid > 0) {
            foreach ($this->fetchAll('SELECT battlegame_id FROM ' . DB_PREFIX . 'battlegame_save WHERE mundane_id = ' . (int) $uid . ' AND battlegame_id IN (' . $in . ')') as $r) {
                $saved[(int) $r['battlegame_id']] = true;
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $id    = (int) $r['battlegame_id'];
            [$ownerType, $owner] = self::ownerRef($r);
            $ownerLabel = $ownerType === 'player' ? ($personas[$owner] ?? '') : (string) ($orgNames[$ownerType][$owner] ?? '');
            if ($ownerType === 'player' && $owner <= 0 && ($r['origin_kind'] ?? '') === 'amtgard_standard') {
                $ownerLabel = 'Amtgard standard';   // an owner-less starter game (importStandard)
            }
            $gm    = $this->sortModes($modes[$id] ?? []);
            $core  = $this->typedCore($r) + ['total_min' => $r['total_min'], 'total_max' => $r['total_max']];
            $out[] = [
                'id'           => $id,
                'title'        => (string) $r['title'],
                'summary'      => (string) $r['summary'],
                'summary_line' => BattleGameCatalog::summaryLine($core, $gm, $teams[$id] ?? [], $objectives[$id] ?? []),
                'total_min'    => $r['total_min'] === null ? null : (int) $r['total_min'],
                'total_max'    => $r['total_max'] === null ? null : (int) $r['total_max'],
                'team_structure' => (string) $r['team_structure'],
                'is_modifier'  => (int) ($r['is_modifier'] ?? 0),
                'modes'        => array_column($gm, 'mode'),
                'purposes'     => $purposes[$id] ?? [],
                'tags'         => $tags[$id] ?? [],
                'duration_min' => $r['duration_min'] === null ? null : (int) $r['duration_min'],
                'complexity'   => $r['complexity'] === null ? null : (int) $r['complexity'],
                'intensity'    => $r['intensity'] === null ? null : (int) $r['intensity'],
                'visibility'   => (string) $r['visibility'],
                'owner'        => ['id' => $owner, 'persona' => $ownerLabel, 'type' => $ownerType, 'label' => $ownerLabel],
                'updated_at'   => (string) $r['updated_at'],
                'copy_count'   => (int) $r['copy_count'],
                'save_count'   => (int) $r['save_count'],
                'layout_count' => (int) $r['layout_count'],
                'is_mine'      => self::isPersonalOwner($r, $viewer),
                'can_manage'   => self::manages($r, $viewer),
                'saved'        => isset($saved[$id]),
                'url'          => 'index.php?Route=BattleGame/game/' . $id,
            ];
        }
        return $out;
    }

    /** Mode rows in catalogue order. */
    private function sortModes(array $modes): array
    {
        $by = [];
        foreach ($modes as $m) {
            $by[$m['mode']] = $m;
        }
        $out = [];
        foreach (array_keys(BattleGameCatalog::MODES) as $k) {
            if (isset($by[$k])) {
                $out[] = $by[$k];
            }
        }
        return $out;
    }

    // -----------------------------------------------------------------------
    // Writes
    // -----------------------------------------------------------------------

    private function sqlValue($v): string
    {
        if ($v === null) {
            return 'NULL';
        }
        if (is_int($v) || is_bool($v)) {
            return (string) (int) $v;
        }
        return '\'' . $this->esc($v) . '\'';
    }

    /** "col = value, ..." for the core fields of a clean core. */
    private function coreAssignments(array $core): array
    {
        $out = [];
        foreach (array_keys(BattleGameCatalog::CORE_FIELDS) as $name) {
            $out[$name] = $this->sqlValue($core[$name] ?? null);
        }
        return $out;
    }

    private function formErrors(array $errors): array
    {
        return ['Status' => 1, 'Error' => 'Please fix the highlighted fields.', 'Errors' => $errors];
    }

    /** Existing child ids per list, read inside the caller's transaction. */
    private function existingChildIds(int $gameId): array
    {
        $out = [];
        foreach (BattleGameCatalog::CHILD_LISTS as $list => $def) {
            $out[$list] = [];
            foreach ($this->fetchAll('SELECT ' . $def['id'] . ' AS id FROM ' . DB_PREFIX . $def['table'] . ' WHERE battlegame_id = ' . (int) $gameId) as $r) {
                $out[$list][] = (int) $r['id'];
            }
        }
        return $out;
    }

    /** Errors for ids the validator can only type-check: classes must be active, people and places must exist. */
    private function checkReferences(array $doc): array
    {
        $errors = [];
        $classes = array_column($this->activeClasses(), 'id');
        foreach ($doc['restrictions'] ?? [] as $i => $r) {
            if (($r['class_id'] ?? null) !== null && !in_array((int) $r['class_id'], $classes, true)) {
                $errors['restrictions.' . $i . '.class_id'] = 'Pick a class from the list.';
            }
        }
        $tables = ['mundane_id' => ['mundane', 'mundane_id'], 'park_id' => ['park', 'park_id'], 'kingdom_id' => ['kingdom', 'kingdom_id']];
        foreach ($tables as $field => [$table, $col]) {
            $wanted = [];
            foreach ($doc['credits'] ?? [] as $c) {
                if (($c[$field] ?? null) !== null) {
                    $wanted[(int) $c[$field]] = true;
                }
            }
            if (!$wanted) {
                continue;
            }
            $found = [];
            foreach ($this->fetchAll('SELECT ' . $col . ' FROM ' . DB_PREFIX . $table . ' WHERE ' . $col . ' IN (' . implode(',', array_keys($wanted)) . ')') as $r) {
                $found[(int) $r[$col]] = true;
            }
            foreach ($doc['credits'] ?? [] as $i => $c) {
                if (($c[$field] ?? null) !== null && !isset($found[(int) $c[$field]])) {
                    $errors['credits.' . $i . '.' . $field] = 'Pick from the list.';
                }
            }
        }
        return $errors;
    }

    /** Sharing and moderation events only, never content edits. Part of the caller's transaction. */
    private function logActivity(string $subjectType, int $subjectId, int $uid, string $action, ?string $detail): bool
    {
        $detailSql = $detail === null ? 'NULL' : '\'' . $this->esc(mb_substr($detail, 0, BattleGameCatalog::LIMITS['reason_chars'])) . '\'';
        return $this->exec(
            'INSERT INTO ' . DB_PREFIX . 'battlegame_activity (subject_type, subject_id, mundane_id, action, detail, created_at)
             VALUES (\'' . ($subjectType === 'field' ? 'field' : 'game') . '\', ' . (int) $subjectId . ', ' . (int) $uid . ', \'' . $this->esc($action) . '\', ' . $detailSql . ', ' . self::nowSql() . ')'
        );
    }

    /**
     * Seam (README 5.12): layouts reference teams, objectives and zones; BattleGameLayout clears them.
     * Runs inside the caller's transaction; never begins or commits. A negative return aborts the save.
     *
     * @param array{team: int[], objective: int[], zone: int[]} $gone ids of child rows this save deleted
     */
    public function layoutRefsCleared(int $gameId, array $gone): int
    {
        return (new BattleGameLayout())->onGameRowsDeleted($gameId, $gone);
    }

    /**
     * Insert, update and delete every child row and replace the set lists. Runs inside the
     * caller's transaction. Returns ['ids' => [list => [key => id]], 'gone' => [...]] or null on a failed statement.
     */
    private function writeChildren(int $gameId, array $doc, array $existing, int $actorUid = 0): ?array
    {
        $g      = (int) $gameId;
        $idMap  = [];
        $gone   = ['team' => [], 'objective' => [], 'zone' => []];
        $goneOf = ['teams' => 'team', 'objectives' => 'objective', 'zones' => 'zone'];
        foreach (self::WRITE_ORDER as $list) {
            $def   = BattleGameCatalog::CHILD_LISTS[$list];
            $table = DB_PREFIX . $def['table'];
            $idMap[$list] = [];
            $keep = [];
            foreach (array_values($doc[$list] ?? []) as $i => $row) {
                $cols = ['sort' => (string) (int) $i];
                foreach ($this->childFields($list) as $name => $spec) {
                    $v = $row[$name] ?? null;
                    if ($spec[0] === 'ref') {
                        $v = $this->resolveRef($v, $idMap['teams'] ?? []);
                    } elseif ($spec[0] === 'params') {
                        $v = json_encode(empty($v) ? (object) [] : $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    } elseif ($v === null && in_array($list . '.' . $name, self::NULL_AS_EMPTY, true)) {
                        $v = '';
                    }
                    $cols[$name] = $this->sqlValue($v);
                }
                if (isset($row['id'])) {
                    $set = [];
                    if ($list === 'credits' && $this->creditConfirmColumn()) {
                        // A credit that now names another player (or none) loses its consent. First in the SET list: MariaDB reads
                        // the old mundane_id here, before the assignment below changes it.
                        $set[] = '`confirmed_at` = IF(`mundane_id` <=> ' . $cols['mundane_id'] . ', `confirmed_at`, NULL)';
                    }
                    foreach ($cols as $c => $sql) {
                        $set[] = '`' . $c . '` = ' . $sql;
                    }
                    if (!$this->exec('UPDATE ' . $table . ' SET ' . implode(', ', $set) . ' WHERE ' . $def['id'] . ' = ' . (int) $row['id'] . ' AND battlegame_id = ' . $g)) {
                        return null;
                    }
                    $keep[] = (int) $row['id'];
                } else {
                    $names = array_map(static fn ($c) => '`' . $c . '`', array_keys($cols));
                    if (!$this->exec('INSERT INTO ' . $table . ' (battlegame_id, ' . implode(', ', $names) . ') VALUES (' . $g . ', ' . implode(', ', $cols) . ')')) {
                        return null;
                    }
                    $newId = $this->lastInsertId();
                    if ($newId <= 0) {
                        return null;
                    }
                    $idMap[$list][(string) $row['key']] = $newId;
                    $keep[] = $newId;
                }
            }
            $missing = array_values(array_diff(array_map('intval', $existing[$list] ?? []), $keep));
            if ($missing) {
                if (!$this->exec('DELETE FROM ' . $table . ' WHERE battlegame_id = ' . $g . ' AND ' . $def['id'] . ' IN (' . implode(',', $missing) . ')')) {
                    return null;
                }
                if (isset($goneOf[$list])) {
                    $gone[$goneOf[$list]] = $missing;
                }
            }
        }
        // Whoever saves needs no one's consent to credit themselves (the default "Original author" credit is theirs).
        if (!$this->confirmOwnCredits($g, $actorUid)) {
            return null;
        }
        $p = DB_PREFIX;
        foreach (['battlegame_mode', 'battlegame_purpose', 'battlegame_tag'] as $t) {
            if (!$this->exec('DELETE FROM ' . $p . $t . ' WHERE battlegame_id = ' . $g)) {
                return null;
            }
        }
        foreach ($doc['modes'] ?? [] as $m) {
            if (!$this->exec('INSERT INTO ' . $p . 'battlegame_mode (battlegame_id, mode, fit, rule_note, respawn_seconds) VALUES ('
                . $g . ', ' . $this->sqlValue($m['mode']) . ', ' . $this->sqlValue($m['fit'] ?? 'works') . ', '
                . $this->sqlValue($m['rule_note'] ?? '') . ', ' . $this->sqlValue($m['respawn_seconds'] ?? null) . ')')) {
                return null;
            }
        }
        foreach ($doc['purposes'] ?? [] as $pu) {
            if (!$this->exec('INSERT INTO ' . $p . 'battlegame_purpose (battlegame_id, purpose) VALUES (' . $g . ', ' . $this->sqlValue($pu) . ')')) {
                return null;
            }
        }
        foreach ($doc['tags'] ?? [] as $tag) {
            if (!$this->exec('INSERT INTO ' . $p . 'battlegame_tag (battlegame_id, tag) VALUES (' . $g . ', ' . $this->sqlValue($tag) . ')')) {
                return null;
            }
        }
        return ['ids' => $idMap, 'gone' => $gone];
    }

    /** A team reference: null, an existing id, or the key of a team inserted in this save. */
    private function resolveRef($ref, array $newTeams): ?int
    {
        if ($ref === null || $ref === '') {
            return null;
        }
        if (is_string($ref) && isset($newTeams[$ref])) {
            return (int) $newTeams[$ref];
        }
        return is_int($ref) || (is_string($ref) && ctype_digit($ref)) ? (int) $ref : null;
    }

    /** Add the default credit (the author) when the document names none. */
    private function withDefaultCredit(array $doc, int $uid, string $ownerType = 'player', int $ownerId = 0): array
    {
        if (empty($doc['credits'])) {
            $persona = $this->personas([$uid])[$uid] ?? '';
            $credit  = ['key' => 'c0', 'role' => 'original_author', 'mundane_id' => $uid, 'person_name' => mb_substr($persona, 0, 80)];
            // A park's or kingdom's game reads "Original author: Dex (Rivermoor)".
            if ($ownerType === 'park' && $ownerId > 0) {
                $credit['park_id'] = $ownerId;
            } elseif ($ownerType === 'kingdom' && $ownerId > 0) {
                $credit['kingdom_id'] = $ownerId;
            }
            $doc['credits'] = [$credit];
        }
        return $doc;
    }

    /**
     * The owner's cap: active games kept by a player (legacy rows included) or by a park or kingdom, or null when there is room.
     * Transfer calls this alone; create and copy call it with dailyLimitRefusal().
     */
    private function ownerLimitRefusal(string $type, int $id): ?array
    {
        $lim = BattleGameCatalog::LIMITS;
        if ($type === 'player') {
            $n = $this->fetchRow('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'battlegame g WHERE ' . $this->personalOwnerSql($id, 'g') . ' AND g.status = \'active\'');
            if ((int) ($n['n'] ?? 0) >= $lim['games_per_owner']) {
                return $this->fail('You have reached the limit of ' . $lim['games_per_owner'] . ' battle games. Delete one to add another.');
            }
            return null;
        }
        $n = $this->fetchRow('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'battlegame WHERE owner_type = \'' . ($type === 'kingdom' ? 'kingdom' : 'park') . '\' AND owner_id = ' . (int) $id . ' AND status = \'active\'');
        if ((int) ($n['n'] ?? 0) >= $lim['games_per_org']) {
            return $this->fail('That ' . ($type === 'kingdom' ? 'kingdom' : 'park') . ' has ' . $lim['games_per_org'] . ' battle games already. Delete one to add another.');
        }
        return null;
    }

    /** At most creates_per_day creates plus copies by one AUTHOR in a rolling 24 hours (any status), or null. */
    private function dailyLimitRefusal(int $uid): ?array
    {
        $lim   = BattleGameCatalog::LIMITS;
        $since = date('Y-m-d H:i:s', time() - 86400);
        $n = $this->fetchRow('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'battlegame WHERE owner_mundane_id = ' . (int) $uid . ' AND created_at >= \'' . $since . '\'');   // author
        if ((int) ($n['n'] ?? 0) >= $lim['creates_per_day']) {
            return $this->fail("You've added " . $lim['creates_per_day'] . ' battle games today. Try again tomorrow.');
        }
        return null;
    }

    /**
     * Inside the insert transaction: lock the author's row (it serialises the daily cap) and, for a park or kingdom owner, that
     * row too (it serialises the owner cap), then count again. Two requests at cap minus one queue here, so the second sees the first.
     * Always lock in this order (author, then org). Returns a refusal envelope, or null when there is still room.
     */
    private function lockedLimitRefusal(int $uid, string $ownerType, int $ownerId): ?array
    {
        $p     = DB_PREFIX;
        $locks = ['SELECT mundane_id FROM ' . $p . 'mundane WHERE mundane_id = ' . (int) $uid . ' FOR UPDATE'];
        if ($ownerType === 'park') {
            $locks[] = 'SELECT park_id FROM ' . $p . 'park WHERE park_id = ' . (int) $ownerId . ' FOR UPDATE';
        } elseif ($ownerType === 'kingdom') {
            $locks[] = 'SELECT kingdom_id FROM ' . $p . 'kingdom WHERE kingdom_id = ' . (int) $ownerId . ' FOR UPDATE';
        }
        foreach ($locks as $sql) {
            if ($this->fetchRow($sql) === null) {
                return $this->fail('Could not save the game.');
            }
        }
        return $this->ownerLimitRefusal($ownerType, $ownerId) ?? $this->dailyLimitRefusal($uid);
    }

    /**
     * Where a create or a copy may put a game (S9): the type is known, org types need the switch, a player owner must be the
     * caller and an org must be one the caller may keep games for. Returns [type, id] or a refusal.
     *
     * @return array{0: string, 1: int}|array refusal envelope (has 'Status')
     */
    private function resolveOwner(int $uid, string $type, int $id): array
    {
        if (!isset(BattleGameCatalog::OWNER_TYPES[$type])) {
            return $this->fail('Pick who should keep this game.');
        }
        if ($type === 'player') {
            if ($id !== 0 && $id !== $uid) {
                return $this->denied("You can't make games for someone else.");
            }
            return ['player', $uid];
        }
        if (!self::orgGamesEnabled()) {
            return $this->fail('Games for a park or kingdom are switched off.');
        }
        if (!$this->ownerAllowed($uid, $type, $id)) {
            return $this->denied("You can't make games for that " . $type . '.');
        }
        return [$type, $id];
    }

    /**
     * Create a private draft. Only a title is required. Status 3 for a read-only account.
     *
     * $ownerType / $ownerId say who keeps it: the caller (the default), or a park or kingdom they officer (phase 11, S9).
     * The caller is the game's author either way (owner_mundane_id).
     *
     * @return array Status, Id, Rev, Ids | Errors
     */
    public function create(int $uid, array $doc, string $ownerType = 'player', int $ownerId = 0): array
    {
        if (!self::enabled()) {
            return $this->fail('Not available.');
        }
        $viewer = $this->viewer($uid);
        if ($viewer['uid'] <= 0) {
            return $this->denied('Sign in to add battle games.');
        }
        if ($viewer['read_only']) {
            return $this->denied("Your account can't create battle games right now.");
        }
        $owner = $this->resolveOwner($uid, $ownerType, $ownerId);
        if (isset($owner['Status'])) {
            return $owner;
        }
        [$ownerType, $ownerId] = $owner;
        if (($refusal = $this->ownerLimitRefusal($ownerType, $ownerId)) !== null) {
            return $refusal;
        }
        if (($refusal = $this->dailyLimitRefusal($uid)) !== null) {
            return $refusal;
        }
        $v      = BattleGameCatalog::validateDocument($this->withDefaultCredit($doc, $uid, $ownerType, $ownerId), []);
        $errors = $v['errors'] + $this->checkReferences($v['doc']);
        if ($errors) {
            return $this->formErrors($errors);
        }
        $clean = $v['doc'];
        [$tmin, $tmax] = BattleGameCatalog::deriveTotals($clean['core'], $clean['teams'], $clean['roles']);
        $anchored = BattleGameCatalog::deriveAnchored($clean['props']);

        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not save the game.');
        }
        if (($refusal = $this->lockedLimitRefusal($uid, $ownerType, $ownerId)) !== null) {
            return $this->abortWith($refusal);
        }
        $cols = $this->coreAssignments($clean['core']) + [
            'owner_mundane_id' => (string) (int) $uid,   // author
            'owner_type'       => '\'' . $ownerType . '\'',
            'owner_id'         => (string) (int) $ownerId,
            'updated_by'       => (string) (int) $uid,
            'total_min'        => $this->sqlValue($tmin),
            'total_max'        => $this->sqlValue($tmax),
            'anchored_props'   => $this->sqlValue($anchored),
            'visibility'       => '\'private\'',
            'rev'              => '1',
            'created_at'       => self::nowSql(),
            'updated_at'       => self::nowSql(),
        ];
        $names = array_map(static fn ($c) => '`' . $c . '`', array_keys($cols));
        if (!$this->exec('INSERT INTO ' . DB_PREFIX . 'battlegame (' . implode(', ', $names) . ') VALUES (' . implode(', ', $cols) . ')')) {
            return $this->abort('Could not save the game.');
        }
        $id = $this->lastInsertId();
        if ($id <= 0) {
            return $this->abort('Could not save the game.');
        }
        $written = $this->writeChildren($id, $clean, [], $uid);
        if ($written === null || !$this->logActivity('game', $id, $uid, 'create', $ownerType === 'player' ? null : 'for ' . $ownerType . ' #' . $ownerId)) {
            return $this->abort('Could not save the game.');
        }
        if (!$this->exec('COMMIT')) {
            return $this->abort('Could not save the game.');
        }
        return $this->ok(['Id' => $id, 'Rev' => 1, 'Ids' => $written['ids']]);
    }

    /**
     * Save a game. $loadedRev is the rev the editor loaded: a different stored rev is refused
     * as stale and nothing changes. Child rows with an id are updated, rows with a key inserted,
     * rows missing from the document deleted, all in one transaction.
     *
     * @return array Status, Rev, UpdatedAt, Ids, LayoutRefsCleared | Errors | Stale
     */
    public function update(int $gameId, int $uid, array $doc, int $loadedRev): array
    {
        if (!self::enabled()) {
            return $this->fail('Not available.');
        }
        $row    = $this->getRow($gameId);
        $viewer = $this->viewer($uid);
        if ($row === null || !self::canView($row, $viewer)) {
            return $this->notFound();
        }
        if (!self::canEdit($row, $viewer)) {
            return $this->denied("You can't edit this game.");
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not save the game.');
        }
        $locked = $this->fetchRow('SELECT rev, status, visibility, share_slug, owner_type, owner_id, owner_mundane_id FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . (int) $gameId . ' FOR UPDATE');   // legacy owner: the manages() re-check below
        if ($locked === null || $locked['status'] !== 'active') {
            return $this->abortWith($this->notFound());
        }
        // A transfer may have run between the first read and this lock: the viewer must still manage the game as it is now.
        if (!self::manages($locked, $viewer)) {
            return $this->abortWith(self::canView($locked + $row, $viewer) ? $this->denied("You can't edit this game.") : $this->notFound());
        }
        if ((int) $locked['rev'] !== $loadedRev) {
            return $this->abortWith($this->fail('This game was changed somewhere else. Reload to get the latest version, then make your change again.') + ['Stale' => true]);
        }
        $sigBefore = $this->suitabilitySignature($gameId);
        $existing = $this->existingChildIds($gameId);
        $v        = BattleGameCatalog::validateDocument($doc, $existing);
        $errors   = $v['errors'] + $this->checkReferences($v['doc']);
        if ($errors) {
            return $this->abortWith($this->formErrors($errors));
        }
        $clean = $v['doc'];
        if ($locked['visibility'] !== 'private' || $locked['share_slug'] !== null) {
            // A shared game (or one reachable by link) gets the profanity check on every save.
            $bad = self::profanityErrors($clean);
            if ($locked['share_slug'] !== null) {
                $bad += self::linkedRulesErrors($clean);
            }
            if ($bad) {
                return $this->abortWith($this->fail(ProfanityFilter::ERROR_MESSAGE) + ['Errors' => $bad]);
            }
        }
        [$tmin, $tmax] = BattleGameCatalog::deriveTotals($clean['core'], $clean['teams'], $clean['roles']);
        $anchored = BattleGameCatalog::deriveAnchored($clean['props']);
        $now      = self::nowSql();

        $set = [];
        foreach ($this->coreAssignments($clean['core']) as $c => $sql) {
            $set[] = '`' . $c . '` = ' . $sql;
        }
        $set[] = 'total_min = ' . $this->sqlValue($tmin);
        $set[] = 'total_max = ' . $this->sqlValue($tmax);
        $set[] = 'anchored_props = ' . $this->sqlValue($anchored);
        $set[] = 'rev = rev + 1';
        $set[] = 'updated_at = ' . $now;
        $set[] = 'updated_by = ' . (int) $uid;
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame SET ' . implode(', ', $set) . ' WHERE battlegame_id = ' . (int) $gameId)) {
            return $this->abort('Could not save the game.');
        }
        $written = $this->writeChildren($gameId, $clean, $existing, $uid);
        if ($written === null) {
            return $this->abort('Could not save the game.');
        }
        $cleared = $this->layoutRefsCleared($gameId, $written['gone']);
        if ($cleared < 0) {
            return $this->abort('Could not save the game.');
        }
        $review = [];
        if ($this->suitabilitySignature($gameId) !== $sigBefore) {
            $layouts = new BattleGameLayout();
            $ids = $layouts->onGameSuitabilityChanged($gameId);
            if ($ids === null) {
                return $this->abort('Could not save the game.');
            }
            if ($ids) {
                foreach ($this->fetchAll('SELECT layout_id, name FROM ' . DB_PREFIX . 'battlegame_layout WHERE layout_id IN (' . implode(',', array_map('intval', $ids)) . ') ORDER BY sort, layout_id') as $r) {
                    $review[] = ['id' => (int) $r['layout_id'], 'name' => (string) $r['name']];
                }
            }
        }
        if (!$this->exec('COMMIT')) {
            return $this->abort('Could not save the game.');
        }
        return $this->ok([
            'LayoutsNeedingReview' => $review,
            'Rev'               => $loadedRev + 1,
            'UpdatedAt'         => trim($now, '\''),
            'Ids'               => $written['ids'],
            'LayoutRefsCleared' => $cleared,
        ]);
    }

    /** Layout names and kinds for the game page; full documents come from BattleGameLayout::listForGame. */
    private function layoutsSummary(int $gameId): array
    {
        $out = [];
        foreach ($this->fetchAll('SELECT layout_id, name, kind, site_rules FROM ' . DB_PREFIX . 'battlegame_layout WHERE battlegame_id = ' . (int) $gameId . ' ORDER BY sort, layout_id') as $r) {
            $out[] = ['id' => (int) $r['layout_id'], 'name' => (string) $r['name'], 'kind' => (string) $r['kind'], 'site_rules' => $r['site_rules'] === '' ? [] : explode(',', (string) $r['site_rules'])];
        }
        return $out;
    }

    /** What the layouts' site checks read: the game's suitability switches and its structure props, as one comparable string. */
    private function suitabilitySignature(int $gameId): string
    {
        // The columns the fit checks read (BattleGameFit::FIT_COLUMNS once it exists), plus the switches the site rules check.
        $fit  = class_exists('BattleGameFit') && defined('BattleGameFit::FIT_COLUMNS') ? (array) constant('BattleGameFit::FIT_COLUMNS') : [];
        $cols = array_values(array_unique(array_merge(
            $fit ?: ['projectiles', 'spell_balls', 'siege', 'anchored_props', 'running_heavy', 'intensity', 'total_min', 'total_max', 'field_w_ft', 'field_h_ft', 'battle_category'],
            ['magic', 'monsters', 'magic_items']
        )));
        $row  = $this->fetchRow('SELECT ' . implode(', ', $cols) . ' FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . (int) $gameId) ?? [];
        $structs = [];
        foreach ($this->fetchAll('SELECT required FROM ' . DB_PREFIX . 'battlegame_prop WHERE battlegame_id = ' . (int) $gameId . ' AND kind = \'structure\' ORDER BY required, prop_id') as $r) {
            $structs[] = (int) $r['required'];
        }
        return json_encode([$row, $structs]);
    }

    /** ROLLBACK and return an envelope that carries extra keys. */
    private function abortWith(array $envelope): array
    {
        $this->exec('ROLLBACK');
        return $envelope;
    }

    /** Soft delete: status 'deleted'. The owner only; rows are never physically deleted by the app. */
    public function delete(int $gameId, int $uid): array
    {
        if (!self::enabled()) {
            return $this->fail('Not available.');
        }
        $row    = $this->getRow($gameId);
        $viewer = $this->viewer($uid);
        if ($row === null || !self::canView($row, $viewer)) {
            return $this->notFound();
        }
        if (!self::canEdit($row, $viewer)) {
            return $this->denied("You can't delete this game.");
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not delete the game.');
        }
        $locked = $this->fetchRow('SELECT owner_type, owner_id, owner_mundane_id, status FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . (int) $gameId . ' FOR UPDATE');   // legacy owner: the manages() re-check below
        if ($locked === null || $locked['status'] !== 'active' || !self::manages($locked, $viewer)) {
            return $this->abortWith($locked === null || !self::canView($locked + $row, $viewer) ? $this->notFound() : $this->denied("You can't delete this game."));
        }
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame SET status = \'deleted\', updated_at = ' . self::nowSql()
            . ' WHERE battlegame_id = ' . (int) $gameId . ' AND status = \'active\'')
            || !$this->logActivity('game', $gameId, $uid, 'delete', null)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not delete the game.');
        }
        return $this->ok();
    }

    // -----------------------------------------------------------------------
    // Copy (phase 3)
    // -----------------------------------------------------------------------

    /**
     * Seam (README 5.12): BattleGameLayout copies a game's layouts. Runs inside the caller's transaction; never
     * begins or commits. A false return rolls the whole copy back.
     *
     * @param array{team: array<int,int>, objective: array<int,int>, zone: array<int,int>} $maps old id => new id
     */
    public function copyLayouts(int $fromId, int $toId, array $maps): bool
    {
        return (new BattleGameLayout())->copyForGame($fromId, $toId, $maps);
    }

    /**
     * Pure. null when the game has no parent. $parent is the parent row plus its owner's `persona`.
     * A viewable parent is named and linked; a hidden or gone one is never named.
     *
     * @return array{text: string, game_id: ?int}|null
     */
    public static function creditLine(?array $parent, bool $parentVisible): ?array
    {
        if ($parent === null) {
            return null;
        }
        if (!$parentVisible) {
            return ['text' => 'Copied from another game', 'game_id' => null];
        }
        $by = trim((string) ($parent['persona'] ?? ''));
        return [
            'text'    => 'Copied from “' . (string) ($parent['title'] ?? '') . '”' . ($by !== '' ? ' by ' . $by : ''),
            'game_id' => (int) ($parent['battlegame_id'] ?? 0),
        ];
    }

    /**
     * Inside a transaction: lock the lineage root row, then the row itself, in that order everywhere
     * (copy, remove, restore). Returns the locked row, or null when it is gone or its lineage changed
     * since $unlocked was read (the caller aborts).
     */
    private function lockRootThenRow(int $gameId, array $unlocked): ?array
    {
        $rootGuess = $unlocked['root_id'] !== null ? (int) $unlocked['root_id'] : (int) $gameId;
        if ($rootGuess !== (int) $gameId) {
            $this->fetchRow('SELECT battlegame_id FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . $rootGuess . ' FOR UPDATE');
        }
        $locked = $this->fetchRow('SELECT status, root_id FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . (int) $gameId . ' FOR UPDATE');
        if ($locked === null) {
            return null;
        }
        $root = $locked['root_id'] !== null ? (int) $locked['root_id'] : (int) $gameId;
        return $root === $rootGuess ? $locked : null;
    }

    /**
     * Set a lineage root's copy_count to its live descendants (every game naming it as root that is
     * not removed). Recounts rather than adds, so it stays exact. Runs inside the caller's transaction.
     */
    private function recountCopies(int $rootId): bool
    {
        $r = (int) $rootId;
        return $this->exec(
            'UPDATE ' . DB_PREFIX . 'battlegame SET copy_count = (SELECT n FROM (SELECT COUNT(*) AS n FROM ' . DB_PREFIX . 'battlegame
             WHERE root_id = ' . $r . ' AND status <> \'removed\') x) WHERE battlegame_id = ' . $r
        );
    }

    /**
     * Copy a game the caller can see into a private game of their own: every field and child row, with
     * references remapped to the copy's own rows, lineage (parent and root), the original credits, and
     * the root's copy_count. One transaction.
     *
     * $opts (phase 11): `owner_type` / `owner_id` name who keeps the copy (default the caller; a park or kingdom needs officer
     * rights there, as create). The copier is the copy's author either way.
     * $opts (phase 7): `with_layouts` (default true) false copies no site layouts, and `in_transaction` true lets the caller own the
     * transaction (copy neither starts nor commits one; every failure still returns a refusal and the caller must roll back).
     * `Maps` is the old to new id map of teams, objectives and zones.
     *
     * @return array Status, Id, Maps | Status 1 not found or a limit | Status 3 read-only or signed out
     */
    public function copy(int $gameId, int $uid, ?string $slug = null, array $opts = []): array
    {
        $withLayouts = !array_key_exists('with_layouts', $opts) || (bool) $opts['with_layouts'];
        $inTx        = !empty($opts['in_transaction']);
        if (!self::enabled()) {
            return $this->fail('Not available.');
        }
        if ($uid <= 0) {
            return $this->denied('Sign in to copy battle games.');
        }
        $viewer = $this->viewer($uid, $slug);
        if ($viewer['read_only']) {
            return $this->denied("Your account can't copy battle games right now.");
        }
        $src = $this->getRow($gameId);
        // A releasing officer reads a held game (mayReadHeld) and so may be told why it cannot be copied.
        if ($src === null || $src['status'] !== 'active' || !(self::canView($src, $viewer) || $this->mayReadHeld($src, $viewer))) {
            return $this->notFound();
        }
        if ($src['hold_by'] !== null) {
            return $this->denied(self::HOLD_COPY_MESSAGE);
        }
        // Who keeps the copy: the caller (default), or a park or kingdom they officer (opts owner_type / owner_id, as create).
        $owner = $this->resolveOwner($uid, (string) ($opts['owner_type'] ?? 'player'), (int) ($opts['owner_id'] ?? 0));
        if (isset($owner['Status'])) {
            return $owner;
        }
        [$ownerType, $ownerId] = $owner;
        if (($refusal = $this->ownerLimitRefusal($ownerType, $ownerId)) !== null) {
            return $refusal;
        }
        if (($refusal = $this->dailyLimitRefusal($uid)) !== null) {
            return $refusal;
        }
        if (!$inTx && !$this->exec('START TRANSACTION')) {
            return $this->fail('Could not copy the game.');
        }
        // Lock order, here and in save/unsave/remove/restore: the lineage root first, then the row itself.
        // Two transactions of one lineage then queue up instead of deadlocking on each other's recount.
        $rootGuess = $src['root_id'] !== null ? (int) $src['root_id'] : (int) $src['battlegame_id'];
        if ($rootGuess !== (int) $gameId && $this->fetchRow('SELECT battlegame_id FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . $rootGuess . ' FOR UPDATE') === null) {
            return $this->abortWith($this->notFound());
        }
        // Re-read under a lock: the source may have been unshared or removed since the first look.
        $locked = $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . (int) $gameId . ' FOR UPDATE');
        if ($locked === null || $locked['status'] !== 'active' || !(self::canView($locked, $viewer) || $this->mayReadHeld($locked, $viewer))) {
            return $this->abortWith($this->notFound());
        }
        if ($locked['hold_by'] !== null) {
            return $this->abortWith($this->denied(self::HOLD_COPY_MESSAGE));
        }
        $root = $locked['root_id'] !== null ? (int) $locked['root_id'] : (int) $locked['battlegame_id'];
        if ($root !== $rootGuess) {
            return $this->abortWith($this->fail('Could not copy the game.'));
        }
        // The caps again, under the author's and the owner's row locks (taken after the lineage locks, the order every path uses).
        if (($refusal = $this->lockedLimitRefusal($uid, $ownerType, $ownerId)) !== null) {
            return $this->abortWith($refusal);
        }
        $now  = self::nowSql();

        $copied = array_merge(array_keys(BattleGameCatalog::CORE_FIELDS), ['total_min', 'total_max', 'anchored_props']);
        $names  = implode(', ', array_map(static fn ($c) => '`' . $c . '`', $copied));
        if (!$this->exec(
            'INSERT INTO ' . DB_PREFIX . 'battlegame (' . $names . ', owner_mundane_id, '   // author
            . 'owner_type, owner_id, updated_by, visibility, scope_park_id, scope_kingdom_id, share_slug,
                 parent_id, root_id, copy_count, save_count, layout_count, status, rev, created_at, updated_at, published_at)
             SELECT ' . $names . ', ' . (int) $uid . ', \'' . $ownerType . '\', ' . (int) $ownerId . ', ' . (int) $uid . ', \'private\', 0, 0, NULL, ' . (int) $gameId . ', ' . $root . ', 0, 0, 0, \'active\', 1, ' . $now . ', ' . $now . ', NULL
             FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . (int) $gameId
        )) {
            return $this->abort('Could not copy the game.');
        }
        $newId = $this->lastInsertId();
        if ($newId <= 0) {
            return $this->abort('Could not copy the game.');
        }

        $maps   = ['team' => [], 'objective' => [], 'zone' => []];
        $mapKey = ['teams' => 'team', 'objectives' => 'objective', 'zones' => 'zone'];
        $teamMap = [];
        foreach (self::WRITE_ORDER as $list) {
            $def   = BattleGameCatalog::CHILD_LISTS[$list];
            $table = DB_PREFIX . $def['table'];
            $cols  = array_merge(['sort'], array_keys($this->childFields($list)));
            $names = implode(', ', array_map(static fn ($c) => '`' . $c . '`', $cols));
            $hasTeamRef = isset($def['fields']['team_id']);
            // fetchAll() cannot tell a failed read from an empty one; a COUNT that fails returns null.
            $expect = $this->fetchRow('SELECT COUNT(*) AS n FROM ' . $table . ' WHERE battlegame_id = ' . (int) $gameId);
            if ($expect === null) {
                return $this->abort('Could not copy the game.');
            }
            $done = 0;
            foreach ($this->fetchAll('SELECT ' . $def['id'] . ' AS id, ' . ($hasTeamRef ? 'team_id' : 'NULL') . ' AS team_ref FROM ' . $table
                . ' WHERE battlegame_id = ' . (int) $gameId . ' ORDER BY sort, ' . $def['id']) as $old) {
                $exprs = [];
                foreach ($cols as $c) {
                    if ($c === 'team_id' && $hasTeamRef) {
                        $ref     = $old['team_ref'] === null ? null : (int) $old['team_ref'];
                        $exprs[] = $ref !== null && isset($teamMap[$ref]) ? (string) (int) $teamMap[$ref] : 'NULL';
                    } else {
                        $exprs[] = '`' . $c . '`';
                    }
                }
                if (!$this->exec(
                    'INSERT INTO ' . $table . ' (battlegame_id, ' . $names . ') SELECT ' . (int) $newId . ', ' . implode(', ', $exprs)
                    . ' FROM ' . $table . ' WHERE ' . $def['id'] . ' = ' . (int) $old['id'] . ' AND battlegame_id = ' . (int) $gameId
                )) {
                    return $this->abort('Could not copy the game.');
                }
                $nid = $this->lastInsertId();
                if ($nid <= 0) {
                    return $this->abort('Could not copy the game.');
                }
                $done++;
                if ($list === 'teams') {
                    $teamMap[(int) $old['id']] = $nid;
                }
                if (isset($mapKey[$list])) {
                    $maps[$mapKey[$list]][(int) $old['id']] = $nid;
                }
            }
            if ($done !== (int) $expect['n']) {
                return $this->abort('Could not copy the game.');
            }
        }
        $p = DB_PREFIX;
        foreach ([['battlegame_mode', 'mode, fit, rule_note, respawn_seconds'], ['battlegame_purpose', 'purpose'], ['battlegame_tag', 'tag']] as [$t, $cols]) {
            if (!$this->exec('INSERT INTO ' . $p . $t . ' (battlegame_id, ' . $cols . ') SELECT ' . (int) $newId . ', ' . $cols . ' FROM ' . $p . $t . ' WHERE battlegame_id = ' . (int) $gameId)) {
                return $this->abort('Could not copy the game.');
            }
        }
        if (($withLayouts && !$this->copyLayouts((int) $gameId, $newId, $maps))
            || !$this->recountCopies($root)
            || !$this->confirmOwnCredits($newId, $uid)
            || !$this->logActivity('game', $newId, $uid, 'copy', 'from #' . (int) $gameId)
            || (!$inTx && !$this->exec('COMMIT'))) {
            return $this->abort('Could not copy the game.');
        }
        return $this->ok(['Id' => $newId, 'Maps' => $maps]);
    }

    // -----------------------------------------------------------------------
    // Saves (phase 3)
    // -----------------------------------------------------------------------

    /** save_count := the number of save rows. Recounted, never incremented. Runs inside the caller's transaction. */
    private function recountSaves(int $gameId): bool
    {
        $g = (int) $gameId;
        return $this->exec(
            'UPDATE ' . DB_PREFIX . 'battlegame SET save_count = (SELECT COUNT(*) FROM ' . DB_PREFIX . 'battlegame_save WHERE battlegame_id = ' . $g . ') WHERE battlegame_id = ' . $g
        );
    }

    private function saveCount(int $gameId): int
    {
        return (int) ($this->fetchRow('SELECT save_count FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . (int) $gameId)['save_count'] ?? 0);
    }

    /**
     * Bookmark a game the caller can see (not their own). Saving twice is a no-op.
     *
     * @return array Status, Saved (true), SaveCount
     */
    public function save(int $gameId, int $uid, ?string $slug = null): array
    {
        if (!self::enabled()) {
            return $this->fail('Not available.');
        }
        if ($uid <= 0) {
            return $this->denied('Sign in to save battle games.');
        }
        $viewer = $this->viewer($uid, $slug);
        if ($viewer['read_only']) {
            return $this->denied("Your account can't save battle games right now.");
        }
        $row = $this->getRow($gameId);
        if ($row === null || $row['status'] !== 'active' || !self::canView($row, $viewer)) {
            return $this->notFound();
        }
        if (self::isPersonalOwner($row, $viewer)) {
            return $this->fail("This is your own game; it's already in Mine.");
        }
        // A bookmark must be reachable from the Saved tab, which lists what the player may see without the link (review M4).
        if (!self::canView($row, $this->viewer($uid))) {
            return $this->fail("Games opened by a link can't be saved. Copy it to keep it.");
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not save the game.');
        }
        // Lock the game row before the save row so concurrent saves queue up (review M2).
        $locked = $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . (int) $gameId . ' FOR UPDATE');
        if ($locked === null || $locked['status'] !== 'active' || !self::canView($locked, $viewer)) {
            return $this->abortWith($this->notFound());
        }
        // A transfer to this player may have committed between the first read and the lock: decide again on the locked row (review 11, m-2).
        if (self::isPersonalOwner($locked, $viewer)) {
            return $this->abortWith($this->fail("This is your own game; it's already in Mine."));
        }
        if (!$this->exec('INSERT IGNORE INTO ' . DB_PREFIX . 'battlegame_save (mundane_id, battlegame_id, saved_at) VALUES (' . (int) $uid . ', ' . (int) $gameId . ', ' . self::nowSql() . ')')
            || !$this->recountSaves($gameId)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not save the game.');
        }
        return $this->ok(['Saved' => true, 'SaveCount' => $this->saveCount($gameId)]);
    }

    /**
     * Drop the caller's own bookmark. No visibility check (a player may always remove their own
     * bookmark, even of a game that is no longer visible) and answers Status 0 whether or not one existed.
     *
     * @return array Status, Saved (false), SaveCount
     */
    public function unsave(int $gameId, int $uid): array
    {
        if (!self::enabled()) {
            return $this->fail('Not available.');
        }
        if ($uid <= 0) {
            return $this->denied('Sign in to save battle games.');
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not update your saved games.');
        }
        // Game row first (the same order as save), then the save row (review M2).
        $this->fetchRow('SELECT battlegame_id FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . (int) $gameId . ' FOR UPDATE');
        $had = $this->fetchRow('SELECT 1 AS x FROM ' . DB_PREFIX . 'battlegame_save WHERE mundane_id = ' . (int) $uid . ' AND battlegame_id = ' . (int) $gameId . ' FOR UPDATE') !== null;
        if ($had && (!$this->exec('DELETE FROM ' . DB_PREFIX . 'battlegame_save WHERE mundane_id = ' . (int) $uid . ' AND battlegame_id = ' . (int) $gameId)
            || !$this->recountSaves($gameId))) {
            return $this->abort('Could not update your saved games.');
        }
        if (!$this->exec('COMMIT')) {
            return $this->abort('Could not update your saved games.');
        }
        // The count of a game the caller can no longer see is not theirs to learn: report it only while visible.
        $row = $this->getRow($gameId);
        $visible = $row !== null && $row['status'] === 'active' && self::canView($row, $this->viewer($uid));
        return $this->ok(['Saved' => false, 'SaveCount' => $visible ? (int) $row['save_count'] : 0]);
    }

    // -----------------------------------------------------------------------
    // Moderation (phase 4)
    // -----------------------------------------------------------------------

    /**
     * Pure: the hold level this viewer would place on this row, or null when they may not unshare it.
     * Decided from the row's scope snapshot (never the owner's current home): an officer of the park
     * a game is shared with holds at 'park', an officer of its kingdom at 'kingdom' (at 'parent' when they
     * reach that kingdom only as an officer of its parent kingdom), an ORK admin at 'admin' (public rows
     * only: an admin's authority alone never opens a private game). Only active rows. A game kept by a park or kingdom is never
     * held at or below its keeper's own level (holdAllowedFor), so the next level that fits is returned, if any.
     */
    public static function holdLevelFor(array $row, array $viewer): ?string
    {
        if (($row['status'] ?? '') !== 'active' || (int) ($viewer['uid'] ?? 0) <= 0) {
            return null;
        }
        $visibility   = (string) ($row['visibility'] ?? 'private');
        $scopePark    = (int) ($row['scope_park_id'] ?? 0);
        $scopeKingdom = (int) ($row['scope_kingdom_id'] ?? 0);
        $parks        = array_map('intval', $viewer['officer_park_ids'] ?? []);
        $kingdoms     = array_map('intval', $viewer['officer_kingdom_ids'] ?? []);
        // Candidate levels in the order they are tried; the first one the owner type allows wins (D92: a game's own
        // officers never hold at or below their own level).
        $levels = [];
        if ($visibility === 'park' && $scopePark > 0 && in_array($scopePark, $parks, true)) {
            $levels[] = 'park';
        }
        if (($visibility === 'park' || $visibility === 'kingdom') && $scopeKingdom > 0 && in_array($scopeKingdom, $kingdoms, true)) {
            // An officer who reaches this kingdom only through a parent kingdom holds at 'parent', so the
            // principality's own officers cannot lift it (review M3, the D6 rule one level up).
            $levels[] = in_array($scopeKingdom, array_map('intval', $viewer['officer_via_parent_kingdom_ids'] ?? []), true) ? 'parent' : 'kingdom';
        }
        // An admin reaches public rows only: a private game is never opened by a hold (review I2, D21).
        if (!empty($viewer['is_admin']) && $visibility !== 'private') {
            $levels[] = 'admin';
        }
        foreach ($levels as $level) {
            if (self::holdAllowedFor($row, $level)) {
                return $level;
            }
        }
        return null;
    }

    /**
     * Pure: may this viewer release this row's hold? An admin always; a park hold by an officer of
     * the park or of its kingdom; a kingdom hold by an officer of the kingdom (a parent kingdom's
     * officers included); a parent hold only by an officer of a kingdom above the game's own; an admin
     * hold by an admin only. The owner never releases their own hold.
     */
    public static function canRelease(array $row, array $viewer): bool
    {
        if (($row['hold_by'] ?? null) === null || (int) ($viewer['uid'] ?? 0) <= 0) {
            return false;
        }
        if (!empty($viewer['is_admin'])) {
            return true;
        }
        $scopePark    = (int) ($row['scope_park_id'] ?? 0);
        $scopeKingdom = (int) ($row['scope_kingdom_id'] ?? 0);
        $parks        = array_map('intval', $viewer['officer_park_ids'] ?? []);
        $kingdoms     = array_map('intval', $viewer['officer_kingdom_ids'] ?? []);
        $level        = (string) ($row['hold_level'] ?? '');
        if ($level === 'park') {
            return ($scopePark > 0 && in_array($scopePark, $parks, true)) || ($scopeKingdom > 0 && in_array($scopeKingdom, $kingdoms, true));
        }
        if ($level === 'kingdom') {
            return $scopeKingdom > 0 && in_array($scopeKingdom, $kingdoms, true);
        }
        if ($level === 'parent') {
            $via = array_map('intval', $viewer['officer_via_parent_kingdom_ids'] ?? []);
            return $scopeKingdom > 0 && in_array($scopeKingdom, $via, true);
        }
        return false;
    }

    /** Officer of the row's scope who may unshare it, or who may release its hold, or an admin (README 5.7). */
    public function canModerate(int $uid, array $row): bool
    {
        $viewer = $this->viewer($uid);
        return self::holdLevelFor($row, $viewer) !== null || self::canRelease($row, $viewer);
    }

    /** The reason text for unshare and remove: trimmed, 1 to reason_chars characters, else a per-field error envelope. */
    private function reasonProblem(string $reason): ?array
    {
        $len = mb_strlen($reason);
        if ($len < 1 || $len > (int) BattleGameCatalog::LIMITS['reason_chars']) {
            return ['Status' => 1, 'Error' => 'Please fix the highlighted fields.', 'Errors' => ['reason' => 'Say why, for the owner (up to ' . (int) BattleGameCatalog::LIMITS['reason_chars'] . ' characters).']];
        }
        return null;
    }

    /**
     * Take a shared game back to private and hold it there: officers of its scope (and admins) with a
     * reason the owner will read. Clears the share link, and while the hold stands the owner cannot
     * share it or link it again (README D6, D7). The scope snapshot stays, so release knows whose hold it is.
     *
     * @return array Status, Visibility ('private'), GameStatus ('active') | Errors['reason'] | 3 not allowed
     */
    public function unshare(int $gameId, int $uid, string $reason, string $subject = 'game'): array
    {
        if (!self::enabled() || !in_array($subject, ['game', 'field'], true)) {
            return $this->fail('Not available.');
        }
        if ($subject === 'field') {
            return (new BattleGameField())->unshare($gameId, $uid, $reason);
        }
        $viewer = $this->viewer($uid);
        $row    = $this->getRow($gameId);
        // An admin's authority reaches shared (non-private) games only; a private game looks missing to them.
        $adminReach = !empty($viewer['is_admin']) && $row !== null && $row['status'] === 'active' && $row['visibility'] !== 'private';
        if ($uid <= 0 || $row === null || !(self::canView($row, $viewer) || $adminReach || $this->mayReadHeld($row, $viewer))) {
            return $this->notFound();
        }
        if ($row['hold_by'] !== null && $row['status'] === 'active') {
            return $this->fail('This game is already unshared.');
        }
        if (self::holdLevelFor($row, $viewer) === null) {
            return $this->denied("You can't unshare this game.");
        }
        $reason = BattleGameCatalog::cleanLine($reason);
        if (($bad = $this->reasonProblem($reason)) !== null) {
            return $bad;
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not unshare the game.');
        }
        $locked = $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . (int) $gameId . ' FOR UPDATE');
        if ($locked === null || $locked['status'] !== 'active') {
            return $this->abortWith($this->notFound());
        }
        // The row may have been unshared, or moved, since the first look: decide again on the locked row.
        $level = self::holdLevelFor($locked, $viewer);
        if ($level === null) {
            return $this->abortWith($this->denied("You can't unshare this game."));
        }
        if ($locked['hold_by'] !== null) {
            return $this->abortWith($this->fail('This game is already unshared.'));
        }
        if (!$this->exec(
            'UPDATE ' . DB_PREFIX . 'battlegame SET visibility = \'private\', share_slug = NULL, hold_by = ' . (int) $uid . ', hold_at = ' . self::nowSql()
            . ', hold_reason = \'' . $this->esc($reason) . '\', hold_level = \'' . $this->esc($level) . '\' WHERE battlegame_id = ' . (int) $gameId
        )
            || !$this->logActivity('game', $gameId, $uid, 'unshare', $reason)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not unshare the game.');
        }
        return $this->ok(['Visibility' => 'private', 'GameStatus' => 'active']);
    }

    /**
     * Clear a hold. The game stays private; the owner decides whether to share it again. Needs
     * canRelease, not canView: the row is private now and its officers can no longer see it that way.
     *
     * @return array Status, Visibility ('private'), GameStatus
     */
    public function release(int $gameId, int $uid, string $subject = 'game'): array
    {
        if (!self::enabled() || !in_array($subject, ['game', 'field'], true)) {
            return $this->fail('Not available.');
        }
        if ($subject === 'field') {
            return (new BattleGameField())->release($gameId, $uid);
        }
        $viewer = $this->viewer($uid);
        $row    = $this->getRow($gameId);
        if ($uid <= 0 || $row === null || $row['status'] !== 'active' || !self::canRelease($row, $viewer)) {
            return $this->notFound();
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not release the game.');
        }
        $locked = $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . (int) $gameId . ' FOR UPDATE');
        if ($locked === null || $locked['status'] !== 'active' || !self::canRelease($locked, $viewer)) {
            return $this->abortWith($this->notFound());
        }
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame SET hold_by = NULL, hold_at = NULL, hold_reason = NULL, hold_level = NULL WHERE battlegame_id = ' . (int) $gameId)
            || !$this->logActivity('game', $gameId, $uid, 'release', null)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not release the game.');
        }
        return $this->ok(['Visibility' => (string) $locked['visibility'], 'GameStatus' => 'active']);
    }

    /**
     * Admin only: take an active game out of the library for everyone but admins (the owner too).
     * The share link is cleared. A copy's lineage root is recounted (removed copies do not count).
     *
     * @return array Status, Visibility, GameStatus ('removed')
     */
    public function remove(int $gameId, int $uid, string $reason, string $subject = 'game'): array
    {
        if (!self::enabled() || !in_array($subject, ['game', 'field'], true)) {
            return $this->fail('Not available.');
        }
        if ($subject === 'field') {
            return (new BattleGameField())->remove($gameId, $uid, $reason);
        }
        $viewer = $this->viewer($uid);
        $row    = $this->getRow($gameId);
        if ($uid <= 0 || $row === null || !(!empty($viewer['is_admin']) || self::canView($row, $viewer))) {
            return $this->notFound();
        }
        if (empty($viewer['is_admin'])) {
            return $this->denied("You can't remove this game.");
        }
        $reason = BattleGameCatalog::cleanLine($reason);
        if (($bad = $this->reasonProblem($reason)) !== null) {
            return $bad;
        }
        if ($row['status'] !== 'active') {
            return $this->fail('Only active games can be removed.');
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not remove the game.');
        }
        if (($lock = $this->lockRootThenRow($gameId, $row)) === null || $lock['status'] !== 'active') {
            return $this->abortWith($this->fail('Only active games can be removed.'));
        }
        $locked = $lock;
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame SET status = \'removed\', share_slug = NULL WHERE battlegame_id = ' . (int) $gameId)
            || ($locked['root_id'] !== null && !$this->recountCopies((int) $locked['root_id']))
            || !$this->logActivity('game', $gameId, $uid, 'remove', $reason)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not remove the game.');
        }
        return $this->ok(['Visibility' => (string) $row['visibility'], 'GameStatus' => 'removed']);
    }

    /**
     * Admin only: bring a removed game back (its visibility and any hold are as they were; the share
     * link stays off). Recounts the lineage root.
     *
     * @return array Status, Visibility, GameStatus ('active')
     */
    public function restore(int $gameId, int $uid, string $subject = 'game'): array
    {
        if (!self::enabled() || !in_array($subject, ['game', 'field'], true)) {
            return $this->fail('Not available.');
        }
        if ($subject === 'field') {
            return (new BattleGameField())->restore($gameId, $uid);
        }
        $viewer = $this->viewer($uid);
        $row    = $this->getRow($gameId);
        if ($uid <= 0 || $row === null || !(!empty($viewer['is_admin']) || self::canView($row, $viewer))) {
            return $this->notFound();
        }
        if (empty($viewer['is_admin'])) {
            return $this->denied("You can't restore this game.");
        }
        if ($row['status'] !== 'removed') {
            return $this->fail('Only removed games can be restored.');
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not restore the game.');
        }
        if (($lock = $this->lockRootThenRow($gameId, $row)) === null || $lock['status'] !== 'removed') {
            return $this->abortWith($this->fail('Only removed games can be restored.'));
        }
        $locked = $lock;
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame SET status = \'active\' WHERE battlegame_id = ' . (int) $gameId)
            || ($locked['root_id'] !== null && !$this->recountCopies((int) $locked['root_id']))
            || !$this->logActivity('game', $gameId, $uid, 'restore', null)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not restore the game.');
        }
        return $this->ok(['Visibility' => (string) $row['visibility'], 'GameStatus' => 'active']);
    }

    /** @var array<string, true> admin reads already written down by this instance (one entry per request and subject) */
    private array $adminReadsLogged = [];

    /**
     * Write an `admin_read` entry when an ORK admin reads a game or field that is not active (removed or deleted, private ones
     * included) and is not theirs to manage: the accepted exception to "an admin never opens a private game" (review gatekeeper-10)
     * is always on the record. Outside any transaction; a failed write never blocks the read.
     */
    public function recordAdminRead(string $subject, int $id, array $row, array $viewer, bool $manages): void
    {
        if (empty($viewer['is_admin']) || ($row['status'] ?? 'active') === 'active' || $manages || $id <= 0) {
            return;
        }
        $key = $subject . '|' . $id . '|' . (int) $viewer['uid'];
        if (isset($this->adminReadsLogged[$key])) {
            return;
        }
        $this->adminReadsLogged[$key] = true;
        $this->logActivity($subject === 'field' ? 'field' : 'game', $id, (int) $viewer['uid'], 'admin_read', (string) ($row['status'] ?? '') . ', ' . (string) ($row['visibility'] ?? ''));
    }

    /**
     * May this viewer switch off the share link of a row they do not keep (review gatekeeper-07)? The row is active and its link
     * is on; the viewer is signed in, not read-only and does not manage it (keepers use their own switch); and they are an ORK
     * admin, or an officer of its keeper: for a player's game or field, of the player's home park (or that park's kingdom, or
     * the player's kingdom); for a park's, of the park or its kingdom; for a kingdom's, of that kingdom. Only the link goes: the
     * visibility, the content and any hold stay as they are. Works for game and field rows alike (both carry owner_type/owner_id).
     */
    public function linkOffReach(array $row, array $viewer): bool
    {
        if (($row['status'] ?? '') !== 'active' || ($row['share_slug'] ?? null) === null || (string) $row['share_slug'] === ''
            || (int) ($viewer['uid'] ?? 0) <= 0 || !empty($viewer['read_only']) || self::manages($row, $viewer)) {
            return false;
        }
        if (!empty($viewer['is_admin'])) {
            return true;
        }
        [$type, $id] = self::ownerRef($row);
        if ($id <= 0) {
            return false;
        }
        $park = 0;
        $kingdoms = [];
        if ($type === 'player') {
            $home = $this->fetchRow('SELECT m.park_id, m.kingdom_id, p.kingdom_id AS park_kingdom_id FROM ' . DB_PREFIX . 'mundane m
                LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = m.park_id WHERE m.mundane_id = ' . (int) $id);
            $park = (int) ($home['park_id'] ?? 0);
            $kingdoms = [(int) ($home['kingdom_id'] ?? 0), (int) ($home['park_kingdom_id'] ?? 0)];
        } elseif ($type === 'park') {
            $park = $id;
            $kingdoms = [$this->parkKingdom($id)];
        } elseif ($type === 'kingdom') {
            $kingdoms = [$id];
        }
        $ints = static fn ($l): array => array_map('intval', (array) $l);
        if ($park > 0 && (in_array($park, $ints($viewer['officer_park_ids'] ?? []), true) || in_array($park, $ints($viewer['manage_park_ids'] ?? []), true))) {
            return true;
        }
        foreach ($kingdoms as $k) {
            if ($k > 0 && in_array($k, $ints($viewer['officer_kingdom_ids'] ?? []), true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Switch off the share link of a game someone else keeps (review gatekeeper-07): an officer of its keeper or an ORK admin
     * (linkOffReach), with a reason the keeper reads in the history. Never turns a link on and changes nothing else: no hold,
     * so the keeper may make a new link. Logged as `mod_link_off`.
     *
     * @return array Status, Slug (null) | Errors['reason'] | 3 not allowed
     */
    public function linkOff(int $gameId, int $uid, string $reason, string $subject = 'game'): array
    {
        if (!self::enabled() || !in_array($subject, ['game', 'field'], true)) {
            return $this->fail('Not available.');
        }
        if ($subject === 'field') {
            return (new BattleGameField())->linkOff($gameId, $uid, $reason);
        }
        $viewer = $this->viewer($uid);
        $row    = $this->getRow($gameId);
        // The caller reached the game through its link; a row they cannot see that way is answered as missing.
        if ($uid <= 0 || $row === null || $row['status'] !== 'active') {
            return $this->notFound();
        }
        if (!$this->linkOffReach($row, $viewer)) {
            if (!self::canView($row, $viewer)) {
                return $this->notFound();
            }
            return $row['share_slug'] === null ? $this->ok(['Slug' => null]) : $this->denied("You can't turn off this game's link.");
        }
        $reason = BattleGameCatalog::cleanLine($reason);
        if (($bad = $this->reasonProblem($reason)) !== null) {
            return $bad;
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not turn off the link.');
        }
        $locked = $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . (int) $gameId . ' FOR UPDATE');
        if ($locked === null || $locked['status'] !== 'active') {
            return $this->abortWith($this->notFound());
        }
        if ($locked['share_slug'] === null) {
            return $this->abortWith($this->ok(['Slug' => null]));
        }
        if (!$this->linkOffReach($locked, $viewer)) {
            return $this->abortWith($this->denied("You can't turn off this game's link."));
        }
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame SET share_slug = NULL WHERE battlegame_id = ' . (int) $gameId)
            || !$this->logActivity('game', $gameId, $uid, 'mod_link_off', $reason)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not turn off the link.');
        }
        return $this->ok(['Slug' => null]);
    }

    /**
     * Sharing and moderation history, newest first. For the owner, admins, anyone who may moderate the
     * game and anyone who may release its hold. A game that is not active shows its history to admins only.
     * A `copy` entry keeps its "from #id" only when the caller may see that source.
     *
     * @return array Status, Rows [{action, detail, at, by: {id, persona}}]
     */
    public function activity(int $gameId, int $uid, string $subject = 'game'): array
    {
        if (!self::enabled() || !in_array($subject, ['game', 'field'], true)) {
            return $this->fail('Not available.');
        }
        if ($subject === 'field') {
            return (new BattleGameField())->activity($gameId, $uid);
        }
        $viewer = $this->viewer($uid);
        $row    = $this->getRow($gameId);
        if ($uid <= 0 || $row === null) {
            return $this->notFound();
        }
        $allowed = !empty($viewer['is_admin'])
            || ($row['status'] === 'active' && (self::isOwnerOf($row, $viewer) || self::holdLevelFor($row, $viewer) !== null || self::canRelease($row, $viewer)));
        if (!$allowed) {
            return $this->notFound();
        }
        $rows = $this->fetchAll(
            'SELECT a.action, a.detail, a.created_at, a.mundane_id, m.persona FROM ' . DB_PREFIX . 'battlegame_activity a
             LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = a.mundane_id
             WHERE a.subject_type = \'game\' AND a.subject_id = ' . (int) $gameId . '
             ORDER BY a.created_at DESC, a.activity_id DESC LIMIT 100'
        );
        $out = [];
        foreach ($rows as $r) {
            $detail = $r['detail'] === null ? null : (string) $r['detail'];
            if ($r['action'] === 'copy' && $detail !== null && preg_match('/^from #(\d+)$/', $detail, $m)) {
                $src = $this->getRow((int) $m[1]);
                if ($src === null || !self::canView($src, $viewer)) {
                    $detail = null;
                }
            }
            $entry = [
                'action' => (string) $r['action'],
                'detail' => $detail,
                'at'     => (string) $r['created_at'],
                'by'     => ['id' => (int) $r['mundane_id'], 'persona' => (string) ($r['persona'] ?? '')],
            ];
            if ($r['action'] === 'transfer') {
                // The new keeper's current name, read now ("Moved to Rivermoor"); null when they are gone.
                $label = null;
                if ($detail !== null && preg_match('/-> (player|park|kingdom) #(\d+)$/', $detail, $m)) {
                    $name = $this->ownerLabel(['owner_type' => $m[1], 'owner_id' => (int) $m[2], 'owner_mundane_id' => 0]);   // legacy owner (a dummy author for the label)
                    $label = $name !== '' ? $name : null;
                }
                $entry['to_label'] = $label;
            }
            $out[] = $entry;
        }
        return $this->ok(['Rows' => $out]);
    }

    // -----------------------------------------------------------------------
    // Credit consent (review gatekeeper-18): a credited player confirms or removes their credit
    // -----------------------------------------------------------------------

    /**
     * Confirm every pending credit naming $uid on this game: the person saving or copying it credits themselves freely. Runs inside
     * the caller's transaction. True when there is nothing to do.
     */
    private function confirmOwnCredits(int $gameId, int $uid): bool
    {
        if ($uid <= 0 || !$this->creditConfirmColumn()) {
            return true;
        }
        return $this->exec('UPDATE ' . DB_PREFIX . 'battlegame_credit SET confirmed_at = ' . self::nowSql()
            . ' WHERE battlegame_id = ' . (int) $gameId . ' AND mundane_id = ' . (int) $uid . ' AND confirmed_at IS NULL');
    }

    /** credit_id => confirmed (bool) for a game's credits that name a player. Every credit reads as confirmed before the migration. */
    private function creditConsent(int $gameId): array
    {
        $out = [];
        $col = $this->creditConfirmColumn() ? 'confirmed_at' : 'NOW()';
        foreach ($this->fetchAll('SELECT credit_id, ' . $col . ' AS confirmed_at FROM ' . DB_PREFIX . 'battlegame_credit WHERE battlegame_id = ' . (int) $gameId . ' AND mundane_id IS NOT NULL') as $r) {
            $out[(int) $r['credit_id']] = $r['confirmed_at'] !== null;
        }
        return $out;
    }

    /**
     * Pure: the credits a viewer may see. Each credit gains `pending` (names a player who has not confirmed) and `is_me` (names
     * the viewer). Keepers ($canSeePending) see every credit; the credited player sees their own; everyone else sees a
     * player-naming credit only once that player has confirmed it.
     *
     * @param array<int, bool> $consent credit_id => confirmed
     */
    public static function creditsForViewer(array $credits, array $consent, int $uid, bool $canSeePending): array
    {
        $out = [];
        foreach ($credits as $c) {
            $mid     = isset($c['mundane_id']) && $c['mundane_id'] !== null ? (int) $c['mundane_id'] : 0;
            $pending = $mid > 0 && !($consent[(int) ($c['id'] ?? 0)] ?? false);
            $isMe    = $mid > 0 && $uid > 0 && $mid === $uid;
            if ($pending && !$canSeePending && !$isMe) {
                continue;
            }
            $out[] = $c + ['pending' => $pending, 'is_me' => $isMe];
        }
        return $out;
    }

    /** SQL: credit alias $a is public (names no player, or its player confirmed it). */
    private function creditPublicSql(string $a = 'x'): string
    {
        $this->checkAlias($a);
        return $this->creditConfirmColumn() ? '(' . $a . '.mundane_id IS NULL OR ' . $a . '.confirmed_at IS NOT NULL)' : '1 = 1';
    }

    /**
     * Credits naming the caller that wait for their answer, newest game first, on games that still exist (any visibility: the
     * credited player learns the title of a private game that names them, and nothing else of it).
     *
     * @return array Status, Rows [{credit_id, game_id, title, role, viewable}]
     */
    public function creditsWaiting(int $uid): array
    {
        if (!self::enabled()) {
            return $this->fail('Not available.');
        }
        if ($uid <= 0) {
            return $this->denied('Sign in to see your credits.');
        }
        if (!$this->creditConfirmColumn()) {
            return $this->ok(['Rows' => []]);
        }
        $viewer = $this->viewer($uid);
        $rows   = $this->fetchAll(
            'SELECT c.credit_id, c.role, g.* FROM ' . DB_PREFIX . 'battlegame_credit c
             JOIN ' . DB_PREFIX . 'battlegame g ON g.battlegame_id = c.battlegame_id
             WHERE c.mundane_id = ' . (int) $uid . ' AND c.confirmed_at IS NULL AND g.status = \'active\'
             ORDER BY g.updated_at DESC, c.credit_id DESC LIMIT 50'
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'credit_id' => (int) $r['credit_id'],
                'game_id'   => (int) $r['battlegame_id'],
                'title'     => (string) $r['title'],
                'role'      => (string) $r['role'],
                'viewable'  => self::canView($r, $viewer),
            ];
        }
        return $this->ok(['Rows' => $out]);
    }

    /** The credit row naming $uid, with its game's status, or null (any other credit looks missing). */
    private function ownCredit(int $creditId, int $uid): ?array
    {
        if ($creditId <= 0 || $uid <= 0) {
            return null;
        }
        return $this->fetchRow(
            'SELECT c.credit_id, c.battlegame_id, c.role, c.mundane_id, ' . ($this->creditConfirmColumn() ? 'c.confirmed_at' : 'NOW() AS confirmed_at') . ', g.status
             FROM ' . DB_PREFIX . 'battlegame_credit c JOIN ' . DB_PREFIX . 'battlegame g ON g.battlegame_id = c.battlegame_id
             WHERE c.credit_id = ' . (int) $creditId . ' AND c.mundane_id = ' . (int) $uid . ' AND g.status <> \'deleted\''
        );
    }

    /**
     * The credited player says yes: their name shows on the game from now on. Only the player the credit names; a read-only account
     * may not. Logged in the game's history.
     *
     * @return array Status, CreditId, GameId
     */
    public function confirmCredit(int $creditId, int $uid): array
    {
        if (!self::enabled() || !$this->creditConfirmColumn()) {
            return $this->fail('Not available.');
        }
        $viewer = $this->viewer($uid);
        if ($viewer['uid'] <= 0) {
            return $this->denied('Sign in to confirm a credit.');
        }
        if ($viewer['read_only']) {
            return $this->denied("Your account can't confirm credits right now.");
        }
        $c = $this->ownCredit($creditId, $uid);
        if ($c === null || $c['status'] !== 'active') {
            return $this->fail('Credit not found.');
        }
        if ($c['confirmed_at'] !== null) {
            return $this->ok(['CreditId' => (int) $creditId, 'GameId' => (int) $c['battlegame_id']]);
        }
        $gid = (int) $c['battlegame_id'];
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not confirm the credit.');
        }
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame_credit SET confirmed_at = ' . self::nowSql()
                . ' WHERE credit_id = ' . (int) $creditId . ' AND mundane_id = ' . (int) $uid . ' AND confirmed_at IS NULL')
            || !$this->logActivity('game', $gid, $uid, 'credit_confirm', (string) $c['role'])
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not confirm the credit.');
        }
        return $this->ok(['CreditId' => (int) $creditId, 'GameId' => $gid]);
    }

    /**
     * The credited player takes their name off a game, at any time (pending or confirmed, any visibility, read-only accounts too).
     * The game's rev moves on, so an editor open with the old credit list is refused as stale instead of putting it back.
     *
     * @return array Status, CreditId, GameId
     */
    public function removeCredit(int $creditId, int $uid): array
    {
        if (!self::enabled()) {
            return $this->fail('Not available.');
        }
        if ($uid <= 0) {
            return $this->denied('Sign in to remove a credit.');
        }
        $c = $this->ownCredit($creditId, $uid);
        if ($c === null) {
            return $this->fail('Credit not found.');
        }
        $gid = (int) $c['battlegame_id'];
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not remove the credit.');
        }
        if ($this->fetchRow('SELECT battlegame_id FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . $gid . ' FOR UPDATE') === null) {
            return $this->abortWith($this->fail('Credit not found.'));
        }
        if (!$this->exec('DELETE FROM ' . DB_PREFIX . 'battlegame_credit WHERE credit_id = ' . (int) $creditId . ' AND mundane_id = ' . (int) $uid)
            || !$this->exec('UPDATE ' . DB_PREFIX . 'battlegame SET rev = rev + 1 WHERE battlegame_id = ' . $gid)
            || !$this->logActivity('game', $gid, $uid, 'credit_remove', (string) $c['role'])
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not remove the credit.');
        }
        return $this->ok(['CreditId' => (int) $creditId, 'GameId' => $gid]);
    }

    // -----------------------------------------------------------------------
    // Sharing (phase 2): visibility, share link, slug access
    // -----------------------------------------------------------------------

    private const HOLD_COPY_MESSAGE = "This game is on hold. It can't be copied until the hold is released.";
    private const HOLD_TRANSFER_MESSAGE = "This game is on hold. It can't change hands until the hold is released.";
    private const HOLD_MESSAGE = "An officer has unshared this game. It can't be shared again until they release it.";

    /** 16 random lowercase letters and digits. */
    private function newSlug(): string
    {
        $chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $out = '';
        for ($i = 0; $i < 16; $i++) {
            $out .= $chars[random_int(0, 35)];
        }
        return $out;
    }

    /** The raw row a share link names, or null. The slug must be 16 lowercase letters and digits. No visibility check. */
    public function getBySlug(string $slug): ?array
    {
        if (!preg_match('/^[a-z0-9]{16}$/', $slug)) {
            return null;
        }
        return $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame WHERE share_slug = \'' . $this->esc($slug) . '\'');
    }

    /** The names of a player's home park and kingdom ('' when none), for the share panel's labels. */
    public function homeNames(int $uid): array
    {
        $r = $this->fetchRow(
            'SELECT p.name AS park, k.name AS kingdom FROM ' . DB_PREFIX . 'mundane m
             LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = m.park_id
             LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = m.kingdom_id
             WHERE m.mundane_id = ' . (int) $uid
        );
        return ['park' => (string) ($r['park'] ?? ''), 'kingdom' => (string) ($r['kingdom'] ?? '')];
    }

    /** A park's name, or null when it does not exist. */
    public function parkName(int $parkId): ?string
    {
        $r = $this->fetchRow('SELECT name FROM ' . DB_PREFIX . 'park WHERE park_id = ' . (int) $parkId);
        return $r === null ? null : (string) $r['name'];
    }

    /** A kingdom's name, or null when it does not exist. */
    public function kingdomName(int $kingdomId): ?string
    {
        $r = $this->fetchRow('SELECT name FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . (int) $kingdomId);
        return $r === null ? null : (string) $r['name'];
    }

    /** Kingdoms whose parent is $kingdomId (its direct principalities). */
    public function principalitiesOf(int $kingdomId): array
    {
        $out = [];
        foreach ($this->fetchAll('SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE parent_kingdom_id = ' . (int) $kingdomId) as $r) {
            if ((int) $r['kingdom_id'] > 0) {
                $out[] = (int) $r['kingdom_id'];
            }
        }
        return $out;
    }

    /** "Only you", "Shared with <park>", "Shared in <kingdom>" or "Everyone" for a raw row. */
    public function scopeLabel(array $row): string
    {
        switch ((string) $row['visibility']) {
            case 'public':
                return 'Everyone';
            case 'park':
                $r = $this->fetchRow('SELECT name FROM ' . DB_PREFIX . 'park WHERE park_id = ' . (int) $row['scope_park_id']);
                return 'Shared with ' . ($r !== null && (string) $r['name'] !== '' ? (string) $r['name'] : 'a park');
            case 'kingdom':
                $r = $this->fetchRow('SELECT name FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . (int) $row['scope_kingdom_id']);
                return 'Shared in ' . ($r !== null && (string) $r['name'] !== '' ? (string) $r['name'] : 'a kingdom');
            default:
                [$type] = self::ownerRef($row);
                if ($type === 'park' || $type === 'kingdom') {
                    $name = $this->ownerLabel($row);
                    return 'Only officers of ' . ($name !== '' ? $name : 'the ' . $type);
                }
                return 'Only you';
        }
    }

    /**
     * Pure: the share panel's radio buttons for an owner type, in VISIBILITIES order (S7). A kingdom's game has no "park"
     * option. `enabled` says whether the choice can be made now (a player needs a home park or kingdom; an org's names must exist).
     *
     * @return list<array{key: string, label: string, enabled: bool}>
     */
    public static function visibilityOptions(string $ownerType, string $ownerLabel, string $parkName, string $kingdomName, bool $hasPark, bool $hasKingdom): array
    {
        $paren = static fn (string $n): string => $n !== '' ? ' (' . $n . ')' : '';
        if ($ownerType === 'park') {
            return [
                ['key' => 'private', 'label' => 'Officers of ' . ($ownerLabel !== '' ? $ownerLabel : 'this park'), 'enabled' => true],
                ['key' => 'park', 'label' => $ownerLabel !== '' ? $ownerLabel : 'This park', 'enabled' => $hasPark],
                ['key' => 'kingdom', 'label' => $kingdomName !== '' ? $kingdomName : 'The kingdom', 'enabled' => $hasKingdom],
                ['key' => 'public', 'label' => 'Everyone', 'enabled' => true],
            ];
        }
        if ($ownerType === 'kingdom') {
            return [
                ['key' => 'private', 'label' => 'Officers of ' . ($ownerLabel !== '' ? $ownerLabel : 'this kingdom'), 'enabled' => true],
                ['key' => 'kingdom', 'label' => $ownerLabel !== '' ? $ownerLabel : 'This kingdom', 'enabled' => $hasKingdom],
                ['key' => 'public', 'label' => 'Everyone', 'enabled' => true],
            ];
        }
        return [
            ['key' => 'private', 'label' => 'Only me', 'enabled' => true],
            ['key' => 'park', 'label' => 'My park' . $paren($parkName), 'enabled' => $hasPark],
            ['key' => 'kingdom', 'label' => 'My kingdom' . $paren($kingdomName), 'enabled' => $hasKingdom],
            ['key' => 'public', 'label' => 'Everyone', 'enabled' => true],
        ];
    }

    /**
     * The share panel's choices for a game the caller keeps: the owner's own names for a park or kingdom, the caller's home for a
     * player's game. $owner is get()'s `owner` payload {type, id, label}.
     *
     * @return list<array{key: string, label: string, enabled: bool}>
     */
    public function shareOptions(array $owner, int $uid): array
    {
        $type  = (string) ($owner['type'] ?? 'player');
        $id    = (int) ($owner['id'] ?? 0);
        $label = (string) ($owner['label'] ?? '');
        if ($type === 'park') {
            $kid = $this->parkKingdom($id);
            return self::visibilityOptions('park', $label, $label, (string) ($this->kingdomName($kid) ?? ''), $this->parkName($id) !== null, $kid > 0);
        }
        if ($type === 'kingdom') {
            return self::visibilityOptions('kingdom', $label, '', $label, false, $this->kingdomName($id) !== null);
        }
        $viewer = $this->viewer($uid);
        $names  = $this->homeNames($uid);
        return self::visibilityOptions('player', $label, $names['park'], $names['kingdom'], $viewer['park_id'] > 0, $viewer['kingdom_id'] > 0);
    }

    /** The kingdom a park belongs to now (0 when the park is gone or has none). */
    private function parkKingdom(int $parkId): int
    {
        $r = $this->fetchRow('SELECT kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = ' . (int) $parkId);
        return $r === null ? 0 : (int) $r['kingdom_id'];
    }

    /**
     * The rules text is all a share link asks a person to write, so it is language-checked when a link is made and on every save
     * while the link is live. profanityErrors() covers short text only. Returns [errorKey => message].
     */
    private static function linkedRulesErrors(array $doc): array
    {
        return (new ProfanityFilter())->firstMatch((string) ($doc['core']['rules_md'] ?? '')) === null
            ? [] : ['core.rules_md' => ProfanityFilter::ERROR_MESSAGE];
    }

    /** The game as the share and profanity checks read it: core and every list, typed. */
    private function documentFor(int $gameId): array
    {
        $row = $this->getRow($gameId);
        return ['core' => $row === null ? [] : $this->typedCore($row)] + $this->loadChildren($gameId);
    }

    /**
     * The checks every step above "private" needs: the share list (the shorter link list for a share link), then profanity.
     * Returns an envelope to hand back, or null when the game may be shared.
     */
    private function shareRefusal(int $gameId, bool $linkOnly = false): ?array
    {
        $doc      = $this->documentFor($gameId);
        $problems = $linkOnly ? self::linkProblems($doc) : self::shareProblems($doc);
        if ($problems) {
            return $this->fail($linkOnly ? 'Add these before making a link:' : 'Add these before sharing:') + ['Problems' => $problems];
        }
        $bad = self::profanityErrors($doc);
        if ($linkOnly) {
            $bad += self::linkedRulesErrors($doc);
        }
        if ($bad) {
            return $this->fail(ProfanityFilter::ERROR_MESSAGE) + ['Errors' => $bad];
        }
        // Layout text (names, labels, element names and notes) was not checked while the game was a private draft.
        return (new BattleGameLayout())->textsRefusal($gameId);
    }

    /**
     * Resolve the row and check the caller owns it and may edit. Returns [row, viewer, null] or [null, null, envelope].
     */
    private function ownedForSharing(int $gameId, int $uid): array
    {
        $row    = $this->getRow($gameId);
        $viewer = $this->viewer($uid);
        if ($row === null || !self::canView($row, $viewer)) {
            return [null, null, $this->notFound()];
        }
        if (!self::canEdit($row, $viewer)) {
            return [null, null, $this->denied(self::ownerRef($row)[0] === 'player' ? 'Only the owner can change who sees this game.' : "Only the game's keepers can change who sees it.")];
        }
        return [$row, $viewer, null];
    }

    /**
     * [scope_park_id, scope_kingdom_id] for sharing this owner's game at this level, or a refusal envelope (S7). A player's game
     * takes the acting viewer's home (the viewer is the owner); a park's game its park and that park's kingdom now; a kingdom's
     * game only the kingdom, and a kingdom cannot share with "a park".
     *
     * @return array{0: int, 1: int}|array
     */
    private function shareScope(string $ownerType, int $ownerId, array $viewer, string $visibility): array
    {
        if ($ownerType === 'kingdom') {
            if ($visibility === 'park') {
                return $this->fail("A kingdom's game can be shared with the kingdom or everyone.");
            }
            if ($this->kingdomName($ownerId) === null && $visibility === 'kingdom') {
                return $this->fail('This kingdom could not be found.');
            }
            return BattleGameField::scopeFor('kingdom', $ownerId, 0, 0, $visibility);
        }
        if ($ownerType === 'park') {
            if (($visibility === 'park' || $visibility === 'kingdom') && $this->parkName($ownerId) === null) {
                return $this->fail('This park could not be found.');
            }
            return BattleGameField::scopeFor('park', $ownerId, $ownerId, $this->parkKingdom($ownerId), $visibility);
        }
        if ($visibility === 'park' && (int) $viewer['park_id'] <= 0) {
            return $this->fail('You need a home park to share with your park.');
        }
        if ($visibility === 'kingdom' && (int) $viewer['kingdom_id'] <= 0) {
            return $this->fail('You need a home kingdom to share with your kingdom.');
        }
        return BattleGameField::scopeFor('player', $ownerId, (int) $viewer['park_id'], (int) $viewer['kingdom_id'], $visibility);
    }

    /**
     * Change who can see a game. Sharing above private needs the README 6 items and passes the profanity
     * check; the scope (park and kingdom) is snapshotted from the owner's home at that moment.
     *
     * @return array Status, Visibility, ScopeLabel | Problems | Errors
     */
    public function setVisibility(int $gameId, int $uid, string $visibility): array
    {
        if (!self::enabled()) {
            return $this->fail('Not available.');
        }
        [$row, $viewer, $refused] = $this->ownedForSharing($gameId, $uid);
        if ($refused !== null) {
            return $refused;
        }
        if (!isset(BattleGameCatalog::VISIBILITIES[$visibility])) {
            return $this->fail('Pick who can see this game.');
        }
        $old = (string) $row['visibility'];
        if ($visibility === $old) {
            return $this->ok(['Visibility' => $old, 'ScopeLabel' => $this->scopeLabel($row)]);
        }
        $raising = $visibility !== 'private';
        if ($raising && $row['hold_by'] !== null) {
            return $this->denied(self::HOLD_MESSAGE);
        }
        [$ownerType, $ownerId] = self::ownerRef($row);
        $scope = [0, 0];
        if ($raising) {
            // The scope is the keeper's, not the actor's: a park's game is shared with that park, a player's with their home (S7).
            $scope = $this->shareScope($ownerType, $ownerId, $viewer, $visibility);
            if (isset($scope['Status'])) {
                return $scope;
            }
        }
        if ($raising && ($refusal = $this->shareRefusal($gameId)) !== null) {
            return $refusal;
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not change who can see this game.');
        }
        $locked = $this->fetchRow('SELECT status, hold_by, owner_type, owner_id, owner_mundane_id FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . (int) $gameId . ' FOR UPDATE');   // legacy owner: the manages() re-check below
        if ($locked === null || $locked['status'] !== 'active') {
            return $this->abortWith($this->notFound());
        }
        // A transfer may have run since the first read: decide again on the locked owner.
        if (self::ownerRef($locked) !== [$ownerType, $ownerId] || !self::manages($locked, $viewer)) {
            return $this->abortWith(self::canView($locked + $row, $viewer) ? $this->fail('This game changed. Reload and try again.') : $this->notFound());
        }
        if ($raising && $locked['hold_by'] !== null) {
            return $this->abortWith($this->denied(self::HOLD_MESSAGE));
        }
        $set = ['visibility = \'' . $this->esc($visibility) . '\''];
        if ($raising) {
            $set[] = 'scope_park_id = ' . (int) $scope[0];
            $set[] = 'scope_kingdom_id = ' . (int) $scope[1];
            $set[] = 'published_at = COALESCE(published_at, ' . self::nowSql() . ')';
        }
        // updated_at is left alone: sharing is not a content edit.
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame SET ' . implode(', ', $set) . ' WHERE battlegame_id = ' . (int) $gameId)
            || !$this->logActivity('game', $gameId, $uid, 'visibility', $old . ' -> ' . $visibility)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not change who can see this game.');
        }
        return $this->ok(['Visibility' => $visibility, 'ScopeLabel' => $this->scopeLabel($this->getRow($gameId) ?? $row)]);
    }

    /**
     * Switch the share link on, off, or make a new one. $mode is on | off | regenerate.
     *
     * @return array Status, Slug (null when off)
     */
    public function setShareLink(int $gameId, int $uid, string $mode): array
    {
        if (!self::enabled()) {
            return $this->fail('Not available.');
        }
        [$row, $viewer, $refused] = $this->ownedForSharing($gameId, $uid);
        if ($refused !== null) {
            return $refused;
        }
        if (!in_array($mode, ['on', 'off', 'regenerate'], true)) {
            return $this->fail('Pick on, off or a new link.');
        }
        $current = $row['share_slug'] === null ? null : (string) $row['share_slug'];
        if ($mode === 'regenerate' && $current === null) {
            $mode = 'on'; // nothing to replace: this is turning the link on
        }
        if ($mode === 'off' && $current === null) {
            return $this->ok(['Slug' => null]);
        }
        if ($mode === 'on' && $current !== null) {
            if ($row['hold_by'] !== null) {
                return $this->denied(self::HOLD_MESSAGE);
            }
            return $this->ok(['Slug' => $current]);
        }
        if ($mode !== 'off') {
            if ($row['hold_by'] !== null) {
                return $this->denied(self::HOLD_MESSAGE);
            }
            if (($refusal = $this->shareRefusal($gameId, true)) !== null) {
                return $refusal;
            }
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not change the share link.');
        }
        $locked = $this->fetchRow('SELECT status, hold_by, owner_type, owner_id, owner_mundane_id FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . (int) $gameId . ' FOR UPDATE');   // legacy owner: the manages() re-check below
        if ($locked === null || $locked['status'] !== 'active') {
            return $this->abortWith($this->notFound());
        }
        if (!self::manages($locked, $viewer)) {
            return $this->abortWith(self::canView($locked + $row, $viewer) ? $this->denied("Only the game's keepers can change who sees it.") : $this->notFound());
        }
        if ($mode !== 'off' && $locked['hold_by'] !== null) {
            return $this->abortWith($this->denied(self::HOLD_MESSAGE));
        }
        $slug = null;
        if ($mode !== 'off') {
            for ($i = 0; $i < 5 && $slug === null; $i++) {
                $try = $this->newSlug();
                if ($this->fetchRow('SELECT 1 AS x FROM ' . DB_PREFIX . 'battlegame WHERE share_slug = \'' . $try . '\'') === null) {
                    $slug = $try;
                }
            }
            if ($slug === null) {
                return $this->abort('Could not make a link. Try again.');
            }
        }
        $action = $mode === 'off' ? 'link_off' : ($mode === 'on' ? 'link_on' : 'link_regen');
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame SET share_slug = ' . ($slug === null ? 'NULL' : '\'' . $slug . '\'') . ' WHERE battlegame_id = ' . (int) $gameId)
            || !$this->logActivity('game', $gameId, $uid, $action, null)
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not change the share link.');
        }
        return $this->ok(['Slug' => $slug]);
    }

    // -----------------------------------------------------------------------
    // Transfer (phase 11, S8)
    // -----------------------------------------------------------------------

    /**
     * Hand a game to another keeper: a player to a park or kingdom they officer (the hand-over), an org game to the acting
     * officer themselves (never to someone else: they have not agreed), or an org game to another org within the actor's
     * authority. Never player to player (one owner; others copy). A held game cannot move. Lineage, credits, the link, counts and
     * updated_at are untouched; the author never changes. One transaction.
     *
     * @return array Status, Owner {type, id, label, persona}, Visibility
     */
    public function transfer(int $gameId, int $uid, string $ownerType, int $ownerId): array
    {
        if (!self::enabled() || !self::orgGamesEnabled()) {
            return $this->fail('Not available.');
        }
        $viewer = $this->viewer($uid);
        $row    = $this->getRow($gameId);
        if ($uid <= 0 || $row === null || !self::canView($row, $viewer)) {
            return $this->notFound();
        }
        if (!self::canEdit($row, $viewer)) {
            return $this->denied("You can't move this game.");
        }
        if ($row['hold_by'] !== null) {
            return $this->denied(self::HOLD_TRANSFER_MESSAGE);
        }
        if (!isset(BattleGameCatalog::OWNER_TYPES[$ownerType])) {
            return $this->fail('Pick who should keep this game.');
        }
        if ($ownerType === 'player') {
            if ($ownerId === 0) {
                $ownerId = $uid;   // "Me": the page posts 0, as create and copy accept (resolveOwner), review 11 I-1
            }
            if ($ownerId !== $uid) {
                return $this->denied('You can only take a game over yourself.');
            }
        } elseif (!$this->ownerAllowed($uid, $ownerType, $ownerId)) {
            return $this->denied("You can't move games to that " . $ownerType . '.');
        }
        $current = self::ownerRef($row);
        if ($current === [$ownerType, $ownerId]) {
            return $this->fail('It already belongs there.');
        }
        if ($current[0] === 'player' && $ownerType === 'player') {
            return $this->denied('A game has one keeper. Others can copy it.');
        }
        if (($refusal = $this->ownerLimitRefusal($ownerType, $ownerId)) !== null) {
            return $refusal;
        }
        $visibility = (string) $row['visibility'];
        $scope      = [0, 0];
        if ($visibility !== 'private') {
            if ($ownerType === 'kingdom' && $visibility === 'park') {
                $visibility = 'kingdom';   // a kingdom cannot share with "a park"
            }
            if ($ownerType === 'player') {
                if ($visibility === 'park' && (int) $viewer['park_id'] <= 0) {
                    return $this->fail('You need a home park to keep this game shared with a park. Change who can see it first.');
                }
                if (($visibility === 'kingdom') && (int) $viewer['kingdom_id'] <= 0) {
                    return $this->fail('You need a home kingdom to keep this game shared with a kingdom. Change who can see it first.');
                }
            }
            $scope = $this->shareScope($ownerType, $ownerId, $viewer, $visibility);
            if (isset($scope['Status'])) {
                return $scope;
            }
        }
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not move the game.');
        }
        $locked = $this->fetchRow('SELECT * FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . (int) $gameId . ' FOR UPDATE');
        if ($locked === null || $locked['status'] !== 'active') {
            return $this->abortWith($this->notFound());
        }
        // The game may have moved, been shared differently or been held since the first look: decide again on the locked row.
        if (!self::manages($locked, $viewer)) {
            return $this->abortWith(self::canView($locked, $viewer) ? $this->denied("You can't move this game.") : $this->notFound());
        }
        if ($locked['hold_by'] !== null) {
            return $this->abortWith($this->denied(self::HOLD_TRANSFER_MESSAGE));
        }
        if (self::ownerRef($locked) !== $current || (string) $locked['visibility'] !== (string) $row['visibility']) {
            return $this->abortWith($this->fail('This game changed. Reload and try again.'));
        }
        $set = ['owner_type = \'' . $this->esc($ownerType) . '\'', 'owner_id = ' . (int) $ownerId];
        $forced = $visibility !== (string) $row['visibility'];
        if ($forced) {
            $set[] = 'visibility = \'' . $this->esc($visibility) . '\'';
        }
        if ($visibility !== 'private') {
            $set[] = 'scope_park_id = ' . (int) $scope[0];
            $set[] = 'scope_kingdom_id = ' . (int) $scope[1];
        }
        // updated_at, share_slug and published_at stay: a transfer is not a content edit.
        $ok = $this->exec('UPDATE ' . DB_PREFIX . 'battlegame SET ' . implode(', ', $set) . ' WHERE battlegame_id = ' . (int) $gameId);
        if ($ok && $ownerType === 'player') {
            // The new keeper's own bookmark of it is meaningless now (a player-owner cannot save their own game).
            $ok = $this->exec('DELETE FROM ' . DB_PREFIX . 'battlegame_save WHERE mundane_id = ' . (int) $ownerId . ' AND battlegame_id = ' . (int) $gameId)
                && $this->recountSaves($gameId);
        }
        $ok = $ok
            && $this->logActivity('game', $gameId, $uid, 'transfer', $current[0] . ' #' . $current[1] . ' -> ' . $ownerType . ' #' . $ownerId)
            && (!$forced || $this->logActivity('game', $gameId, $uid, 'visibility', (string) $row['visibility'] . ' -> ' . $visibility))
            && $this->exec('COMMIT');
        if (!$ok) {
            return $this->abort('Could not move the game.');
        }
        $fresh = $this->getRow($gameId) ?? $row;
        return $this->ok(['Owner' => $this->ownerPayload($fresh), 'Visibility' => (string) $fresh['visibility']]);
    }

    // -----------------------------------------------------------------------
    // Library search (phase 2)
    // -----------------------------------------------------------------------

    /** Adds `site_rules` [{rule, layouts}] to each card: one query for the page's ids (spec 12.4 rule 3). */
    public function decorateCards(array $rows): array
    {
        $ids = array_values(array_filter(array_map(static fn ($r) => (int) ($r['id'] ?? 0), $rows)));
        $by  = [];
        if ($ids) {
            foreach ($this->fetchAll('SELECT battlegame_id, rule, layouts FROM ' . DB_PREFIX . 'battlegame_site_rule WHERE battlegame_id IN (' . implode(',', $ids) . ') ORDER BY rule') as $r) {
                $by[(int) $r['battlegame_id']][] = ['rule' => (string) $r['rule'], 'layouts' => (int) $r['layouts']];
            }
        }
        foreach ($rows as $i => $r) {
            $rows[$i]['site_rules'] = $by[(int) ($r['id'] ?? 0)] ?? [];
        }
        return $rows;
    }

    /** The "My constraints" switches: which column and values each one needs. */
    private function switchPredicates(array $f, bool $includeUnset): array
    {
        $col = static function (string $c, array $values) use ($includeUnset): string {
            $in = "g.$c IN ('" . implode("','", $values) . "')";
            return $includeUnset ? "($in OR g.$c = 'unset')" : $in;
        };
        $out = [];
        if ($f['no_archery']) {
            $out[] = $col('projectiles', ['none', 'allowed']);
        }
        if ($f['nothing_thrown']) {
            $out[] = $col('projectiles', ['none', 'allowed']);
            $out[] = $col('spell_balls', ['none', 'allowed']);
        }
        if ($f['no_siege']) {
            $out[] = $col('siege', ['none', 'allowed']);
        }
        if ($f['no_casters']) {
            $out[] = $col('magic', ['none', 'allowed']);
        }
        if ($f['wants_archery']) {
            $out[] = $col('projectiles', ['required', 'allowed']);
        }
        if ($f['nothing_staked']) {
            $out[] = $includeUnset ? '(g.anchored_props = 0 OR g.anchored_props IS NULL)' : 'g.anchored_props = 0';
        }
        // Two yes/no flags (review game-wright-09): "Suitable for youth" keeps games that say yes (and, with "include games
        // that don't say", games that do not say). A game marked "not for youth" is never kept.
        $flag = static fn (string $c): string => $includeUnset ? "(g.$c = 1 OR g.$c IS NULL)" : "g.$c = 1";
        if ($f['youth']) {
            $out[] = $flag('youth_ok');
        }
        if ($f['newcomer']) {
            $out[] = $flag('newcomer_ok');
        }
        return $out;
    }

    private static function anySwitch(array $f): bool
    {
        foreach (['no_archery', 'nothing_thrown', 'no_siege', 'no_casters', 'wants_archery', 'nothing_staked', 'youth', 'newcomer'] as $n) {
            if ($f[$n]) {
                return true;
            }
        }
        // The three limits drop games that do not say as well.
        return ($f['complexity_max'] ?? null) !== null || ($f['intensity_max'] ?? null) !== null || ($f['max_minutes'] ?? null) !== null;
    }

    /** A quoted, escaped SQL list of catalogue keys (already whitelisted by normalizeFilters). */
    private function inList(array $keys): string
    {
        return implode(', ', array_map(fn ($k) => '\'' . $this->esc($k) . '\'', $keys));
    }

    /** The WHERE of a library search (without the word WHERE). $f is a normalised filter array. */
    private function searchWhere(array $viewer, array $f, bool $includeUnset): string
    {
        $p   = DB_PREFIX;
        $uid = (int) ($viewer['uid'] ?? 0);
        $w   = ['g.status = \'active\'', $this->visibleWhere($viewer, 'g')];
        if ($f['scope'] === 'removed') {
            // Admins only, and the one place a removed game is listed: no visibility rule, nothing else.
            $w = !empty($viewer['is_admin']) && $uid > 0 ? ['g.status = \'removed\''] : ['0 = 1'];
        }
        if ($f['scope'] === 'held') {
            // Admins only: games held at admin level, so the release has a page to live on (review I2). They are
            // private by now, so there is no visibility rule here; the admin reads exactly these through mayReadHeld.
            $w = !empty($viewer['is_admin']) && $uid > 0
                ? ['g.status = \'active\'', 'g.hold_by IS NOT NULL', 'g.hold_level = \'admin\'']
                : ['0 = 1'];
        }

        switch ($f['scope']) {
            case 'mine':
                $w[] = $this->personalOwnerSql($uid, 'g');
                break;
            case 'ours':
                // Games kept by a park or kingdom the viewer manages (the viewer's own player games are "mine").
                $w[] = $this->orgOwnerSql($viewer, 'g') ?? '0 = 1';
                break;
            case 'saved':
                // Bookmarks of games the viewer can still see; the save row stays while a game is hidden.
                $w[] = $uid > 0
                    ? 'EXISTS (SELECT 1 FROM ' . $p . 'battlegame_save sv WHERE sv.battlegame_id = g.battlegame_id AND sv.mundane_id = ' . $uid . ')'
                    : '0 = 1';
                break;
            case 'park':
                $park = $f['scope_park_id'] ?: (int) ($viewer['park_id'] ?? 0);
                // Shared with the park, or kept by it (its private games reach only the people visibleWhere lets through).
                $w[]  = $park > 0 ? '((g.scope_park_id = ' . $park . ' AND g.visibility <> \'private\') OR (g.owner_type = \'park\' AND g.owner_id = ' . $park . '))' : '0 = 1';
                break;
            case 'kingdom':
                $ks = $f['scope_kingdom_id'] ? array_merge([$f['scope_kingdom_id']], $this->principalitiesOf((int) $f['scope_kingdom_id'])) : array_values(array_filter(array_map('intval', $viewer['kingdom_match_ids'] ?? []), static fn ($i) => $i > 0));
                $w[] = $ks ? '((g.scope_kingdom_id IN (' . implode(',', $ks) . ') AND g.visibility <> \'private\') OR (g.owner_type = \'kingdom\' AND g.owner_id IN (' . implode(',', $ks) . ')))' : '0 = 1';
                break;
            case 'public':
                $w[] = 'g.visibility = \'public\'';
                break;
        }

        if ($f['owner_type'] !== null) {
            $w[] = 'g.owner_type = \'' . ($f['owner_type'] === 'kingdom' ? 'kingdom' : 'park') . '\' AND g.owner_id = ' . (int) $f['owner_id'];
        }
        if ($f['q'] !== '') {
            $ft = self::fulltextQuery($f['q']);
            $w[] = $ft !== null
                ? 'MATCH(g.title, g.aliases, g.summary) AGAINST (\'' . $this->esc($ft) . '\' IN BOOLEAN MODE)'
                : 'g.title LIKE \'' . $this->esc(addcslashes($f['q'], '%_\\')) . '%\'';
        }
        if ($f['purpose']) {
            $w[] = 'EXISTS (SELECT 1 FROM ' . $p . 'battlegame_purpose x WHERE x.battlegame_id = g.battlegame_id AND x.purpose IN (' . $this->inList($f['purpose']) . '))';
        }
        foreach ($f['tag'] as $tag) {
            $w[] = 'EXISTS (SELECT 1 FROM ' . $p . 'battlegame_tag x WHERE x.battlegame_id = g.battlegame_id AND x.tag = \'' . $this->esc($tag) . '\')';
        }
        if ($f['players'] !== null) {
            $n   = (int) $f['players'];
            $c   = '(g.total_min IS NULL OR g.total_min <= ' . $n . ') AND (g.total_max IS NULL OR g.total_max >= ' . $n . ')';
            $w[] = $includeUnset ? $c : $c . ' AND NOT (g.total_min IS NULL AND g.total_max IS NULL)';
        }
        foreach (array_keys(self::FILTER_ENUMS) as $key) {
            if ($f[$key] !== null) {
                $w[] = 'g.' . $key . ' = \'' . $this->esc($f[$key]) . '\'';
            }
        }
        if ($f['mode']) {
            $w[] = 'EXISTS (SELECT 1 FROM ' . $p . 'battlegame_mode x WHERE x.battlegame_id = g.battlegame_id AND x.mode IN (' . $this->inList($f['mode']) . '))';
        }
        if ($f['mode_group']) {
            $hasMode = fn (array $modes): string => 'EXISTS (SELECT 1 FROM ' . $p . 'battlegame_mode x WHERE x.battlegame_id = g.battlegame_id AND x.mode IN (' . $this->inList($modes) . '))';
            $parts = [];
            foreach ($f['mode_group'] as $grp) {
                if ($grp === 'full_magic') {
                    // Full class, or a scenario or quest that says casters are allowed (a quest's mode names its shape, not its magic rule).
                    $parts[] = '(' . $hasMode(['full_class']) . ' OR (' . $hasMode(self::QUEST_MODES) . " AND g.magic IN ('allowed', 'required')))";
                } elseif ($grp === 'classes_no_casters') {
                    $parts[] = '(' . $hasMode(['full_class_no_magic']) . ' OR (' . $hasMode(self::QUEST_MODES) . " AND g.magic = 'none' AND g.classes_mode <> 'none'))";
                } else {
                    $parts[] = $hasMode(array_values(array_unique(BattleGameCatalog::MODE_GROUPS[$grp]['modes'])));
                }
            }
            $w[] = '(' . implode(' OR ', $parts) . ')';
        }
        foreach ($this->switchPredicates($f, $includeUnset) as $pred) {
            $w[] = $pred;
        }
        if (!empty($f['hide_modifiers'])) {
            $w[] = 'g.is_modifier = 0';
        }
        // A game that does not say is left out unless "include games that don't say" is on (and counted for the link that turns it on).
        foreach (['complexity_max' => 'complexity', 'intensity_max' => 'intensity'] as $key => $col) {
            if ($f[$key] !== null) {
                $w[] = $includeUnset ? '(g.' . $col . ' IS NULL OR g.' . $col . ' <= ' . (int) $f[$key] . ')' : 'g.' . $col . ' IS NOT NULL AND g.' . $col . ' <= ' . (int) $f[$key];
            }
        }
        if ($f['reeves'] !== null) {
            $w[] = '(g.reeves_min IS NULL OR g.reeves_min <= ' . (int) $f['reeves'] . ')';
        }
        if ($f['max_minutes'] !== null) {
            // Same sum the suggestions panel ranks by: the game's length plus its setup.
            $sum = '(COALESCE(g.duration_min, 0) + COALESCE(g.setup_minutes, 0)) <= ' . (int) $f['max_minutes'];
            $w[] = $includeUnset ? '(g.duration_min IS NULL OR ' . $sum . ')' : 'g.duration_min IS NOT NULL AND ' . $sum;
        }
        if ($f['credit'] !== '') {
            $w[] = 'EXISTS (SELECT 1 FROM ' . $p . 'battlegame_credit x WHERE x.battlegame_id = g.battlegame_id AND ' . $this->creditPublicSql('x') . ' AND x.person_name LIKE \'%' . $this->esc(addcslashes($f['credit'], '%_\\')) . '%\')';
        }
        if ($f['credit_id'] !== null) {
            $w[] = 'EXISTS (SELECT 1 FROM ' . $p . 'battlegame_credit x WHERE x.battlegame_id = g.battlegame_id AND x.mundane_id = ' . (int) $f['credit_id'] . ' AND ' . $this->creditPublicSql('x') . ')';
        }
        if ($f['objective']) {
            $w[] = 'EXISTS (SELECT 1 FROM ' . $p . 'battlegame_objective x WHERE x.battlegame_id = g.battlegame_id AND x.type IN (' . $this->inList($f['objective']) . '))';
        }
        if ($f['has_layout']) {
            $w[] = 'g.layout_count > 0';
        }
        if ($f['site_rule']) {
            $w[] = 'EXISTS (SELECT 1 FROM ' . $p . 'battlegame_site_rule sr WHERE sr.battlegame_id = g.battlegame_id AND sr.rule IN (' . $this->inList($f['site_rule']) . '))';
        }
        if ($f['class_id'] !== null) {
            $rule = $f['class_rule'] !== null ? ' AND x.rule = \'' . $this->esc($f['class_rule']) . '\'' : '';
            $w[]  = 'EXISTS (SELECT 1 FROM ' . $p . 'battlegame_restriction x WHERE x.battlegame_id = g.battlegame_id AND x.kind = \'class\' AND x.class_id = ' . (int) $f['class_id'] . $rule . ')';
        }
        return implode(' AND ', $w);
    }

    /**
     * The library query. $filters are raw or clean (normalizeFilters runs again, idempotently). When the
     * filters carry `page` or `per_page` those win; otherwise $offset and $limit are used.
     *
     * @return array Status, Rows (README 5.6 cards), Total, UnsetCount (int|null), Page, PerPage, Capped (bool: fit sort hit the candidate cap)
     */
    public function search(array $viewer, array $filters, int $offset = 0, int $limit = 25): array
    {
        if (!self::enabled()) {
            return $this->fail('Not available.');
        }
        $f   = self::normalizeFilters($filters);
        $max = (int) BattleGameCatalog::LIMITS['page_size_max'];
        if (isset($filters['page']) || isset($filters['per_page'])) {
            $limit  = $f['per_page'];
            $offset = ($f['page'] - 1) * $limit;
        } else {
            $limit  = max(1, min($limit, $max));
            $offset = max(0, $offset);
            $f['per_page'] = $limit;
            $f['page']     = intdiv($offset, $limit) + 1;
        }
        $uid   = (int) ($viewer['uid'] ?? 0);
        $from  = ' FROM ' . DB_PREFIX . 'battlegame g WHERE ';
        $where = $this->searchWhere($viewer, $f, $f['include_unset']);
        // The fit sort lists only its own ranked rows (the count below is replaced), so it needs the strict count only for the unset link.
        $needUnset = self::anySwitch($f) && !$f['include_unset'];
        $total = $f['sort'] === 'fit' && !$needUnset ? 0 : (int) ($this->fetchRow('SELECT COUNT(*) AS n' . $from . $where)['n'] ?? 0);

        $unset = null;
        if ($needUnset) {
            $with  = (int) ($this->fetchRow('SELECT COUNT(*) AS n' . $from . $this->searchWhere($viewer, $f, true))['n'] ?? 0);
            $unset = max(0, $with - $total);
        }

        $capped = false;
        if ($f['sort'] === 'fit') {
            $rows = $this->fitPage($viewer, $f, $where, $offset, $limit);
            // Only great and fits games are listed, so the count (and the pager) is the listed count.
            $total  = $rows['listed'];
            $capped = $rows['capped'];
        } else {
            $orders = [
                'title'  => 'g.title ASC, g.battlegame_id ASC',
                'copies' => 'g.copy_count DESC, g.updated_at DESC, g.battlegame_id DESC',
                'saves'  => 'g.save_count DESC, g.updated_at DESC, g.battlegame_id DESC',
            ];
            $order = $orders[$f['sort']] ?? 'g.updated_at DESC, g.battlegame_id DESC';
            $rows  = $this->fetchAll('SELECT g.*' . $from . $where . ' ORDER BY ' . $order . ' LIMIT ' . $offset . ', ' . $limit);
        }
        $cards = $this->decorateCards($this->cards($rows['rows'] ?? $rows, $uid));
        foreach ($cards as $i => $c) {
            if (isset($rows['rank'][$c['id']])) {
                $cards[$i] += $rows['rank'][$c['id']];
            }
        }
        return $this->ok(['Rows' => $cards, 'Total' => $total, 'UnsetCount' => $unset, 'Page' => $f['page'], 'PerPage' => $limit, 'Capped' => $capped]);
    }

    /**
     * "Best fit for N": up to the candidate cap of matching rows, ranked in PHP. Only great and fits
     * games are listed (a stretch is outside the range the player asked for), then, with "Include games
     * that don't say" on, the games with no player numbers. Returns the page's raw rows in order plus
     * each ranked one's tier, why and note.
     */
    private function fitPage(array $viewer, array $f, string $where, int $offset, int $limit): array
    {
        $cap  = (int) (BattleGameCatalog::LIMITS['suggest_candidates'] ?? 500);
        // Only the columns rank() reads; the full rows (eight Markdown columns) are loaded for the page alone.
        $rows = $this->fetchAll(
            'SELECT g.battlegame_id, g.title, g.total_min, g.total_max, g.players_min, g.players_ideal_min, g.players_ideal_max, g.count_basis,
                    g.team_structure, g.team_count_min, g.team_count_max, g.team_size_fixed, g.uneven_ok, g.reeves_min, g.duration_min,
                    g.setup_minutes, g.complexity, g.intensity, g.updated_at
             FROM ' . DB_PREFIX . 'battlegame g WHERE ' . $where
            // Games that don't say go last, so they never push a fitting game past the cap.
            . ' ORDER BY (g.total_min IS NULL AND g.total_max IS NULL) ASC, ' . self::fitHoldsSql((int) $f['players']) . 'g.updated_at DESC, g.battlegame_id DESC LIMIT ' . $cap
        );
        $capped = count($rows) >= $cap;
        if (!$rows) {
            return ['rows' => [], 'rank' => [], 'listed' => 0, 'capped' => false];
        }
        $ids   = array_map(static fn ($r) => (int) $r['battlegame_id'], $rows);
        $roles = [];
        foreach ($this->fetchAll('SELECT battlegame_id, count_mode, count_value, filled_by FROM ' . DB_PREFIX . 'battlegame_role WHERE battlegame_id IN (' . implode(',', $ids) . ')') as $r) {
            $roles[(int) $r['battlegame_id']][] = ['count_mode' => (string) $r['count_mode'], 'count_value' => $r['count_value'], 'filled_by' => (string) $r['filled_by']];
        }
        $input = [];
        foreach ($rows as $r) {
            $id      = (int) $r['battlegame_id'];
            $input[] = $r + ['id' => $id, 'roles' => $roles[$id] ?? []];
        }
        $ranked = BattleGameSuggest::rank($input, (int) $f['players'], []);
        $order  = array_merge($ranked['great'], $ranked['fits']);
        if ($f['include_unset']) {
            // rank() drops these; they carry no tier, so the card does not call them a fit.
            $order = array_merge($order, array_values(array_filter($input, static fn ($r) => BattleGameSuggest::tier($r, (int) $f['players']) === 'unknown')));
        }
        $page   = array_slice($order, $offset, $limit);
        $out    = ['rows' => [], 'rank' => [], 'listed' => count($order), 'capped' => $capped];
        if ($page) {
            $full = [];
            $pageIds = array_map(static fn ($r) => (int) $r['id'], $page);
            foreach ($this->fetchAll('SELECT g.* FROM ' . DB_PREFIX . 'battlegame g WHERE g.battlegame_id IN (' . implode(',', $pageIds) . ')') as $r) {
                $full[(int) $r['battlegame_id']] = $r;
            }
            foreach ($page as $r) {
                $id = (int) $r['id'];
                if (isset($full[$id])) {
                    $out['rows'][]  = $full[$id];
                    if (isset($r['tier'])) {
                        $out['rank'][$id] = ['tier' => $r['tier'], 'why' => $r['why'], 'note' => $r['note']];
                    }
                }
            }
        }
        return $out;
    }

    /** ORDER BY terms (with a trailing comma): the range holds $n, then the ideal range holds $n. suggestCandidates and fitPage cut their cap by these. */
    private static function fitHoldsSql(int $n): string
    {
        return '((g.total_min IS NULL OR g.total_min <= ' . $n . ') AND (g.total_max IS NULL OR g.total_max >= ' . $n . ')) DESC, '
            . '((g.players_ideal_min IS NOT NULL OR g.players_ideal_max IS NOT NULL) AND COALESCE(g.players_ideal_min, 0) <= ' . $n
            . ' AND COALESCE(g.players_ideal_max, 65535) >= ' . $n . ') DESC, ';
    }

    /** Tags of games the viewer can see that start with $prefix, most used first. */
    public function tagSuggest(array $viewer, string $prefix): array
    {
        if (!self::enabled()) {
            return $this->fail('Not available.');
        }
        $tag = BattleGameCatalog::normalizeTag($prefix);
        if ($tag === null) {
            return $this->ok(['Tags' => []]);
        }
        $rows = $this->fetchAll(
            'SELECT t.tag, COUNT(*) AS n FROM ' . DB_PREFIX . 'battlegame_tag t JOIN ' . DB_PREFIX . 'battlegame g ON g.battlegame_id = t.battlegame_id
             WHERE g.status = \'active\' AND ' . $this->visibleWhere($viewer, 'g') . ' AND t.tag LIKE \'' . $this->esc(addcslashes($tag, '%_\\')) . '%\'
             GROUP BY t.tag ORDER BY n DESC, t.tag ASC LIMIT ' . (int) BattleGameCatalog::LIMITS['tag_suggest']
        );
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['tag' => (string) $r['tag'], 'count' => (int) $r['n']];
        }
        return $this->ok(['Tags' => $out]);
    }

    // -----------------------------------------------------------------------
    // Attendance-aware suggestions (phase 8, spec 14)
    // -----------------------------------------------------------------------

    /** Site rule => the "My constraints" switch it implies (the rules a library search can check; "Match my field" uses the same map). */
    private const RULE_TO_SWITCH = ['no_projectiles' => 'no_archery', 'no_thrown' => 'nothing_thrown', 'no_siege' => 'no_siege', 'no_stakes' => 'nothing_staked'];

    /**
     * The headcount query, as written: distinct players signed in at this park on this day, not counting event sign-ins (event_id),
     * online sign-ins (online) or rows without a player. `casters` is the same set restricted to the classes in
     * BattleGameCatalog::CASTER_CLASS_NAMES. Public so a test can EXPLAIN exactly what runs: ork_attendance is large, and the
     * (park_id, date, mundane_id) index must serve it.
     */
    public static function headcountSql(int $parkId, string $date): string
    {
        $valid = BattleGamePlay::validDate($date);
        if ($valid === null) {
            throw new InvalidArgumentException('headcountSql needs a real Y-m-d date.');
        }
        $date  = $valid;
        $names = implode(', ', array_map(static fn ($n) => '\'' . str_replace(["'", '\\'], ["''", '\\\\'], strtolower($n)) . '\'', BattleGameCatalog::CASTER_CLASS_NAMES));
        return 'SELECT COUNT(DISTINCT a.mundane_id) AS n, COUNT(DISTINCT CASE WHEN LOWER(c.name) IN (' . $names . ') THEN a.mundane_id END) AS casters'
            . ' FROM ' . DB_PREFIX . 'attendance a LEFT JOIN ' . DB_PREFIX . 'class c ON c.class_id = a.class_id'
            . ' WHERE a.park_id = ' . (int) $parkId . ' AND a.date = \'' . $date . '\' AND a.event_id = 0 AND a.online = 0 AND a.mundane_id > 0';
    }

    /**
     * Today's headcount at a park: ['signed_in' => players, 'casters' => of them signed in as a class with spells]. Read-only; a count,
     * never a name. $date must be a valid Y-m-d.
     */
    public function headcount(int $parkId, string $date): array
    {
        if (BattleGamePlay::validDate($date) === null) {
            return ['signed_in' => 0, 'casters' => 0];
        }
        $r = $this->fetchRow(self::headcountSql($parkId, $date));
        return ['signed_in' => (int) ($r['n'] ?? 0), 'casters' => (int) ($r['casters'] ?? 0)];
    }

    /**
     * Players per class signed in (park days only): [{name, n}], biggest first. Names of classes, never of people. A player who signed in
     * under two classes is counted under each, so the sum can exceed `signed_in`; "casters" in headcount() counts a player once if any of
     * their rows is a caster class. Both are hints, not an audit (review phase 8 N3).
     */
    public function classTallies(int $parkId, string $date): array
    {
        $date = BattleGamePlay::validDate($date);
        if ($date === null) {
            return [];
        }
        $out = [];
        foreach ($this->fetchAll(
            'SELECT c.name, COUNT(DISTINCT a.mundane_id) AS n FROM ' . DB_PREFIX . 'attendance a JOIN ' . DB_PREFIX . 'class c ON c.class_id = a.class_id'
            . ' WHERE a.park_id = ' . (int) $parkId . ' AND a.date = \'' . $date . '\' AND a.event_id = 0 AND a.online = 0 AND a.mundane_id > 0'
            . ' GROUP BY a.class_id, c.name ORDER BY n DESC, c.name ASC'
        ) as $r) {
            $out[] = ['name' => (string) $r['name'], 'n' => (int) $r['n']];
        }
        return $out;
    }

    /**
     * The park's saved site rules, from the fields the viewer may see that are linked to the park (the field's park, or park-owned).
     * ['fields' => [{id, name}], 'rules' => [{rule, filter, label, on, source}]]. A hard rule is `on` when every such field has it;
     * `source` is "all of this park's fields" or the field's name when there is one. A rule on some fields only is listed with
     * on = false. With $fieldId (one of those fields) that field's rules are on and `source` is its name.
     */
    public function parkSiteRules(int $parkId, array $viewer, ?int $fieldId = null): array
    {
        $fields = [];
        foreach ($this->fetchAll(
            'SELECT f.field_id, f.name FROM ' . DB_PREFIX . 'battlegame_field f WHERE f.status = \'active\' AND (f.park_id = ' . (int) $parkId
            . ' OR (f.owner_type = \'park\' AND f.owner_id = ' . (int) $parkId . ')) AND ' . $this->fieldHelper()->visibleWhere($viewer, 'f') . ' ORDER BY f.name, f.field_id'
        ) as $r) {
            $fields[(int) $r['field_id']] = (string) $r['name'];
        }
        if (!$fields) {
            return ['fields' => [], 'rules' => []];
        }
        $has = [];
        foreach ($this->fetchAll(
            'SELECT field_id, rule FROM ' . DB_PREFIX . 'battlegame_field_rule WHERE field_id IN (' . implode(',', array_keys($fields)) . ') AND rule IN ('
            . implode(',', array_map(static fn ($k) => '\'' . $k . '\'', array_keys(self::RULE_TO_SWITCH))) . ')'
        ) as $r) {
            $has[(string) $r['rule']][(int) $r['field_id']] = true;
        }
        $pick = $fieldId !== null && isset($fields[$fieldId]) ? $fieldId : null;
        $rules = [];
        foreach (self::RULE_TO_SWITCH as $rule => $switch) {
            if (empty($has[$rule])) {
                continue;
            }
            if ($pick !== null) {
                $on     = isset($has[$rule][$pick]);
                $source = $fields[$pick];
            } elseif (count($has[$rule]) === count($fields)) {
                $on     = true;
                $source = count($fields) === 1 ? (string) reset($fields) : "all of this park's fields";
            } else {
                $on     = false;
                $source = 'some of this park\'s fields';
            }
            $rules[] = ['rule' => $rule, 'filter' => $switch, 'label' => BattleGameCatalog::SITE_RULES[$rule][0], 'on' => $on, 'source' => $source];
        }
        $list = [];
        foreach ($fields as $id => $name) {
            $list[] = ['id' => $id, 'name' => $name];
        }
        return ['fields' => $list, 'rules' => $rules];
    }

    /**
     * Whitelist and type the suggestion request (the Ajax layer passes $_POST). Unknown keys go; bad values take their default.
     *
     * @return array{park_id: int, date: ?string, n: ?int, reeves_in_count: bool, minutes: ?int, youth: bool, include_unset: bool, field_id: ?int,
     *               rules: list<string>, rules_touched: bool, modes: list<string>, mode_groups: list<string>, props: list<string>, purpose: list<string>}
     */
    public static function normalizeSuggest(array $raw): array
    {
        $flag = static fn ($v): bool => $v === true || $v === 1 || $v === '1' || $v === 'on' || $v === 'true';
        $rules = [];
        foreach (self::keyList($raw['rules'] ?? [], BattleGameCatalog::SITE_RULES) as $k) {
            if (isset(self::RULE_TO_SWITCH[$k])) {
                $rules[] = $k;
            }
        }
        return [
            'park_id'         => (int) (self::intIn($raw['park_id'] ?? null, 1, PHP_INT_MAX >> 32) ?? 0),
            'date'            => BattleGamePlay::validDate($raw['date'] ?? null),
            'n'               => self::intIn($raw['n'] ?? null, 1, (int) BattleGameCatalog::LIMITS['players_max']),
            'reeves_in_count' => $flag($raw['reeves_in_count'] ?? false),
            'minutes'         => self::intIn($raw['minutes'] ?? null, 1, (int) BattleGameCatalog::LIMITS['minutes_max']),
            'youth'           => $flag($raw['youth'] ?? false),
            'include_unset'   => $flag($raw['include_unset'] ?? false),
            'field_id'        => self::intIn($raw['field_id'] ?? null, 1, PHP_INT_MAX >> 32),
            'rules'           => $rules,
            'rules_touched'   => $flag($raw['rules_touched'] ?? false),
            'modes'           => self::keyList($raw['modes'] ?? [], BattleGameCatalog::MODES),
            'mode_groups'     => self::keyList($raw['mode_groups'] ?? [], BattleGameCatalog::MODE_GROUPS),
            'props'           => self::keyList($raw['props'] ?? [], BattleGameCatalog::PROP_KINDS),
            'purpose'         => self::keyList($raw['purpose'] ?? [], BattleGameCatalog::PURPOSES),
        ];
    }

    /**
     * Candidate games for a headcount: games the viewer may see that could plausibly fit $n (inside the stretch margin, plus one of slack
     * so float rounding never drops a borderline row), through the same filter SQL as the library, best fits first, at most
     * LIMITS['suggest_candidates']. The cap cuts the weakest rows, not the oldest: the order is this park's own games, this kingdom's own,
     * games whose range holds $n, games whose ideal range holds $n, then recency (review phase 8 I1).
     * With $reevesIn the headcount drops by each game's own reeves_min, so the high side of the window is per row. Returns ['rows' => raw rows with the columns rank() reads, 'unknown' => games that do not state a player count,
     * 'unset' => games a rule switch left out only because they do not say (null when no rule switch is on)].
     */
    public function suggestCandidates(array $viewer, int $n, array $f, bool $reevesIn, int $parkId = 0, int $kingdomId = 0): array
    {
        $cap   = (int) (BattleGameCatalog::LIMITS['suggest_candidates'] ?? 500);
        $pct   = (int) BattleGameCatalog::LIMITS['suggest_stretch_pct'];
        $min   = (int) BattleGameCatalog::LIMITS['suggest_stretch_min'];
        $slack = static fn (string $col): string => '(GREATEST(' . $min . ', CEIL(' . $col . ' * ' . $pct . ' / 100)) + 1)';
        // Sargable pre-filter: total_min <= n + max(min, ceil(total_min * pct / 100)) + 1 implies total_min <= floor((n + 1) / (1 - pct / 100)) + max(min, 2),
        // so an index on (status, total_min) can prune before the exact window runs.
        $ceil   = (int) floor(((int) $n + 1) / (1 - $pct / 100)) + max($min, 2);
        $window = '(g.total_min IS NOT NULL OR g.total_max IS NOT NULL)'
            . ' AND (g.total_min IS NULL OR g.total_min <= ' . $ceil . ')'
            . ' AND (g.total_min IS NULL OR g.total_min <= ' . (int) $n . ' + ' . $slack('g.total_min') . ')'
            . ' AND (g.total_max IS NULL OR g.total_max + ' . $slack('g.total_max') . ($reevesIn ? ' + COALESCE(g.reeves_min, 0)' : '') . ' >= ' . (int) $n . ')';
        $propSql = '';
        if (!empty($f['props'])) {
            // Only games whose required props are all of the kinds the park has.
            $propSql = ' AND NOT EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'battlegame_prop pr WHERE pr.battlegame_id = g.battlegame_id AND pr.required = 1 AND pr.kind NOT IN (' . $this->inList($f['props']) . '))';
        }
        $fitOrder = '';
        // The park's (kingdom's) own games come first (D102), then what is shared with them.
        if ($parkId > 0) {
            $fitOrder .= '(g.owner_type = \'park\' AND g.owner_id = ' . $parkId . ') DESC, ';
        }
        if ($kingdomId > 0) {
            $fitOrder .= '(g.owner_type = \'kingdom\' AND g.owner_id = ' . $kingdomId . ') DESC, ';
        }
        if ($parkId > 0) {
            $fitOrder .= '(g.visibility = \'park\' AND g.scope_park_id = ' . $parkId . ') DESC, ';
        }
        if ($kingdomId > 0) {
            $fitOrder .= '(g.visibility = \'kingdom\' AND g.scope_kingdom_id = ' . $kingdomId . ') DESC, ';
        }
        $fitOrder .= self::fitHoldsSql($n);
        $from  = ' FROM ' . DB_PREFIX . 'battlegame g WHERE ';
        // A modifier changes a base game; it is not something to play on its own.
        $base  = $this->searchWhere($viewer, $f, !empty($f['include_unset'])) . ' AND g.is_modifier = 0';
        $rows  = $this->fetchAll(
            'SELECT g.battlegame_id, g.title, g.total_min, g.total_max, g.players_min, g.players_ideal_min, g.players_ideal_max, g.count_basis,
                    g.team_structure, g.team_count_min, g.team_count_max, g.team_size_fixed, g.uneven_ok, g.reeves_min, g.duration_min,
                    g.setup_minutes, g.visibility, g.scope_park_id, g.scope_kingdom_id, g.owner_type, g.owner_id, g.updated_at,
                    EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'battlegame_tag stp WHERE stp.battlegame_id = g.battlegame_id AND stp.tag = \'staple\') AS is_staple' . $from . $base . ' AND ' . $window . $propSql
            . ' ORDER BY ' . $fitOrder . 'g.updated_at DESC, g.battlegame_id DESC LIMIT ' . $cap
        );
        foreach ($rows as $i => $r) {
            $rows[$i]['is_staple'] = (int) ($r['is_staple'] ?? 0) === 1;
        }
        // One pass for the three counts: games that do not say a count, and (with a rule switch on) the games it left out only for not saying.
        $needUnset = self::anySwitch($f) && empty($f['include_unset']);
        $loose = $needUnset ? $this->searchWhere($viewer, $f, true) . ' AND g.is_modifier = 0' : $base;
        $agg = $this->fetchRow(
            'SELECT SUM(CASE WHEN (' . $base . ') AND g.total_min IS NULL AND g.total_max IS NULL' . $propSql . ' THEN 1 ELSE 0 END) AS unknown_n,'
            . ' SUM(CASE WHEN (' . $base . ') AND (' . $window . ')' . $propSql . ' THEN 1 ELSE 0 END) AS got_n,'
            . ' SUM(CASE WHEN (' . $window . ')' . $propSql . ' THEN 1 ELSE 0 END) AS with_n'
            . $from . $loose
        ) ?? [];
        $unknown = (int) ($agg['unknown_n'] ?? 0);
        $unset = $needUnset ? max(0, (int) ($agg['with_n'] ?? 0) - (int) ($agg['got_n'] ?? 0)) : null;
        return ['rows' => $rows, 'unknown' => $unknown, 'unset' => $unset, 'capped' => count($rows) >= $cap];
    }

    /** The creative additions' client scripts for a page; [] when none is on or the frame is not there (README D61, D67). */
    private static function addonScripts(string $page): array
    {
        return class_exists('BattleGameFeatures', false) ? BattleGameFeatures::clientAddons($page) : [];
    }

    /**
     * Games ranked for today's headcount at a park. Read-only and permission-true: only games the viewer may view, only counts and
     * class names from attendance, never a person. $req is normalizeSuggest()'s output.
     *
     * @return array Status, Park, Count {signed_in, used}, ParkRules, Fields, ClassHint, ClassTallies, Tiers {great, fits, stretch, unknown_count, totals},
     *               UnsetCount, Capped, CanLog, Message | Status 1 (bad park or date)
     */
    public function suggest(array $viewer, array $req): array
    {
        if (!self::enabled()) {
            return $this->fail('Not available.');
        }
        $parkId = (int) $req['park_id'];
        $park   = $parkId > 0 ? $this->fetchRow('SELECT park_id, kingdom_id, name FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $parkId) : null;
        if ($park === null) {
            return $this->fail('Park not found.');
        }
        $date = $req['date'];
        if ($date === null) {
            return $this->fail('Pick a valid date.');
        }
        $uid = (int) ($viewer['uid'] ?? 0);
        $hc  = $this->headcount($parkId, $date);
        $used = $req['n'] ?? $hc['signed_in'];
        $site = $this->parkSiteRules($parkId, $viewer, $req['field_id']);
        $hint = null;
        if ($hc['signed_in'] > 0 && $hc['casters'] > 0) {
            $hint = ['casters' => $hc['casters'], 'total' => $hc['signed_in']];
        }
        $out = [
            'Park' => ['id' => $parkId, 'name' => (string) $park['name']], 'Count' => ['signed_in' => $hc['signed_in'], 'used' => $used],
            'ParkRules' => $site['rules'], 'Fields' => $site['fields'], 'ClassHint' => $hint, 'ClassTallies' => $this->classTallies($parkId, $date),
            'Tiers' => ['great' => [], 'fits' => [], 'stretch' => [], 'unknown_count' => 0, 'totals' => ['great' => 0, 'fits' => 0, 'stretch' => 0]],
            'UnsetCount' => null, 'Capped' => false, 'CanLog' => false, 'Message' => null,
            // Seam for creative additions (README D61): the scripts the panel loads, filled by BattleGameFeatures when it exists.
            'Addons' => self::addonScripts('suggest'),
        ];
        if ($uid > 0 && empty($viewer['read_only'])) {
            $out['CanLog'] = (new BattleGamePlay())->mayLogAt($uid, $parkId);
        }
        if ($used < 1) {
            $out['Message'] = 'Nobody is signed in yet. Enter how many are playing.';
            return $this->ok($out);
        }

        // Filters: the park's rules (the user's own choice once touched, else the defaults that are on), youth, modes, purposes.
        $chosen = $req['rules_touched'] ? $req['rules'] : array_values(array_map(static fn ($r) => $r['rule'], array_filter($site['rules'], static fn ($r) => $r['on'])));
        $raw = ['mode' => $req['modes'], 'mode_group' => $req['mode_groups'], 'purpose' => $req['purpose'], 'youth' => $req['youth'], 'include_unset' => $req['include_unset']];
        foreach ($chosen as $rule) {
            if (isset(self::RULE_TO_SWITCH[$rule])) {
                $raw[self::RULE_TO_SWITCH[$rule]] = true;
            }
        }
        $f = self::normalizeFilters($raw);
        $f['props'] = $req['props'];
        $cand = $this->suggestCandidates($viewer, $used, $f, $req['reeves_in_count'], $parkId, (int) $park['kingdom_id']);
        $out['Capped']     = $cand['capped'];
        $out['UnsetCount'] = $cand['unset'];

        $rows = [];
        if ($cand['rows']) {
            $ids = array_map(static fn ($r) => (int) $r['battlegame_id'], $cand['rows']);
            $in  = implode(',', $ids);
            $roles = [];
            foreach ($this->fetchAll('SELECT battlegame_id, count_mode, count_value, filled_by FROM ' . DB_PREFIX . 'battlegame_role WHERE battlegame_id IN (' . $in . ')') as $r) {
                $roles[(int) $r['battlegame_id']][] = ['count_mode' => (string) $r['count_mode'], 'count_value' => $r['count_value'], 'filled_by' => (string) $r['filled_by']];
            }
            $last = (new BattleGamePlay())->lastPlayedDays($parkId, $ids, $date);
            // A layout on one of this park's fields the viewer may see; the layout must be a layout of the candidate game itself.
            $onField = [];
            foreach ($this->fetchAll(
                'SELECT DISTINCT l.battlegame_id FROM ' . DB_PREFIX . 'battlegame_layout l JOIN ' . DB_PREFIX . 'battlegame_field f ON f.field_id = l.base_field_id'
                . ' WHERE l.battlegame_id IN (' . $in . ') AND f.status = \'active\' AND (f.park_id = ' . $parkId . ' OR (f.owner_type = \'park\' AND f.owner_id = ' . $parkId . '))'
                . ' AND ' . $this->fieldHelper()->visibleWhere($viewer, 'f')
            ) as $r) {
                $onField[(int) $r['battlegame_id']] = true;
            }
            foreach ($cand['rows'] as $r) {
                $id = (int) $r['battlegame_id'];
                $rows[] = $r + ['id' => $id, 'roles' => $roles[$id] ?? [], 'last_played_days' => $last[$id] ?? null, 'on_park_field' => isset($onField[$id])];
            }
        }
        $ranked = BattleGameSuggest::rank($rows, $used, [
            'park_id' => $parkId, 'kingdom_id' => (int) $park['kingdom_id'], 'reeves_in_count' => $req['reeves_in_count'], 'minutes' => $req['minutes'],
        ]);
        $show = (int) BattleGameCatalog::LIMITS['page_size'];
        $page = [];
        foreach (['great', 'fits', 'stretch'] as $tier) {
            $out['Tiers']['totals'][$tier] = count($ranked[$tier]);
            foreach (array_slice($ranked[$tier], 0, $show) as $r) {
                $page[(int) $r['id']] = $r;
            }
        }
        $full = [];
        if ($page) {
            foreach ($this->fetchAll('SELECT g.* FROM ' . DB_PREFIX . 'battlegame g WHERE g.battlegame_id IN (' . implode(',', array_keys($page)) . ')') as $r) {
                $full[(int) $r['battlegame_id']] = $r;
            }
        }
        $cards = [];
        foreach ($this->decorateCards($this->cards(array_values($full), $uid)) as $c) {
            $cards[$c['id']] = $c;
        }
        foreach (['great', 'fits', 'stretch'] as $tier) {
            foreach (array_slice($ranked[$tier], 0, $show) as $r) {
                $id = (int) $r['id'];
                if (!isset($cards[$id])) {
                    continue;
                }
                $out['Tiers'][$tier][] = $cards[$id] + [
                    'tier' => $tier, 'why' => $r['why'], 'note' => $r['note'], 'score' => $r['score'], 'last_played' => $r['last_played'],
                    'on_park_field' => (bool) $r['on_park_field'],
                ];
            }
        }
        $out['Tiers']['unknown_count'] = $cand['unknown'];
        return $this->ok($out);
    }

    // -----------------------------------------------------------------------
    // Starter games (review game-wright-20): tools/battlegame/import-starter-games.php
    // -----------------------------------------------------------------------

    /**
     * Import one Amtgard standard game into the library: public, origin amtgard_standard and kept by nobody (owner_type 'player',
     * owner_id 0, owner_mundane_id 0, so no one manages it and only admin moderation reaches it). Idempotent: a game with the
     * same title and origin that nobody owns is brought up to date (core fields, and `$map` when the game has no map at all;
     * teams, objectives, props and zones are never touched), and skipped when nothing differs. One that is not active is skipped,
     * so a removed starter game is never brought back. Only the CLI importer or an ORK admin may call it. Credits must not name players (a starter game has no author).
     * No author caps apply. The actor is recorded in the activity log ('create' or 'update', 'amtgard_standard import').
     * `$map` is {name, grid, layers} whose team_id, objective_id and zone_id are the keys of the game's own children.
     *
     * @return array Status, Id, Skipped, Updated, MapNote (why the file's map was left out, or null)
     *               | Errors (validation, share problems, a credited player or a bad map)
     */
    public function importStandard(array $doc, int $actorUid = 0, ?array $map = null): array
    {
        if (!self::enabled()) {
            return $this->fail('Not available.');
        }
        if (PHP_SAPI !== 'cli' && !$this->isOrkAdmin($actorUid)) {
            return $this->denied('Only an ORK admin can import starter games.');
        }
        [$clean, $errors] = $this->checkStandard($doc, $map);
        if ($errors) {
            return $this->formErrors($errors);
        }
        // A named lock serialises importers (no row lock: a FOR UPDATE on the unindexed title would lock the whole table).
        $lock = $this->fetchRow('SELECT GET_LOCK(\'bgl_starter_import\', 10) AS got');
        if ((int) ($lock['got'] ?? 0) !== 1) {
            return $this->fail('Another import is running. Try again.');
        }
        try {
            $have = $this->findStandard((string) $clean['core']['title']);
            if ($have === null) {
                return $this->insertStandard($clean, $actorUid, $map);
            }
            $id = (int) $have['battlegame_id'];
            if ((string) $have['status'] !== 'active') {
                return $this->ok(['Id' => $id, 'Skipped' => true, 'Updated' => false, 'MapNote' => null]);
            }
            return $this->updateStandard($id, $clean, $actorUid, $map);
        } finally {
            $this->fetchRow('SELECT RELEASE_LOCK(\'bgl_starter_import\') AS released');
        }
    }

    /**
     * What importStandard would do with this game, reading only (the importer's --dry-run). Same callers, same refusals.
     *
     * @return array Status, Action ('create'|'update'|'skip'), Id (0 for create), Removed, AddMap, MapNote | Errors
     */
    public function previewStandard(array $doc, int $actorUid = 0, ?array $map = null): array
    {
        if (!self::enabled()) {
            return $this->fail('Not available.');
        }
        if (PHP_SAPI !== 'cli' && !$this->isOrkAdmin($actorUid)) {
            return $this->denied('Only an ORK admin can import starter games.');
        }
        [$clean, $errors] = $this->checkStandard($doc, $map);
        if ($errors) {
            return $this->formErrors($errors);
        }
        $out  = ['Action' => 'create', 'Id' => 0, 'Removed' => false, 'AddMap' => $map !== null, 'MapNote' => null];
        $have = $this->findStandard((string) $clean['core']['title']);
        if ($have === null) {
            return $this->ok($out);
        }
        $out = ['Action' => 'skip', 'Id' => (int) $have['battlegame_id'], 'AddMap' => false] + $out;
        if ((string) $have['status'] !== 'active') {
            return $this->ok(['Removed' => true] + $out);
        }
        // The same test as the UPDATE's ROW_COUNT(): exact, so a change of case alone counts.
        $same = [];
        foreach ($this->coreAssignments($clean['core']) as $col => $value) {
            $bin    = is_string($clean['core'][$col] ?? null) ? 'BINARY ' : '';
            $same[] = $bin . '`' . $col . '` <=> ' . $bin . $value;
        }
        $changed = $this->fetchRow(
            'SELECT 1 AS x FROM ' . DB_PREFIX . 'battlegame WHERE battlegame_id = ' . $out['Id'] . ' AND ' . implode(' AND ', $same)
        ) === null;
        if ($map !== null) {
            $state          = (new BattleGameLayout())->starterMapState($out['Id'], $clean);
            $out['AddMap']  = $state === 'add';
            $out['MapNote'] = self::starterMapNote($state);
        }
        if ($changed || $out['AddMap']) {
            $out['Action'] = 'update';
        }
        return $this->ok($out);
    }

    /** The file's game, validated as the importer needs it: [clean document, errors by field]. */
    private function checkStandard(array $doc, ?array $map): array
    {
        $doc['core'] = (is_array($doc['core'] ?? null) ? $doc['core'] : []);
        $doc['core']['origin_kind'] = 'amtgard_standard';
        $v      = BattleGameCatalog::validateDocument($doc, []);
        $errors = $v['errors'] + $this->checkReferences($v['doc']);
        foreach ($v['doc']['credits'] ?? [] as $i => $c) {
            if (($c['mundane_id'] ?? null) !== null) {
                $errors['credits.' . $i . '.mundane_id'] = 'A starter game names no player.';
            }
        }
        foreach (self::shareProblems($v['doc']) as $p) {
            $errors[$p['field']] = $p['message'];
        }
        $errors += self::profanityErrors($v['doc']);
        if ($map !== null) {
            $errors += self::starterMapErrors($map, $v['doc']);
        }
        return [$v['doc'], $errors];
    }

    /** A map's name and drawing, checked against placeholder ids for the game's own teams, objectives and zones. */
    private static function starterMapErrors(array $map, array $doc): array
    {
        $errors = [];
        if (!is_string($map['name'] ?? null) || preg_replace('/[\x00-\x20\x7F\s]+/u', '', $map['name']) === '') {
            $errors['map.name'] = 'Give the map a name.';
        }
        $refs = [];
        $ids  = [];
        $next = 1;
        foreach (['team' => 'teams', 'objective' => 'objectives', 'zone' => 'zones'] as $kind => $list) {
            $refs[$kind] = [];
            foreach ($doc[$list] ?? [] as $row) {
                $ids[$kind . '_id'][$row['key'] ?? ''] = $next;
                $refs[$kind][] = $next++;
            }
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
        [, $bad] = BattleGameMap::validateLayout([
            'schema' => 1, 'kind' => 'layout', 'cell_ft' => BattleGameCatalog::CELL_FT, 'grid' => $map['grid'] ?? null,
            'base' => null, 'playable' => null, 'layers' => $layers, 'labels' => [], 'annotations' => [],
        ], null, $refs);
        if ($bad) {
            $errors['map'] = implode(', ', array_map(static fn ($e) => trim($e['code'] . ' ' . $e['path']), $bad));
        }
        return $errors;
    }

    /** The imported game of this title that nobody owns, any status. */
    private function findStandard(string $title): ?array
    {
        return $this->fetchRow(
            'SELECT battlegame_id, status FROM ' . DB_PREFIX . 'battlegame WHERE title = \'' . $this->esc($title) . '\' AND origin_kind = \'amtgard_standard\''
            . ' AND owner_type = \'player\' AND owner_id = 0 AND owner_mundane_id = 0 ORDER BY battlegame_id LIMIT 1'   // author
        );
    }

    private static function starterMapNote(string $state): ?string
    {
        return $state === 'counts_differ' ? 'map not added: the teams, objectives or zones of this game no longer match the file' : null;
    }

    /** importStandard's update of a game already imported, under its named lock. */
    private function updateStandard(int $id, array $clean, int $actorUid, ?array $map): array
    {
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not save the game.');
        }
        $set = [];
        foreach ($this->coreAssignments($clean['core']) as $col => $value) {
            $set[] = '`' . $col . '` = ' . $value;
        }
        $where = ' WHERE battlegame_id = ' . $id;
        // The importers' lock does not stop a moderator: lock the row and look at its status again.
        $row = $this->fetchRow('SELECT status FROM ' . DB_PREFIX . 'battlegame' . $where . ' FOR UPDATE');
        if (($row['status'] ?? null) !== 'active') {
            $this->exec('ROLLBACK');
            return $this->ok(['Id' => $id, 'Skipped' => true, 'Updated' => false, 'MapNote' => null]);
        }
        if (!$this->exec('UPDATE ' . DB_PREFIX . 'battlegame SET ' . implode(', ', $set) . $where)) {
            return $this->abort('Could not save the game.');
        }
        // Read at once: MariaDB counts 0 rows when every value was already there.
        $changed = (int) ($this->fetchRow('SELECT ROW_COUNT() AS n')['n'] ?? 0) > 0;
        $added = false;
        $note  = null;
        if ($map !== null) {
            $layouts = new BattleGameLayout();
            $note    = self::starterMapNote($layouts->starterMapState($id, $clean));
            $added   = $layouts->addStarterMap($id, $map, $clean);
        }
        if ($added === null) {
            return $this->abort('Could not save the map.');
        }
        if (!$changed && !$added) {
            $this->exec('ROLLBACK');
            return $this->ok(['Id' => $id, 'Skipped' => true, 'Updated' => false, 'MapNote' => $note]);
        }
        if ($changed) {
            // Totals come from the game's own teams and roles, which the import leaves as they are.
            [$tmin, $tmax] = BattleGameCatalog::deriveTotals(
                $clean['core'],
                $this->fetchAll('SELECT team_id FROM ' . DB_PREFIX . 'battlegame_team' . $where),
                $this->fetchAll('SELECT count_mode, count_value, filled_by FROM ' . DB_PREFIX . 'battlegame_role' . $where)
            );
            if (!$this->exec(
                'UPDATE ' . DB_PREFIX . 'battlegame SET total_min = ' . $this->sqlValue($tmin) . ', total_max = ' . $this->sqlValue($tmax)
                . ', rev = rev + 1, updated_at = ' . self::nowSql() . ', updated_by = ' . ($actorUid > 0 ? (string) $actorUid : 'NULL') . $where
            )) {
                return $this->abort('Could not save the game.');
            }
        }
        if (!$this->logActivity('game', $id, max(0, $actorUid), 'update', 'amtgard_standard import') || !$this->exec('COMMIT')) {
            return $this->abort('Could not save the game.');
        }
        return $this->ok(['Id' => $id, 'Skipped' => false, 'Updated' => true, 'MapNote' => $note]);
    }

    /** importStandard's insert, under its named lock. */
    private function insertStandard(array $clean, int $actorUid, ?array $map): array
    {
        if (!$this->exec('START TRANSACTION')) {
            return $this->fail('Could not save the game.');
        }
        [$tmin, $tmax] = BattleGameCatalog::deriveTotals($clean['core'], $clean['teams'], $clean['roles']);
        $cols = $this->coreAssignments($clean['core']) + [
            'owner_mundane_id' => '0',   // author: none
            'owner_type'       => '\'player\'',
            'owner_id'         => '0',
            'updated_by'       => $actorUid > 0 ? (string) (int) $actorUid : 'NULL',
            'total_min'        => $this->sqlValue($tmin),
            'total_max'        => $this->sqlValue($tmax),
            'anchored_props'   => $this->sqlValue(BattleGameCatalog::deriveAnchored($clean['props'])),
            'visibility'       => '\'public\'',
            'scope_park_id'    => '0',
            'scope_kingdom_id' => '0',
            'rev'              => '1',
            'created_at'       => self::nowSql(),
            'updated_at'       => self::nowSql(),
            'published_at'     => self::nowSql(),
        ];
        $names = array_map(static fn ($c) => '`' . $c . '`', array_keys($cols));
        if (!$this->exec('INSERT INTO ' . DB_PREFIX . 'battlegame (' . implode(', ', $names) . ') VALUES (' . implode(', ', $cols) . ')')) {
            return $this->abort('Could not save the game.');
        }
        $id = $this->lastInsertId();
        if ($id <= 0 || $this->writeChildren($id, $clean, []) === null
            || ($map !== null && (new BattleGameLayout())->addStarterMap($id, $map, $clean) === null)
            || !$this->logActivity('game', $id, max(0, $actorUid), 'create', 'amtgard_standard import')
            || !$this->exec('COMMIT')) {
            return $this->abort('Could not save the game.');
        }
        return $this->ok(['Id' => $id, 'Skipped' => false, 'Updated' => false, 'MapNote' => null]);
    }

    /**
     * The starter games anyone may start from, by title: active, public, not held, kept by nobody, not a modifier.
     *
     * @return list<array{id: int, title: string, summary: string}>
     */
    public function starters(): array
    {
        if (!self::enabled()) {
            return [];
        }
        $rows = $this->fetchAll(
            'SELECT battlegame_id, title, summary FROM ' . DB_PREFIX . 'battlegame WHERE status = \'active\' AND visibility = \'public\' AND hold_by IS NULL'
            . ' AND origin_kind = \'amtgard_standard\' AND is_modifier = 0 AND owner_type = \'player\' AND owner_id = 0'
            . ' AND owner_mundane_id = 0 ORDER BY title, battlegame_id'   // author: none
        );
        return array_map(static fn ($r) => ['id' => (int) $r['battlegame_id'], 'title' => (string) $r['title'], 'summary' => (string) $r['summary']], $rows);
    }

    // -----------------------------------------------------------------------
    // Internals (copied from class.Survey.php, README 5.2)
    // -----------------------------------------------------------------------

    /**
     * 'now' as a quoted SQL literal from PHP's clock, never SQL NOW(): the DB server runs
     * its own zone, and every stamp and every comparison against 'now' must share one clock.
     */
    private static function nowSql(): string
    {
        return '\'' . date('Y-m-d H:i:s') . '\'';
    }
}
