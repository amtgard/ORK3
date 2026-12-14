<?php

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
    private $db;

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

    /** Undefined means on. */
    public static function enabled(): bool
    {
        return !defined('BGL_ENABLED') || (bool) constant('BGL_ENABLED');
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
            'is_admin'            => false,
            'read_only'           => false,
            'via_slug'            => null,
        ];
    }

    private static function isOwnerOf(array $row, array $viewer): bool
    {
        return (int) ($viewer['uid'] ?? 0) > 0
            && (int) ($row['owner_mundane_id'] ?? 0) === (int) $viewer['uid'];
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

    /** Owner, active, not read-only. */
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
                [$v['officer_park_ids'], $v['officer_kingdom_ids']] = $this->officerScopes($uid);
            }
        }
        return $this->viewerCache[$ck] = $v;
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
     * [park ids held directly with create authority, kingdom ids held plus their principalities].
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
        for ($depth = 0; $frontier && $depth < 5; $depth++) {
            $next = [];
            foreach ($this->fetchAll('SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdom
                                      WHERE parent_kingdom_id IN (' . implode(',', array_map('intval', $frontier)) . ')') as $c) {
                $cid = (int) $c['kingdom_id'];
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
        return [$parks, $kingdoms];
    }

    // -----------------------------------------------------------------------
    // Markdown (README 5.8)
    // -----------------------------------------------------------------------

    /**
     * Render Markdown to safe HTML. Safe mode (no raw HTML), no images (each becomes its
     * escaped alt text), only http, https and mailto links, every link rel="noopener nofollow ugc".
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
                    $inline['element']['attributes']['rel'] = 'noopener nofollow ugc';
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
                $inline = parent::inlineImage($Excerpt);
                if (!is_array($inline)) {
                    return $inline;
                }
                return [
                    'extent'  => $inline['extent'],
                    'element' => ['text' => (string) ($inline['element']['attributes']['alt'] ?? '')],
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

    // @@TASK4@@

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

    /**
     * Run one write. Returns false when the statement really failed, so a transactional
     * block can ROLLBACK instead of committing a half-mutation (Execute() alone reports
     * nothing: PDO runs in ERRMODE_WARNING).
     */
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

    /** @param list<string> $statements */
    private function execAll(array $statements): bool
    {
        foreach ($statements as $sql) {
            if (!$this->exec($sql)) {
                return false;
            }
        }
        return true;
    }

    /** ROLLBACK the open transaction and report $error. */
    private function abort(string $error): array
    {
        $this->exec('ROLLBACK');
        return $this->fail($error);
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
