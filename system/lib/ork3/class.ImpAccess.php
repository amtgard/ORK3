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
            $r = $this->row('SELECT kingdom_id, name FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . $id);
            return $r === null ? null
                : ['kingdom_id' => (int) $r['kingdom_id'], 'park_id' => 0, 'name' => (string) $r['name'], 'token' => 'k' . $id];
        }
        $r = $this->row('SELECT park_id, kingdom_id, name FROM ' . DB_PREFIX . 'park WHERE park_id = ' . $id);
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
        $r = $this->row('SELECT parent_kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . $k);
        return $r === null ? 0 : (int) $r['parent_kingdom_id'];
    }

    // -----------------------------------------------------------------------
    // Roles
    // -----------------------------------------------------------------------

    private function isAdmin(int $uid): bool
    {
        return $uid > 0 && (bool) Ork3::$Lib->authorization->HasAuthority($uid, AUTH_ADMIN, 0, AUTH_ADMIN);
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
            return (bool) Ork3::$Lib->authorization->HasAuthority($uid, AUTH_PARK, $p, AUTH_CREATE);
        }
        if ($k > 0) {
            return (bool) Ork3::$Lib->authorization->HasAuthority($uid, AUTH_KINGDOM, $k, AUTH_CREATE);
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
        return $this->row(
            'SELECT 1 AS hit FROM ' . DB_PREFIX . 'imp_member
              WHERE kingdom_id = ' . $k . ' AND park_id = ' . $p . ' AND mundane_id = ' . $uid
        ) !== null;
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
        return $this->row('SELECT 1 AS hit FROM ' . DB_PREFIX . 'imp_enabled WHERE kingdom_id = ' . $k) !== null;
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
        if (!$ok) {
            return $this->fail('Could not remove the member.');
        }
        $this->audit('revoke', ['kingdom_id' => $k, 'park_id' => $p, 'mundane_id' => $mundaneId], 'imp_member', $mundaneId, ['role' => 'member'], null);
        return $this->ok();
    }

    /** @return list<array{mundane_id:int, persona:string, granted_by_persona:string, granted_at:string}> */
    public function members(int $k, int $p): array
    {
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
