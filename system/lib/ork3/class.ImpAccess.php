<?php

require_once __DIR__ . '/imp_db.php';

/**
 * IMP access: scopes, the scope ladder, manager/member roles, the per-kingdom
 * enable flag and memberships.
 *
 * Scope tuple everywhere is (kingdom_id, park_id): Amtgard = (0,0), kingdom or
 * principality = (k,0), park = (k,p) with the park's own kingdom_id. Route
 * token: 'a', 'k{id}' or 'p{id}'.
 *
 * A manager is an AUTH_CREATE officer of the scope (HasAuthority, which walks
 * park -> kingdom -> parent kingdom), or an ORK admin anywhere. A member holds
 * an exact-scope row in ork_imp_member.
 */
class ImpAccess
{
    use ImpDb;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
        if (self::$memo === null && PHP_SAPI !== 'cli') {
            self::$memo = [];
        }
    }

    // -----------------------------------------------------------------------
    // Per-request memory
    // -----------------------------------------------------------------------

    /**
     * Answers this web request already looked up (roles, switches, scope rows),
     * or null when nothing is remembered: on the command line, where a job or a
     * test run outlives the rows it read. Every write in this class forgets.
     *
     * @var array<string, mixed>|null
     */
    private static ?array $memo = null;

    /** Switch the per-request memory on (empty) or off. For tests; web requests start with it on. */
    public static function remember(bool $on): void
    {
        self::$memo = $on ? [] : null;
    }

    /** Drop every remembered answer: after any change to a switch, a membership, an officer or a park's kingdom. */
    public static function forget(): void
    {
        if (self::$memo !== null) {
            self::$memo = [];
        }
    }

    /** $look()'s answer, remembered under $key for the rest of the request. */
    private function once(string $key, callable $look)
    {
        if (self::$memo === null) {
            return $look();
        }
        if (!array_key_exists($key, self::$memo)) {
            self::$memo[$key] = $look();
        }
        return self::$memo[$key];
    }

    // -----------------------------------------------------------------------
    // Scope tokens
    // -----------------------------------------------------------------------

    /** 'a' | 'k12' | 'p34' -> ['type'=>..., 'id'=>int], or null. Not resolved. */
    public static function parseScope(string $token): ?array
    {
        if ($token === 'a') {
            return ['type' => 'amtgard', 'id' => 0];
        }
        if (preg_match('/^([kp])([1-9][0-9]{0,9})$/', $token, $m)) {
            return ['type' => $m[1] === 'k' ? 'kingdom' : 'park', 'id' => (int) $m[2]];
        }
        return null;
    }

    public static function scopeToken(int $k, int $p): string
    {
        if ($p > 0) {
            return 'p' . $p;
        }
        return $k > 0 ? 'k' . $k : 'a';
    }

    /** Route token -> ['kingdom_id','park_id','name','token'], or null when the row is missing. */
    public function resolveScope(string $token): ?array
    {
        $s = self::parseScope($token);
        if ($s === null) {
            return null;
        }
        if ($s['type'] === 'amtgard') {
            return ['kingdom_id' => 0, 'park_id' => 0, 'name' => 'Amtgard', 'token' => 'a'];
        }
        $id = (int) $s['id'];
        if ($s['type'] === 'kingdom') {
            $r = $this->once('kingdom:' . $id, fn (): ?array => $this->row('SELECT kingdom_id, name FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . $id));
            return $r === null ? null
                : ['kingdom_id' => (int) $r['kingdom_id'], 'park_id' => 0, 'name' => (string) $r['name'], 'token' => 'k' . $id];
        }
        $r = $this->once('park:' . $id, fn (): ?array => $this->row('SELECT park_id, kingdom_id, name FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $id));
        if ($r === null || (int) $r['kingdom_id'] <= 0) {
            return null;
        }
        return ['kingdom_id' => (int) $r['kingdom_id'], 'park_id' => $id, 'name' => (string) $r['name'], 'token' => 'p' . $id];
    }

    // -----------------------------------------------------------------------
    // Scope ladder
    // -----------------------------------------------------------------------

    /** [[k,p], ...] self first: park -> kingdom -> parent kingdom (if any) -> Amtgard. */
    public function ancestors(int $k, int $p): array
    {
        $out = [[$k, $p]];
        $rung = [$k, $p];
        // A park, a principality and a kingdom are at most three rungs above Amtgard.
        for ($i = 0; $i < 4; $i++) {
            $rung = $this->parentRung($rung[0], $rung[1]);
            if ($rung === null) {
                break;
            }
            $out[] = $rung;
        }
        return $out;
    }

    /** The next scope up: park -> [k,0]; principality -> [parent,0]; kingdom -> [0,0]; Amtgard -> null. */
    public function parentRung(int $k, int $p): ?array
    {
        if ($p > 0) {
            return [$k, 0];
        }
        if ($k <= 0) {
            return null;
        }
        $parent = $this->parentKingdom($k);
        return [$parent > 0 && $parent !== $k ? $parent : 0, 0];
    }

    private function parentKingdom(int $k): int
    {
        $r = $this->once('parent:' . $k, fn (): ?array => $this->row('SELECT parent_kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . $k));
        return $r === null ? 0 : (int) $r['parent_kingdom_id'];
    }

    // -----------------------------------------------------------------------
    // Roles
    // -----------------------------------------------------------------------

    private function isAdmin(int $uid): bool
    {
        return $uid > 0 && $this->once(
            'admin:' . $uid,
            static fn (): bool => (bool) Ork3::$Lib->authorization->HasAuthority($uid, AUTH_ADMIN, 0, AUTH_ADMIN)
        );
    }

    public function isManager(int $uid, int $k, int $p): bool
    {
        if ($uid <= 0) {
            return false;
        }
        if ($this->isAdmin($uid)) {
            return true;
        }
        if ($p > 0) {
            return $this->once(
                'manager:' . $uid . ':p' . $p,
                static fn (): bool => (bool) Ork3::$Lib->authorization->HasAuthority($uid, AUTH_PARK, $p, AUTH_CREATE)
            );
        }
        if ($k > 0) {
            return $this->once(
                'manager:' . $uid . ':k' . $k,
                static fn (): bool => (bool) Ork3::$Lib->authorization->HasAuthority($uid, AUTH_KINGDOM, $k, AUTH_CREATE)
            );
        }
        return false;
    }

    /** 'manager' | 'member' | null. Membership is an exact-scope row. */
    public function roleFor(int $uid, int $k, int $p): ?string
    {
        if ($uid <= 0) {
            return null;
        }
        if ($this->isManager($uid, $k, $p)) {
            return 'manager';
        }
        return $this->isMember($uid, $k, $p) ? 'member' : null;
    }

    private function isMember(int $uid, int $k, int $p): bool
    {
        return $this->once('member:' . $uid . ':' . $k . ':' . $p, fn (): bool => $this->row(
            'SELECT 1 AS hit FROM ' . DB_PREFIX . 'imp_member
              WHERE kingdom_id = ' . $k . ' AND park_id = ' . $p . ' AND mundane_id = ' . $uid
        ) !== null);
    }

    // -----------------------------------------------------------------------
    // Enable flag
    // -----------------------------------------------------------------------

    /** A park uses its kingdom's row; a principality its own; Amtgard row 0. */
    public function isEnabled(int $k, int $p): bool
    {
        if ($k < 0) {
            return false;
        }
        return $this->once(
            'enabled:' . $k,
            fn (): bool => $this->row('SELECT 1 AS hit FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $k) !== null
        );
    }

    /**
     * May $uid flip the enable switch for [k,p], whatever its current state?
     * Only at kingdom level ([k,0]; [0,0] = Amtgard) and only for its managers
     * (ORK admins included). Controllers use this to open the access page and
     * setenabled on a scope that is still off; nothing else opens there.
     */
    public function canToggle(int $uid, int $k, int $p): bool
    {
        return $uid > 0 && $p === 0 && $k >= 0 && $this->isManager($uid, $k, 0);
    }

    public function setEnabled(int $k, bool $on): array
    {
        if ($k < 0 || ($k > 0 && !$this->kingdomExists($k))) {
            return $this->fail('Unknown kingdom.');
        }
        if (!$this->isManager($this->actor, $k, 0)) {
            return $this->denied();
        }
        $was = $this->isEnabled($k, 0);
        if ($on) {
            $ok = $this->exec(
                'INSERT IGNORE INTO ' . DB_PREFIX . 'imp_enabled (kingdom_id, enabled_by, enabled_at)
                 VALUES (' . $k . ', ' . $this->actor . ', NOW())'
            );
        } else {
            $ok = $this->exec('DELETE FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $k);
        }
        self::forget();
        if (!$ok) {
            return $this->fail('Could not save the setting.');
        }
        if ($was !== $on) {
            $this->audit('setEnabled', ['kingdom_id' => $k, 'enabled' => $on], 'imp_enabled', $k, ['enabled' => $was], ['enabled' => $on]);
        }
        return $this->ok(['Enabled' => $on]);
    }

    private function kingdomExists(int $k): bool
    {
        return $k > 0 && $this->row('SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . $k) !== null;
    }

    // -----------------------------------------------------------------------
    // The scope gate: the one place that decides who may use a scope
    // -----------------------------------------------------------------------

    /** Any role; the scope must be on. Library, upload, studio, search, photo. */
    public const NEED_VIEW = 'view';

    /** Managers; the scope must be on. Queues. */
    public const NEED_MANAGE = 'manage';

    /**
     * Managers; a disabled scope opens to ORK admins and managers who may
     * switch it on. The access page (and ImpAccess::members(), which it
     * renders).
     */
    public const NEED_ACCESS_PAGE = 'access-page';

    /** Managers; a disabled scope opens to ORK admins only. Membership over Ajax: the member list, grant, revoke. */
    public const NEED_MEMBERSHIP = 'membership';

    /** Managers; a disabled scope opens to ORK admins and managers who may switch it on. The enable switch. */
    public const NEED_TOGGLE = 'toggle';

    /**
     * May $uid use the scope named by route token $token for $need (a NEED_*
     * constant)? Status 1 for an unknown token or need, 3 when refused; on
     * success the payload carries Scope (the resolved scope plus 'enabled'
     * and 'role'), Role, Enabled and IsAdmin.
     *
     * The disabled-scope exceptions, by need:
     *   view, manage     nobody
     *   access-page      ORK admins, and managers of [k,0] who may switch it on (canToggle)
     *   membership       ORK admins (grant()/revoke() refuse the same way)
     *   toggle           ORK admins, and managers who may switch it on (canToggle)
     *
     * @return array{Status:int, Error:string, Scope?:array, Role?:string, Enabled?:bool, IsAdmin?:bool}
     */
    public function checkScope(int $uid, string $token, string $need): array
    {
        $scope = $this->resolveScope($token);
        if ($scope === null) {
            return $this->fail("That group's Marketing tools could not be found.");
        }
        return $this->checkResolved($uid, $scope, $need);
    }

    /** checkScope() for a scope tuple; Status 1 when [k,p] names no real scope. */
    public function checkScopeAt(int $uid, int $k, int $p, string $need): array
    {
        if ($k < 0 || $p < 0) {
            return $this->fail("That group's Marketing tools could not be found.");
        }
        $scope = $this->resolveScope(self::scopeToken($k, $p));
        if ($scope === null || $scope['kingdom_id'] !== $k) {
            return $this->fail("That group's Marketing tools could not be found.");
        }
        return $this->checkResolved($uid, $scope, $need);
    }

    private function checkResolved(int $uid, array $scope, string $need): array
    {
        $needs = [self::NEED_VIEW, self::NEED_MANAGE, self::NEED_ACCESS_PAGE, self::NEED_MEMBERSHIP, self::NEED_TOGGLE];
        if (!in_array($need, $needs, true)) {
            return $this->fail('Unknown access check.');
        }
        $k = (int) $scope['kingdom_id'];
        $p = (int) $scope['park_id'];
        $name = (string) $scope['name'];
        $role = $this->roleFor($uid, $k, $p);
        if ($role === null) {
            return $this->denied('You do not have access to the Marketing tools for ' . $name . '.');
        }
        $enabled = $this->isEnabled($k, $p);
        $isAdmin = $this->isAdmin($uid);
        if (!$enabled) {
            $opens = match ($need) {
                self::NEED_ACCESS_PAGE, self::NEED_TOGGLE => $isAdmin || $this->canToggle($uid, $k, $p),
                self::NEED_MEMBERSHIP => $isAdmin,
                default => false,
            };
            if (!$opens) {
                return $this->denied('Marketing tools are not turned on for ' . $name . '.');
            }
        }
        if ($need !== self::NEED_VIEW && $role !== 'manager') {
            return $this->denied('Only officers of ' . $name . ' can do that.');
        }
        return $this->ok([
            'Scope' => $scope + ['enabled' => $enabled, 'role' => $role],
            'Role' => $role,
            'Enabled' => $enabled,
            'IsAdmin' => $isAdmin,
        ]);
    }

    // -----------------------------------------------------------------------
    // My scopes
    // -----------------------------------------------------------------------

    /**
     * Every scope where $uid is a manager (AUTH_CREATE/admin officer rows at a
     * park or kingdom; Amtgard for ORK admins) or a member. Only enabled scopes,
     * except that admins also see disabled ones, flagged 'enabled' => false.
     *
     * @return list<array{kingdom_id:int, park_id:int, name:string, token:string, role:string, enabled:bool}>
     */
    public function myScopes(int $uid): array
    {
        if ($uid <= 0) {
            return [];
        }
        $isAdmin = $this->isAdmin($uid);
        $p = DB_PREFIX;

        $candidates = [];
        if ($isAdmin) {
            $candidates['a'] = [0, 0];
        }
        $auth = $this->rows(
            "SELECT a.park_id, pk.kingdom_id AS park_kingdom_id, a.kingdom_id
               FROM {$p}authorization a
               LEFT JOIN {$p}park pk ON pk.park_id = a.park_id
              WHERE a.mundane_id = {$uid} AND a.role IN ('" . AUTH_CREATE . "', '" . AUTH_ADMIN . "')
                AND a.unit_id = 0 AND a.event_id = 0 AND (a.park_id > 0 OR a.kingdom_id > 0)"
        );
        foreach ($auth as $r) {
            if ((int) $r['park_id'] > 0) {
                if ((int) $r['park_kingdom_id'] > 0) {
                    $candidates[self::scopeToken((int) $r['park_kingdom_id'], (int) $r['park_id'])] = [(int) $r['park_kingdom_id'], (int) $r['park_id']];
                }
            } else {
                $candidates[self::scopeToken((int) $r['kingdom_id'], 0)] = [(int) $r['kingdom_id'], 0];
            }
        }
        foreach ($this->rows("SELECT kingdom_id, park_id FROM {$p}imp_member WHERE mundane_id = {$uid}") as $r) {
            $candidates[self::scopeToken((int) $r['kingdom_id'], (int) $r['park_id'])] = [(int) $r['kingdom_id'], (int) $r['park_id']];
        }

        $out = [];
        foreach ($candidates as $token => [$k, $pid]) {
            $enabled = $this->isEnabled($k, $pid);
            if (!$enabled && !$isAdmin) {
                continue;
            }
            $role = $this->roleFor($uid, $k, $pid);
            if ($role === null) {
                continue;
            }
            $scope = $this->resolveScope($token);
            if ($scope === null) {
                continue;
            }
            $out[] = $scope + ['role' => $role, 'enabled' => $enabled];
        }
        usort($out, static fn (array $a, array $b): int => [$a['kingdom_id'] > 0, $a['park_id'] > 0, $a['name']]
            <=> [$b['kingdom_id'] > 0, $b['park_id'] > 0, $b['name']]);
        return $out;
    }

    // -----------------------------------------------------------------------
    // Memberships
    // -----------------------------------------------------------------------

    public function grant(int $k, int $p, int $mundaneId): array
    {
        $scope = $this->validScope($k, $p);
        if ($scope !== true) {
            return $scope;
        }
        if (!$this->isManager($this->actor, $k, $p)) {
            return $this->denied();
        }
        if (!$this->isEnabled($k, $p) && !$this->isAdmin($this->actor)) {
            return $this->denied('Marketing tools are not turned on here.');
        }
        if ($mundaneId <= 0 || $this->row('SELECT mundane_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = ' . $mundaneId) === null) {
            return $this->fail('Unknown player.');
        }
        if ($this->isMember($mundaneId, $k, $p)) {
            return $this->ok();
        }
        $ok = $this->exec(
            'INSERT IGNORE INTO ' . DB_PREFIX . 'imp_member (kingdom_id, park_id, mundane_id, role, granted_by, granted_at)
             VALUES (' . $k . ', ' . $p . ', ' . $mundaneId . ", 'member', " . $this->actor . ', NOW())'
        );
        self::forget();
        if (!$ok) {
            return $this->fail('Could not add the member.');
        }
        $this->audit('grant', ['kingdom_id' => $k, 'park_id' => $p, 'mundane_id' => $mundaneId], 'imp_member', $mundaneId, null, ['role' => 'member']);
        return $this->ok();
    }

    public function revoke(int $k, int $p, int $mundaneId): array
    {
        $scope = $this->validScope($k, $p);
        if ($scope !== true) {
            return $scope;
        }
        if (!$this->isManager($this->actor, $k, $p)) {
            return $this->denied();
        }
        if (!$this->isEnabled($k, $p) && !$this->isAdmin($this->actor)) {
            return $this->denied('Marketing tools are not turned on here.');
        }
        if ($mundaneId <= 0) {
            return $this->fail('Unknown player.');
        }
        if (!$this->isMember($mundaneId, $k, $p)) {
            return $this->ok();
        }
        $ok = $this->exec(
            'DELETE FROM ' . DB_PREFIX . 'imp_member
              WHERE kingdom_id = ' . $k . ' AND park_id = ' . $p . ' AND mundane_id = ' . $mundaneId
        );
        self::forget();
        if (!$ok) {
            return $this->fail('Could not remove the member.');
        }
        $this->audit('revoke', ['kingdom_id' => $k, 'park_id' => $p, 'mundane_id' => $mundaneId], 'imp_member', $mundaneId, ['role' => 'member'], null);
        return $this->ok();
    }

    /**
     * The scope's members, for its managers (the access-page rule: a disabled
     * scope only for ORK admins and managers who may switch it on); [] for
     * anyone else.
     *
     * @return list<array{mundane_id:int, persona:string, granted_by_persona:string, granted_at:string}>
     */
    public function members(int $k, int $p): array
    {
        if ((int) $this->checkScopeAt($this->actor, $k, $p, self::NEED_ACCESS_PAGE)['Status'] !== 0) {
            return [];
        }
        $px = DB_PREFIX;
        $rows = $this->rows(
            "SELECT im.mundane_id, m.persona, COALESCE(g.persona, '') AS granted_by_persona, im.granted_at
               FROM {$px}imp_member im
               JOIN {$px}mundane m ON m.mundane_id = im.mundane_id
               LEFT JOIN {$px}mundane g ON g.mundane_id = im.granted_by
              WHERE im.kingdom_id = " . $k . ' AND im.park_id = ' . $p . '
              ORDER BY m.persona'
        );
        return array_map(static fn (array $r): array => [
            'mundane_id' => (int) $r['mundane_id'],
            'persona' => (string) $r['persona'],
            'granted_by_persona' => (string) $r['granted_by_persona'],
            'granted_at' => (string) $r['granted_at'],
        ], $rows);
    }

    // -----------------------------------------------------------------------
    // Park transfers
    // -----------------------------------------------------------------------

    /**
     * A park moved to another kingdom (Park::TransferPark, or a kingdom change
     * through Park::SetParkDetails): carry its Marketing rows along, so its
     * photos, open reports, members and every module's rows follow it. Photos
     * owned by the park and its memberships take the new kingdom id; reports
     * key on the photo, so they follow it. A pending share of one of its
     * photos whose target is no longer on the park's new ladder is rejected
     * ('Park moved'): nobody up the new ladder would ever see it. The park's
     * scope marks (checklist, team review) left under its old kingdom are
     * dropped; marks under the new kingdom are the park's live ones and stay
     * (finishParkMove() runs this on every Team page load). Every shipped module
     * re-homes its own rows through ImpSuite::parkTransferred() inside the
     * same transaction, so a module failure rolls back every Marketing row of
     * the park (the park's own move is already committed by the caller; it is
     * finished later through finishParkMove()). Providers run as this actor.
     * No exception leaves this method. Audited when anything changed. Call it
     * after the park row carries the new kingdom.
     *
     * @return array{Status:int, Error:string, Photos?:int, Members?:int, Shares?:int, Marks?:int, Modules?:int}
     */
    public function onParkTransferred(int $parkId, int $newKingdomId): array
    {
        if ($parkId <= 0 || $newKingdomId <= 0) {
            return $this->fail('Unknown park.');
        }
        $suite = Ork3::$Lib->impsuite;
        $prevSuiteActor = $suite->actor();
        $suite->setActor($this->actor);
        self::forget();
        try {
            return $this->moveParkRows($suite, $parkId, $newKingdomId);
        } finally {
            self::forget();
            $suite->setActor($prevSuiteActor);
        }
    }

    /**
     * Finish a park move whose Marketing rows were left behind (a module or
     * IMP's own rows failed): for managers of the park, run
     * onParkTransferred() again with the park's current kingdom. Idempotent:
     * with nothing left to move it answers Status 0 with zero counts.
     */
    public function finishParkMove(int $parkId): array
    {
        $park = $parkId > 0
            ? $this->row('SELECT kingdom_id FROM ' . DB_PREFIX . 'park WHERE park_id = :p', ['p' => $parkId])
            : null;
        if ($park === null || (int) $park['kingdom_id'] <= 0) {
            return $this->fail('Unknown park.');
        }
        $kingdomId = (int) $park['kingdom_id'];
        if (!$this->isManager($this->actor, $kingdomId, $parkId)) {
            return $this->denied();
        }
        return $this->onParkTransferred($parkId, $kingdomId);
    }

    /** onParkTransferred()'s body, with the suite already acting as this actor. */
    private function moveParkRows(ImpSuite $suite, int $parkId, int $newKingdomId): array
    {
        $px = DB_PREFIX;
        $ladder = [];
        foreach ($this->ancestors($newKingdomId, $parkId) as [$k, $p]) {
            if ((int) $p === 0) {
                $ladder[] = (int) $k;
            }
        }
        $offLadder = "s.status = 'pending' AND s.target_kingdom_id NOT IN (" . implode(',', $ladder) . ')
                      AND s.imp_photo_id IN (SELECT imp_photo_id FROM ' . $px . "imp_photo WHERE owner_park_id = {$parkId})";
        $count = function (string $sql): int {
            $r = $this->row($sql);
            return $r === null ? 0 : (int) $r['n'];
        };
        $nPhotos = $count("SELECT COUNT(*) AS n FROM {$px}imp_photo WHERE owner_park_id = {$parkId} AND owner_kingdom_id <> {$newKingdomId}");
        $nMembers = $count("SELECT COUNT(*) AS n FROM {$px}imp_member WHERE park_id = {$parkId} AND kingdom_id <> {$newKingdomId}");
        $nAlbums = $count("SELECT COUNT(*) AS n FROM {$px}imp_album WHERE park_id = {$parkId} AND kingdom_id <> {$newKingdomId}");
        $nShares = $count("SELECT COUNT(*) AS n FROM {$px}imp_share s WHERE {$offLadder}");
        // A mark keys on (kingdom_id, park_id): only rows under an old kingdom are orphaned.
        $nMarks = $count("SELECT COUNT(*) AS n FROM {$px}imp_scope_mark WHERE park_id = {$parkId} AND kingdom_id <> {$newKingdomId}");
        // A module that throws while counting counts as one module with rows:
        // the transaction path runs and fails cleanly.
        $countOk = true;
        try {
            $nModules = $suite->parkRows($parkId, $newKingdomId);
        } catch (Throwable $e) {
            error_log("ImpAccess::onParkTransferred: counting module rows for park {$parkId} failed: " . $e->getMessage());
            $nModules = 1;
            $countOk = false;
        }
        if ($nPhotos === 0 && $nAlbums === 0 && $nMembers === 0 && $nShares === 0 && $nMarks === 0 && $nModules === 0) {
            return $this->ok(['Photos' => 0, 'Members' => 0, 'Shares' => 0, 'Marks' => 0, 'Modules' => 0]);
        }
        $error = "The park's Marketing data couldn't be moved. Open Marketing → Team for this park to finish the move.";
        $this->db->BeginTrans();
        try {
            $ok = $countOk
                && $this->exec("UPDATE {$px}imp_photo SET owner_kingdom_id = {$newKingdomId}, updated_at = NOW() WHERE owner_park_id = {$parkId}")
                && $this->exec("UPDATE {$px}imp_album SET kingdom_id = {$newKingdomId} WHERE park_id = {$parkId}")
                && $this->exec("UPDATE {$px}imp_member SET kingdom_id = {$newKingdomId} WHERE park_id = {$parkId}")
                && $this->exec(
                    "UPDATE {$px}imp_share s
                        SET s.status = 'rejected', s.decided_by = :actor, s.decided_at = NOW(), s.reason = 'Park moved'
                      WHERE {$offLadder}",
                    ['actor' => $this->actor]
                )
                && $this->exec(
                    "DELETE FROM {$px}imp_scope_mark WHERE park_id = :p AND kingdom_id <> :k",
                    ['p' => $parkId, 'k' => $newKingdomId]
                )
                && $suite->parkTransferred($parkId, $newKingdomId);
            if (!$ok) {
                $this->db->RollbackTrans();
                error_log("ImpAccess::onParkTransferred: Marketing rows for park {$parkId} did not move to kingdom {$newKingdomId}; rolled back");
                return $this->fail($error);
            }
            if (!$this->db->CommitTrans()) {
                error_log("ImpAccess::onParkTransferred: commit failed for park {$parkId}");
                return $this->fail($error);
            }
        } catch (Throwable $e) {
            $this->db->RollbackTrans();
            error_log('ImpAccess::onParkTransferred rolled back: ' . $e->getMessage());
            return $this->fail($error);
        }
        $this->audit(
            'parkTransferred',
            ['park_id' => $parkId, 'kingdom_id' => $newKingdomId],
            'imp_park',
            $parkId,
            null,
            [
                'kingdom_id' => $newKingdomId, 'photos' => $nPhotos, 'members' => $nMembers, 'shares_rejected' => $nShares,
                'marks' => $nMarks, 'modules' => $nModules,
            ]
        );
        return $this->ok(['Photos' => $nPhotos, 'Members' => $nMembers, 'Shares' => $nShares, 'Marks' => $nMarks, 'Modules' => $nModules]);
    }

    // -----------------------------------------------------------------------
    // Player and park merges
    // -----------------------------------------------------------------------

    /**
     * A duplicate player is being merged away (Player::MergePlayer): the
     * survivor takes over everything Marketing recorded under the old id:
     * team memberships, uploads, assignments, reports, reminders, calendar
     * links and the who-did-what columns of every ork_imp_* table.
     *
     * The columns come from the schema by name (personColumns()), so a new
     * table that follows the naming rules is covered without a change here.
     * Where a unique key already holds the survivor's own row (both were on
     * the same team, say), that row stays and the duplicate goes.
     *
     * A report the survivor filed about a photo the duplicate uploaded (or the
     * reverse) stays open. The survivor is then its uploader, so
     * ImpTakedown::decide() leaves reinstating the photo to someone else.
     *
     * No permission check: the caller has made it. Call it inside the caller's
     * transaction; false (or an exception) means roll back. With no Marketing
     * tables installed it changes nothing and answers true.
     */
    public function mergePlayer(int $from, int $to): bool
    {
        if ($from <= 0 || $to <= 0 || $from === $to) {
            return false;
        }
        // A photo either account asked to be untagged from stays untagged for the merged player.
        $tags = DB_PREFIX . 'imp_photo_player';
        if (in_array($tags, $this->impTables(), true) && !$this->exec(
            "UPDATE {$tags} t JOIN {$tags} f ON f.imp_photo_id = t.imp_photo_id AND f.mundane_id = {$from} AND f.status = 'untagged'
                SET t.status = 'untagged' WHERE t.mundane_id = {$to}"
        )) {
            return false;
        }
        foreach ($this->personColumns() as [$table, $column, $unique]) {
            $ok = $this->exec('UPDATE ' . ($unique ? 'IGNORE ' : '') . "{$table} SET {$column} = {$to} WHERE {$column} = {$from}")
                && (!$unique || $this->exec("DELETE FROM {$table} WHERE {$column} = {$from}"));
            if (!$ok) {
                error_log("ImpAccess::mergePlayer: {$table}.{$column} could not move from {$from} to {$to}");
                return false;
            }
        }
        // "Never tag me" on either account holds for the merged player: the mark moved above, its photos follow.
        $marks = DB_PREFIX . 'imp_user_mark';
        if (in_array($tags, $this->impTables(), true) && in_array($marks, $this->impTables(), true) && !$this->exec(
            "UPDATE {$tags} SET status = 'untagged' WHERE mundane_id = {$to}
                AND EXISTS (SELECT 1 FROM {$marks} m WHERE m.mundane_id = {$to} AND m.mark = '" . ImpPhotoPlayer::OPT_OUT . "')"
        )) {
            return false;
        }
        self::forget();
        return $this->mergeSeriesAssignee($from, $to);
    }

    /** Repeating planner items keep who they are assigned to in their JSON template. */
    private function mergeSeriesAssignee(int $from, int $to): bool
    {
        $table = DB_PREFIX . 'imp_plan_series';
        if (!in_array($table, $this->impTables(), true)) {
            return true;
        }
        foreach ($this->rows("SELECT imp_plan_series_id, template FROM {$table} WHERE template LIKE :hit", ['hit' => '%"AssigneeId":' . $from . '%']) as $r) {
            $tpl = json_decode((string) $r['template'], true);
            if (!is_array($tpl) || (int) ($tpl['AssigneeId'] ?? 0) !== $from) {
                continue;
            }
            $tpl['AssigneeId'] = $to;
            if (!$this->exec(
                "UPDATE {$table} SET template = :tpl WHERE imp_plan_series_id = :id",
                ['tpl' => (string) json_encode($tpl, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'id' => (int) $r['imp_plan_series_id']]
            )) {
                return false;
            }
        }
        return true;
    }

    /**
     * Every ork_imp_* column that holds a player's id: an INT named
     * mundane_id, uploader_id, owner_id, assignee_id, actor_id or *_by.
     *
     * @return list<array{0:string, 1:string, 2:bool}> table, column, whether a unique key includes it
     */
    private function personColumns(): array
    {
        $rows = $this->rows(
            "SELECT c.TABLE_NAME AS tbl, c.COLUMN_NAME AS col,
                    EXISTS (SELECT 1 FROM information_schema.STATISTICS s
                             WHERE s.TABLE_SCHEMA = c.TABLE_SCHEMA AND s.TABLE_NAME = c.TABLE_NAME
                               AND s.COLUMN_NAME = c.COLUMN_NAME AND s.NON_UNIQUE = 0) AS uniq
               FROM information_schema.COLUMNS c
              WHERE c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME LIKE :prefix AND c.DATA_TYPE = 'int'
                AND (c.COLUMN_NAME IN ('mundane_id', 'uploader_id', 'owner_id', 'assignee_id', 'actor_id') OR c.COLUMN_NAME LIKE :by)
              ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION",
            ['prefix' => self::tablePattern(), 'by' => '%\\_by']
        );
        return array_map(static fn (array $r): array => [(string) $r['tbl'], (string) $r['col'], (int) $r['uniq'] === 1], $rows);
    }

    /** @return list<string> the ork_imp_* tables this database has */
    private function impTables(): array
    {
        return array_map(static fn (array $r): string => (string) $r['tbl'], $this->rows(
            'SELECT TABLE_NAME AS tbl FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE :prefix',
            ['prefix' => self::tablePattern()]
        ));
    }

    private static function tablePattern(): string
    {
        return str_replace('_', '\\_', DB_PREFIX . 'imp_') . '%';
    }

    /**
     * What a park still keeps in Marketing, in words, for Park::MergeParks():
     * "3 photos, 1 planner item"; '' when there is nothing (or no Marketing
     * tables). Counts only what its team can clear itself: taken-down photos,
     * deleted designs and deleted press items don't count.
     */
    public function parkContent(int $parkId): string
    {
        $px = DB_PREFIX;
        $kinds = [
            'imp_photo'      => ["owner_park_id = {$parkId} AND status <> 'removed'", 'photo', 'photos'],
            'imp_design'     => ["park_id = {$parkId} AND status = 'active'", 'saved design', 'saved designs'],
            'imp_plan_item'  => ["park_id = {$parkId}", 'planner item', 'planner items'],
            'imp_press_item' => ["park_id = {$parkId} AND status <> 'deleted'", 'press kit item', 'press kit items'],
        ];
        $have = $parkId > 0 ? $this->impTables() : [];
        $out = [];
        foreach ($kinds as $table => [$where, $one, $many]) {
            if (!in_array($px . $table, $have, true)) {
                continue;
            }
            $n = (int) ($this->row("SELECT COUNT(*) AS n FROM {$px}{$table} WHERE {$where}")['n'] ?? 0);
            if ($n > 0) {
                $out[] = $n . ' ' . ($n === 1 ? $one : $many);
            }
        }
        return implode(', ', $out);
    }

    // -----------------------------------------------------------------------
    // Wordmark: the scope's name as the studio's group lockup sets it
    // -----------------------------------------------------------------------

    /** Rank words a kingdom-level name can carry (as ScrollText::KINGDOM_RANKS). */
    private const WORDMARK_KINGDOM_RANKS = 'Kingdom|Empire|Principality|Grand Duchy|Duchy|Freeholds|Confederacy';

    /**
     * The scope's group name in two lines: a rank line ("Kingdom of", "Barony of
     * the", or '' when the name already says it) and the name line.
     *   Amtgard -> ['', 'AMTGARD'].
     *   Kingdom/principality: a stored "The Kingdom of Crystal Groves" splits into
     *     'Kingdom of' + 'Crystal Groves'; a name with no rank phrase takes
     *     'Kingdom of' (or 'Principality of' when it has a parent kingdom), unless
     *     it already names a rank word ("The Celestial Kingdom" stays whole).
     *   Park: its ork_parktitle title ("Barony", "Shire", "Grand Duchy", ...)
     *     + ' of' + the park name; '' when the name already holds the title
     *     ("Daemon Shire", "Haranshire") or the title is the leaked "Inactive" status.
     * A leading "The" moves to the end of the rank line ("Barony of the").
     *
     * @return array{Status:int, Error:string, Rank:string, Name:string}
     */
    public function wordmark(int $k, int $p): array
    {
        if ($k === 0 && $p === 0) {
            return $this->ok(['Rank' => '', 'Name' => 'AMTGARD']);
        }
        $px = DB_PREFIX;
        if ($p > 0) {
            $r = $this->row(
                "SELECT p.name, COALESCE(t.title, '') AS title
                   FROM {$px}park p
                   LEFT JOIN {$px}parktitle t ON t.parktitle_id = p.parktitle_id
                  WHERE p.park_id = " . $p
            );
            if ($r === null) {
                return $this->fail('Unknown scope.');
            }
            return $this->ok(self::wordmarkLines((string) $r['name'], (string) $r['title'], ''));
        }
        $r = $this->row("SELECT name, parent_kingdom_id FROM {$px}kingdom WHERE kingdom_id = " . $k);
        if ($r === null) {
            return $this->fail('Unknown scope.');
        }
        $fallback = (int) $r['parent_kingdom_id'] > 0 ? 'Principality' : 'Kingdom';
        return $this->ok(self::wordmarkLines((string) $r['name'], '', $fallback));
    }

    /**
     * Pure split of a stored name into rank and name lines.
     * $title: the park's rank title ('' for kingdoms); $fallback: the kingdom-level
     * rank to add when the name carries none ('' for parks).
     *
     * @return array{Rank:string, Name:string}
     */
    public static function wordmarkLines(string $name, string $title, string $fallback): array
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));
        if (strcasecmp($title, 'inactive') === 0) {
            $title = '';
        }
        $ranks = $title !== '' ? preg_quote($title, '/') : self::WORDMARK_KINGDOM_RANKS;
        // "The Kingdom of the Wetlands" / "Shire of the West": the name carries its rank phrase.
        if (preg_match('/^(?:(?:The|Þe)\s+)?(' . $ranks . ')\s+of\s+(?:(the)\s+)?(.+)$/iu', $name, $m) === 1) {
            return ['Rank' => self::wordmarkRankCase($m[1]) . ' of' . ($m[2] !== '' ? ' the' : ''), 'Name' => $m[3]];
        }
        $rank = $title !== '' ? $title : $fallback;
        // "Daemon Shire", "The Celestial Kingdom": the rank word is already in the name.
        $words = $title !== '' ? preg_quote($title, '/') : self::WORDMARK_KINGDOM_RANKS;
        // A name ending in the title counts too ("Haranshire" under Shire).
        if ($rank === '' || preg_match('/\b(?:' . $words . ')\b/iu', $name) === 1
            || ($title !== '' && preg_match('/' . $words . '$/iu', $name) === 1)) {
            return ['Rank' => '', 'Name' => $name];
        }
        if (preg_match('/^(?:The|Þe)\s+(.+)$/iu', $name, $m) === 1) {
            return ['Rank' => self::wordmarkRankCase($rank) . ' of the', 'Name' => $m[1]];
        }
        return ['Rank' => self::wordmarkRankCase($rank) . ' of', 'Name' => $name];
    }

    /** "KINGDOM" / "grand duchy" -> "Kingdom" / "Grand Duchy" (the lockup sets it in small caps). */
    private static function wordmarkRankCase(string $rank): string
    {
        return mb_convert_case(mb_strtolower($rank, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
    }

    /** true when (k,p) names a real scope (park inside that kingdom), else a fail envelope. */
    private function validScope(int $k, int $p)
    {
        if ($k === 0 && $p === 0) {
            return true;
        }
        $r = $this->resolveScope(self::scopeToken($k, $p));
        if ($r === null || $r['kingdom_id'] !== $k) {
            return $this->fail('Unknown scope.');
        }
        return true;
    }
}
