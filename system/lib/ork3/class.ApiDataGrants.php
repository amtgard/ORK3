<?php

/**
 * Authorization grants for API v2 (Phase 3 W-08; orkservice/Api/src/V2/Support/GrantRoutes.php). The scoped grant lists,
 * the global-admin list, and the two write wrappers over Authorization::AddAuthorization / RemoveAuthorization. New SQL for
 * grants lives here, never in the API layer: bound parameters only (gate 5), public methods carry an underscore, the
 * constructor does no I/O.
 *
 * Scope of a row (P3-13). A grant row has four scope columns; its scope is the most specific non-zero one in the order
 * event, unit, park, kingdom, exactly the `grant` fact's rule (ApiFacts::child_scope), so every row a scoped list shows is
 * the row the matching DELETE path accepts, and a row of one type never appears under another type's path. A row with
 * every scope column zero is `ork` (the global-admin grant when its role is admin).
 *
 * Domain calls (P3-06, P3-18). Both wrappers go through `Ork3::$Lib->authorization`, which is the masked instance on a
 * write whose key lacks `admin:write` (U-P3-2), so the domain's own HasAuthority sees exactly what the policy saw. Both
 * return the standard FLAT shape: 0; -1 -> 404; 3 -> 409; 4 -> 422; 5 -> 403.
 */
class ApiDataGrants extends Ork3
{
    /** Hard cap on one scope's list (production: at most about 20 grants on one org; the global-admin list is about 10). */
    public const MAX_LIST = 500;

    /** Seconds to wait for the per-grantee named lock that serialises the duplicate check and the insert. */
    private const LOCK_WAIT = 5;

    /** Retry-After (seconds) the handler sends with its 503 when the lock is busy. */
    public const BUSY_RETRY_AFTER = 5;

    /** API scope type => the domain's scope type (the AUTH_* constants of class.Authorization.php). */
    private const DOMAIN_TYPE = ['park' => 'Park', 'kingdom' => 'Kingdom', 'event' => 'Event', 'unit' => 'Unit'];

    /** The scope types a list, a lookup or a grant may name. */
    private const SCOPE_TYPES = ['event', 'unit', 'park', 'kingdom'];

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Every grant whose scope is `$type` `$id` (see the class comment for the precedence), with the holder's persona and the
     * office the grant backs, ordered by persona then id, capped at MAX_LIST. Officer-tier fields only: never a username or
     * a real name (P3-30e; Report::GetAuthorizations and Park::GetParkAuthorizations are not used).
     *
     * @return list<array{authorization_id:int,role:string,player_id:int,persona:?string,officer_role:?string,is_office:bool,scope_type:string,scope_id:int,modified:?string}>
     */
    public function grant_list(string $type, int $id): array
    {
        if (!in_array($type, self::SCOPE_TYPES, true) || $id <= 0) {
            return [];
        }
        $this->db->Clear();
        $this->db->sid = $id;
        $rs = $this->db->DataSet($this->listSql($this->scopeWhere($type)));
        $this->assertOk($rs, 'grant_list');
        return $this->mapRows($rs, $type, $id);
    }

    /**
     * The global-admin grants: role `admin` with every scope column zero (the grants HasAuthority's short-circuit honours),
     * ordered by persona then id, capped at MAX_LIST. No username, real name, login or credit dates.
     *
     * @return list<array{authorization_id:int,role:string,player_id:int,persona:?string,officer_role:?string,is_office:bool,scope_type:string,scope_id:int,modified:?string}>
     */
    public function global_admin_list(): array
    {
        $this->db->Clear();
        $rs = $this->db->DataSet($this->listSql("a.role = 'admin' AND a.park_id = 0 AND a.kingdom_id = 0 AND a.event_id = 0 AND a.unit_id = 0"));
        $this->assertOk($rs, 'global_admin_list');
        return $this->mapRows($rs, 'ork', 0);
    }

    /**
     * The authorization roster REPORT of one org (GET /v2/reports/rosters/authorizations; replaces Report::GetAuthorizations,
     * which concatenated the id through the no-op escape). Unlike `grant_list` it keeps the report's semantics: a row is
     * listed under EVERY scope column it names (a park-plus-event row appears in both reports), once per office it backs
     * (the officer join is not grouped), ordered by the office (`o.role`, NULL first) then id, as the legacy `ORDER BY
     * <scope name>, o.role` did (the scope name is the same on every row). Rows without a holder or with a role outside
     * edit/create/admin are left out (the resource dropped them), capped at MAX_LIST.
     *
     * Real names: as the legacy method, only when the viewer holds `edit` over the org (`HasAuthority`, so an ORK admin too)
     * and the holder is not restricted; '' otherwise. Never a username.
     *
     * @return list<array{authorization_id:int,player_id:int,role:string,persona:string,officer_role:?string,given_name:string,surname:string}>
     */
    public function roster_authorizations(string $type, int $id, int $viewer_id): array
    {
        $column = $this->scopeColumn($type);
        if ($column === '' || $id <= 0) {
            return [];
        }
        $names = $viewer_id > 0 && Ork3::$Lib->authorization->HasAuthority($viewer_id, self::DOMAIN_TYPE[$type], $id, AUTH_EDIT);
        $this->db->Clear();
        $this->db->sid = $id;
        $rs = $this->db->DataSet(
            'SELECT a.authorization_id, a.mundane_id, a.role, m.persona, m.given_name, m.surname, m.restricted, o.role AS officer_role'
            . ' FROM ' . DB_PREFIX . 'authorization a'
            . ' LEFT JOIN ' . DB_PREFIX . 'officer o ON o.authorization_id = a.authorization_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = a.mundane_id'
            . ' WHERE ' . $column . " = :sid AND a.mundane_id > 0 AND a.role IN ('edit', 'create', 'admin')"
            . ' ORDER BY o.role, a.authorization_id'
            . ' LIMIT ' . self::MAX_LIST
        );
        $this->assertOk($rs, 'roster_authorizations');
        $out = [];
        while ($rs && $rs->Next()) {
            $r = $rs->CurrentFieldSet();
            $show = $names && (int)($r['restricted'] ?? 0) === 0;
            $out[] = [
                'authorization_id' => (int)$r['authorization_id'],
                'player_id' => (int)$r['mundane_id'],
                'role' => (string)$r['role'],
                'persona' => (string)($r['persona'] ?? ''),
                'officer_role' => isset($r['officer_role']) ? (string)$r['officer_role'] : null,
                'given_name' => $show ? (string)($r['given_name'] ?? '') : '',
                'surname' => $show ? (string)($r['surname'] ?? '') : '',
            ];
        }
        return $out;
    }

    /** One grant of the scope as grant_list maps it, or null when the grant is not one of that scope's. */
    public function grant_of_scope(string $type, int $id, int $authorization_id): ?array
    {
        if (!in_array($type, self::SCOPE_TYPES, true) || $id <= 0 || $authorization_id <= 0) {
            return null;
        }
        $this->db->Clear();
        $this->db->sid = $id;
        $this->db->aid = $authorization_id;
        $rs = $this->db->DataSet($this->listSql($this->scopeWhere($type) . ' AND a.authorization_id = :aid'));
        $this->assertOk($rs, 'grant_of_scope');
        return $this->mapRows($rs, $type, $id)[0] ?? null;
    }

    /**
     * Authorization::AddAuthorization through a wrapper (P3-30, P3-18), with the website's DangerAudit row
     * (`Model_Authorization::audit`, controller.KingdomAjax.php addauth) written on success only. For a unit grant the
     * grantee is also added to the unit's roster as a Member, as controller.Unit.php addauth does (P3-30d).
     *
     * Request keys: Token, MundaneId, Type (park|kingdom|event|unit), Id, Role (edit|create). Keys sent to the domain:
     * Token, MundaneId, Type (the domain's constant), Id, Role. Unit::AddMember receives Token, UnitId, MundaneId,
     * Role 'Member', Title '', Active 'Active'.
     *
     * Status: 0 with Detail = the id of the grant row made; 4 for a role other than edit/create, a missing player or a Legend
     * (the handler refuses these first, with field errors); 3 when the player already holds exactly this grant; 5 as the
     * domain gave it; 1 when no id came back. When the named lock is not granted within LOCK_WAIT seconds the result is
     * status 1 with `Busy => true` (the handler answers 503 with Retry-After).
     */
    public function add_grant(array $request): array
    {
        $type = (string)($request['Type'] ?? '');
        $id = (int)($request['Id'] ?? 0);
        $player = (int)($request['MundaneId'] ?? 0);
        $role = (string)($request['Role'] ?? '');
        if (!isset(self::DOMAIN_TYPE[$type]) || $id <= 0 || $player <= 0 || !in_array($role, ['edit', 'create'], true)) {
            return InvalidParameter('Unsupported grant.');
        }
        if (!$this->player_exists($player)) {
            return InvalidParameter('There is no player with this id.');
        }
        if (Legend::isLegend($player)) {
            return InvalidParameter(Legend::REFUSED);
        }

        $locks = new ApiNamedLock();
        $name = self::grant_lock_name($player, $type, $id);
        if (!$locks->acquire_lock($name, self::LOCK_WAIT)) {
            return ['Status' => 1, 'Error' => 'Busy', 'Detail' => null, 'Busy' => true];
        }
        try {
            if ($this->holds_grant($player, $type, $id, $role)) {
                return ProcessingError('The player already holds this grant.');
            }
            $domainType = self::DOMAIN_TYPE[$type];
            $r = Ork3::$Lib->authorization->AddAuthorization([
                'Token' => (string)$request['Token'],
                'MundaneId' => $player,
                'Type' => $domainType,
                'Id' => $id,
                'Role' => $role,
            ]);
            if (!is_array($r) || !isset($r['Status']) || is_array($r['Status'])) {
                return ['Status' => 1, 'Error' => 'Unexpected result', 'Detail' => null];
            }
            if ((int)$r['Status'] !== 0) {
                return $r;
            }
            $authorization_id = (int)($r['Detail'] ?? 0);
            if ($authorization_id <= 0) {
                return ['Status' => 1, 'Error' => 'No grant id', 'Detail' => null];
            }
        } finally {
            $locks->release_all([$name]);
        }

        Ork3::$Lib->dangeraudit->audit(
            'Authorization::AddAuthorization',
            ['MundaneId' => $player, 'Type' => $domainType, 'Id' => $id, 'Role' => $role],
            'Player',
            $player,
            null,
            [
                'authorization_id' => $authorization_id,
                'mundane_id' => $player,
                'park_id' => $type === 'park' ? $id : 0,
                'kingdom_id' => $type === 'kingdom' ? $id : 0,
                'event_id' => $type === 'event' ? $id : 0,
                'unit_id' => $type === 'unit' ? $id : 0,
                'role' => $role,
            ]
        );

        if ($type === 'unit') {
            // Website parity (controller.Unit.php addauth): the result is not checked. An active member stays as they are
            // (the domain answers 4); a retired one is restored as a Member.
            (new Unit())->AddMember([
                'Token' => (string)$request['Token'],
                'UnitId' => $id,
                'MundaneId' => $player,
                'Role' => 'Member',
                'Title' => '',
                'Active' => 'Active',
            ]);
        }

        return Success($authorization_id);
    }

    /** The named lock that serialises one grantee's grants over one scope. Public for the tests. */
    public static function grant_lock_name(int $player_id, string $type, int $id): string
    {
        return ApiNamedLock::lock_name('authgrant:' . $player_id . ':' . $type . ':' . $id);
    }

    /**
     * Authorization::RemoveAuthorization through a wrapper (P3-30b, P3-06). The domain writes its own DangerAudit row, so
     * none is added here (P3-18). Before the call:
     *   - an unknown grant is -1 (404);
     *   - a grant that backs an officer seat is 3 (409), the domain's own refusal, answered without calling it;
     *   - a row naming more than one scope needs `create` over EVERY scope it names (5 otherwise). The domain checks only
     *     the scope it ranks first (a park-and-event row is checked on the event alone), and HasAuthority honours the row
     *     for each column it names, so without this a holder of one scope could strip authority over another.
     * The domain's 4 (officer-backed, a race) becomes 3 and its 3 for an unknown row becomes -1.
     *
     * Request keys: Token, AuthorizationId. Keys sent to the domain: Token, AuthorizationId.
     */
    public function remove_grant(array $request, int $actor_id): array
    {
        $authorization_id = (int)($request['AuthorizationId'] ?? 0);
        $row = $this->grant_row($authorization_id);
        if ($row === null) {
            return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
        }
        if ($row['officer_backed']) {
            return ProcessingError('This grant backs an officer seat; vacate the office to release it.');
        }
        $auth = Ork3::$Lib->authorization;
        foreach (['park_id' => 'Park', 'kingdom_id' => 'Kingdom', 'event_id' => 'Event', 'unit_id' => 'Unit'] as $col => $domainType) {
            if ($row[$col] > 0 && !$auth->HasAuthority($actor_id, $domainType, $row[$col], 'create')) {
                return NoAuthorization();
            }
        }

        $r = $auth->RemoveAuthorization(['Token' => (string)$request['Token'], 'AuthorizationId' => $authorization_id]);
        if (!is_array($r) || !isset($r['Status']) || is_array($r['Status'])) {
            return ['Status' => 1, 'Error' => 'Unexpected result', 'Detail' => null];
        }
        switch ((int)$r['Status']) {
            case 0:
                return Success();
            case 4:
                return ProcessingError('This grant backs an officer seat; vacate the office to release it.');
            case 3:
                return ['Status' => -1, 'Error' => 'Not found', 'Detail' => null];
            default:
                return $r;
        }
    }

    /**
     * One grant row by id: its four scope columns, holder, role, and whether an officer seat points at it. Null when unknown.
     *
     * @return array{authorization_id:int,mundane_id:int,park_id:int,kingdom_id:int,event_id:int,unit_id:int,role:string,officer_backed:bool}|null
     */
    public function grant_row(int $authorization_id): ?array
    {
        if ($authorization_id <= 0) {
            return null;
        }
        $this->db->Clear();
        $this->db->aid = $authorization_id;
        $rs = $this->db->DataSet(
            'SELECT a.authorization_id, a.mundane_id, a.park_id, a.kingdom_id, a.event_id, a.unit_id, a.role,'
            . ' (SELECT COUNT(*) FROM ' . DB_PREFIX . 'officer o WHERE o.authorization_id = a.authorization_id) AS seats'
            . ' FROM ' . DB_PREFIX . 'authorization a WHERE a.authorization_id = :aid'
        );
        $this->assertOk($rs, 'grant_row');
        if (!$rs || !$rs->Next()) {
            return null;
        }
        $r = $rs->CurrentFieldSet();
        return [
            'authorization_id' => (int)$r['authorization_id'],
            'mundane_id' => (int)$r['mundane_id'],
            'park_id' => (int)$r['park_id'],
            'kingdom_id' => (int)$r['kingdom_id'],
            'event_id' => (int)$r['event_id'],
            'unit_id' => (int)$r['unit_id'],
            'role' => (string)$r['role'],
            'officer_backed' => (int)$r['seats'] > 0,
        ];
    }

    /** Whether the player already holds exactly this role over exactly this scope (same precedence as grant_list). */
    public function holds_grant(int $player_id, string $type, int $id, string $role): bool
    {
        if (!in_array($type, self::SCOPE_TYPES, true)) {
            return false;
        }
        $this->db->Clear();
        $this->db->sid = $id;
        $this->db->mid = $player_id;
        $this->db->role = $role;
        $rs = $this->db->DataSet(
            'SELECT a.authorization_id FROM ' . DB_PREFIX . 'authorization a WHERE a.mundane_id = :mid AND a.role = :role AND '
            . $this->scopeWhere($type) . ' LIMIT 1'
        );
        $this->assertOk($rs, 'holds_grant');
        return $rs && $rs->Next();
    }

    private function player_exists(int $player_id): bool
    {
        $this->db->Clear();
        $this->db->mid = $player_id;
        $rs = $this->db->DataSet('SELECT mundane_id FROM ' . DB_PREFIX . 'mundane WHERE mundane_id = :mid');
        $this->assertOk($rs, 'player_exists');
        return $rs && $rs->Next();
    }

    /**
     * The WHERE clause of one scope type: the type's column, and the more specific columns zero (the `grant` fact's
     * precedence: event, unit, park, kingdom). Literals only; `:sid` is bound by the caller.
     */
    private function scopeWhere(string $type): string
    {
        if ($type === 'event') {
            return 'a.event_id = :sid';
        }
        if ($type === 'unit') {
            return 'a.unit_id = :sid AND a.event_id = 0';
        }
        if ($type === 'park') {
            return 'a.park_id = :sid AND a.event_id = 0 AND a.unit_id = 0';
        }
        if ($type === 'kingdom') {
            return 'a.kingdom_id = :sid AND a.park_id = 0 AND a.event_id = 0 AND a.unit_id = 0';
        }
        return '1 = 0';
    }

    /** The one scope column the roster report filters on (any row naming the scope, whatever else it names); '' for none. */
    private function scopeColumn(string $type): string
    {
        if ($type === 'park') {
            return 'a.park_id';
        }
        if ($type === 'kingdom') {
            return 'a.kingdom_id';
        }
        if ($type === 'event') {
            return 'a.event_id';
        }
        if ($type === 'unit') {
            return 'a.unit_id';
        }
        return '';
    }

    /** The list query over one WHERE clause built only from this class's constants and bound names. */
    private function listSql(string $where): string
    {
        return 'SELECT a.authorization_id, a.mundane_id, a.role, a.modified, m.persona, MIN(o.role) AS officer_role, COUNT(o.officer_id) AS seats'
            . ' FROM ' . DB_PREFIX . 'authorization a'
            . ' LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = a.mundane_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'officer o ON o.authorization_id = a.authorization_id'
            . ' WHERE ' . $where
            . ' GROUP BY a.authorization_id, a.mundane_id, a.role, a.modified, m.persona'
            . ' ORDER BY m.persona, a.authorization_id'
            . ' LIMIT ' . self::MAX_LIST;
    }

    private function mapRows($rs, string $type, int $id): array
    {
        $out = [];
        while ($rs && $rs->Next()) {
            $r = $rs->CurrentFieldSet();
            $modified = (string)($r['modified'] ?? '');
            $out[] = [
                'authorization_id' => (int)$r['authorization_id'],
                'role' => (string)$r['role'],
                'player_id' => (int)$r['mundane_id'],
                'persona' => isset($r['persona']) && $r['persona'] !== '' ? (string)$r['persona'] : null,
                'officer_role' => isset($r['officer_role']) && $r['officer_role'] !== '' ? (string)$r['officer_role'] : null,
                'is_office' => (int)($r['seats'] ?? 0) > 0,
                'scope_type' => $type,
                'scope_id' => $id,
                'modified' => ($modified === '' || str_starts_with($modified, '0000')) ? null : $modified,
            ];
        }
        return $out;
    }

    /** A failed query never returns false (db->query() contract): read the SQLSTATE and throw. */
    private function assertOk($rs, string $what): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataGrants::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}
