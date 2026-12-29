<?php

/**
 * Circle of Knights Manager, the roster half: who a kingdom's knights are,
 * which of them are eligible to take part in the Circle, who may see and run
 * it, and the per-kingdom rules that decide eligibility.
 *
 * The candidate pipeline (watchlist through Knighted) lives in KnightCandidate.
 *
 * Eligibility is configurable per kingdom (ork_knight_circle_config; no row
 * means DEFAULTS). The rule evaluation itself, evaluateEligibility(), is pure:
 * it takes a bag of facts and a config and says Eligible plus the reasons,
 * so it is unit-tested without a database. The roster gathers the facts in ONE
 * query (aggregate subqueries for attendance, dues and holdings), reusing the
 * attendance and dues scoping of Report::GetVotingEligible: kingdom scope is by
 * PARK membership (attendance.kingdom_id is a point-in-time snapshot that goes
 * wrong when a park changes kingdom), plus kingdom-only events (park_id = 0).
 *
 * Authority. ORK admins can do everything. The kingdom's Guildmaster of Knights
 * (GMoK) and its deputies (ork_knight_circle_admin) view and manage. Kingdom
 * CREATE may view and appoint the GMoK and deputies. The GMoK may also add
 * deputies and remove deputy rows (never a GMoK row); deputies appoint no one.
 * Kingdom EDIT officers may view. Resident knights may view. Everyone else sees nothing.
 *
 * A GMoK's or deputy's row only counts while they are active, not suspended, not a
 * Legend and live in the kingdom or one of its principalities; it works again if
 * that comes back. Suspended players are left out of the Circle altogether: not on
 * the roster, not on the board, not suggested, not addable.
 *
 * startup.php instantiates every class in this directory, so
 * Ork3::$Lib->knightcircle exists. What keeps these methods, which take a caller
 * uid and not a token, off the JSON gateway is the explicit class list in
 * orkservice/Json/index.php, where KnightCircle must never be added. Callers
 * reach it through Model_KnightCircle.
 *
 * Envelope: ['Status' => 0, ...] ok; 1 bad request; 3 not authorized.
 */
class KnightCircle
{
    /** Knighthood award_id => short name (mirrors Award::GetKnightAwardMap(); a unit test keeps them equal). */
    public const ORDERS = [
        17  => 'Flame',
        18  => 'Crown',
        19  => 'Serpent',
        20  => 'Sword',
        245 => 'Battle',
    ];

    /** Knighthood award_id => display name. */
    public const ORDER_NAMES = [
        17  => 'Knight of the Flame',
        18  => 'Knight of the Crown',
        19  => 'Knight of the Serpent',
        20  => 'Knight of the Sword',
        245 => 'Knight of Battle',
    ];

    /**
     * Ladder award_id => the knighthood that ladder leads to. Mirrors the private
     * Report::ladderKnightGroupMap (which is keyed by ladder NAME); a unit test
     * keeps the two in step.
     */
    public const LADDER_ORDER = [
        21  => 17,  // Rose    -> Flame
        22  => 17,  // Smith   -> Flame
        23  => 17,  // Lion    -> Flame
        24  => 19,  // Owl     -> Serpent
        25  => 19,  // Dragon  -> Serpent
        26  => 19,  // Garber  -> Serpent
        27  => 20,  // Warrior -> Sword
        239 => 18,  // Crown   -> Crown
        243 => 245, // Battle  -> Battle
    ];

    /** What a kingdom with no ork_knight_circle_config row gets. The keys are that table's columns. */
    public const DEFAULTS = [
        'min_signins'              => 6,
        'window_months'            => 6,
        'signin_mode'              => 'count',
        'signin_scope'             => 'kingdom',
        'online_mode'              => 'kingdom_setting',
        'require_dues'             => 1,
        'dues_scope'               => 'kingdom',
        'require_waiver'           => 0,
        'require_residence'        => 1,
        'include_principalities'   => 1,
        'min_knight_months'        => 0,
        'use_kingdom_voting_rules' => 0,
        'watchlist_min_rank'       => 9,
        'officers_see_pipeline'    => 1,
        'caveat'                   => '',
    ];

    private const BOOL_KEYS = [
        'require_dues', 'require_waiver', 'require_residence', 'include_principalities',
        'use_kingdom_voting_rules', 'officers_see_pipeline',
    ];

    private const ENUMS = [
        'signin_mode'  => ['count', 'days', 'weeks'],
        'signin_scope' => ['kingdom', 'anywhere'],
        'online_mode'  => ['kingdom_setting', 'include', 'exclude'],
        'dues_scope'   => ['kingdom', 'anywhere'],
    ];

    /** key => [min, max, label] */
    public const RANGES = [
        'min_signins'       => [0, 52, 'Minimum sign-ins'],
        'window_months'     => [1, 24, 'Window (months)'],
        'min_knight_months' => [0, 600, 'Minimum months as a knight'],
        'watchlist_min_rank' => [1, 12, 'Watchlist minimum ladder rank'],
    ];

    private const CACHE_CALL = 'KnightCircle.roster';
    private const CACHE_TTL = 300;
    private const CAVEAT_MAX = 1000;

    private $db;

    public function __construct()
    {
        global $DB;
        $this->db = $DB;
    }

    // -----------------------------------------------------------------------
    // Authority
    // -----------------------------------------------------------------------

    /** A global ORK admin: an unscoped admin authorization row. */
    public function isOrkAdmin(int $uid): bool
    {
        return $uid > 0 && (bool) Ork3::$Lib->authorization->HasAuthority($uid, AUTH_ADMIN, 0, AUTH_ADMIN);
    }

    /** May $uid appoint the GMoK and deputies? Kingdom CREATE (ADMIN passes, EDIT does not), or an ORK admin. */
    public function canAppoint(int $uid, int $kingdomId): bool
    {
        if ($uid <= 0 || !valid_id($kingdomId)) {
            return false;
        }
        return (bool) Ork3::$Lib->authorization->HasAuthority($uid, AUTH_KINGDOM, $kingdomId, AUTH_CREATE)
            || $this->isOrkAdmin($uid);
    }

    /**
     * SQL condition: the player (alias $m) is neither banned nor suspended today. A suspension whose
     * end date has passed no longer counts, even before the ORK clears the flag.
     */
    public static function notSuspendedSql(string $m = 'm'): string
    {
        return '(COALESCE(' . $m . '.penalty_box, 0) = 0 AND COALESCE(' . $m . '.suspended = 1 AND (' . $m . '.suspended_until IS NULL OR ' . $m . ".suspended_until = '0000-00-00'"
            . ' OR ' . $m . '.suspended_until >= CURDATE()), 0) = 0)';
    }

    /** SQL condition: the player (alias m) is active, not a Legend, and neither banned nor suspended today. */
    public static function goodStandingSql(): string
    {
        return 'm.active = 1 AND m.is_legend = 0 AND ' . self::notSuspendedSql();
    }

    /** $uid's Circle office in this kingdom ('gmok', 'deputy' or ''), while they are in good standing and live here. */
    private function officeOf(int $uid, int $kingdomId): string
    {
        if ($uid <= 0 || !valid_id($kingdomId)) {
            return '';
        }
        // Before Clear(): this lookup queries too, and would leave its bindings on the handle.
        $family = implode(',', $this->kingdomFamily($kingdomId));
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT a.role FROM ' . DB_PREFIX . 'knight_circle_admin a
             JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = a.mundane_id
             WHERE a.kingdom_id = ' . (int) $kingdomId . ' AND a.mundane_id = ' . (int) $uid . '
               AND ' . self::goodStandingSql() . '
               AND m.kingdom_id IN (' . $family . ') LIMIT 1'
        );
        return ($rs && $rs->Next()) ? (string) $rs->role : '';
    }

    /** Is $uid this kingdom's Guildmaster of Knights? ORK admins are not, by this test. */
    public function isGmok(int $uid, int $kingdomId): bool
    {
        return $this->officeOf($uid, $kingdomId) === 'gmok';
    }

    /** May $uid add deputies and remove deputy rows? Whoever may appoint, or the kingdom's own GMoK. */
    public function canDeputize(int $uid, int $kingdomId): bool
    {
        return $this->canAppoint($uid, $kingdomId) || $this->isGmok($uid, $kingdomId);
    }

    /** The kingdom's GMoK or one of its deputies, or an ORK admin. */
    public function isCircleAdmin(int $uid, int $kingdomId): bool
    {
        if ($uid <= 0 || !valid_id($kingdomId)) {
            return false;
        }
        return $this->isOrkAdmin($uid) || $this->officeOf($uid, $kingdomId) !== '';
    }

    /** Is $uid an active, non-Legend, unsuspended player who lives in the Circle's kingdoms and holds a live knighthood? */
    public function isResidentKnight(int $uid, int $kingdomId): bool
    {
        if ($uid <= 0 || !valid_id($kingdomId)) {
            return false;
        }
        $family = $this->kingdomFamily($kingdomId, (bool) $this->config($kingdomId)['include_principalities']);
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT m.mundane_id FROM ' . DB_PREFIX . 'mundane m
             WHERE m.mundane_id = ' . (int) $uid . ' AND m.kingdom_id IN (' . implode(',', $family) . ')
               AND ' . self::goodStandingSql() . '
               AND EXISTS (' . self::holdingsSql(' AND ma.mundane_id = ' . $uid) . ') LIMIT 1'
        );
        return (bool) ($rs && $rs->Next());
    }

    /** What may $uid do in this kingdom's Circle? */
    public function access(int $uid, int $kingdomId): array
    {
        $none = [
            'CanView' => false, 'CanManage' => false, 'CanAppoint' => false, 'CanDeputize' => false,
            'IsKnight' => false, 'IsOfficer' => false, 'IsOrkAdmin' => false,
        ];
        if ($uid <= 0 || !valid_id($kingdomId)) {
            return $none;
        }
        $orkAdmin    = $this->isOrkAdmin($uid);
        $office      = $orkAdmin ? '' : $this->officeOf($uid, $kingdomId);
        $canAppoint  = $orkAdmin || $this->canAppoint($uid, $kingdomId);
        $canManage   = $orkAdmin || $office !== '';
        $officer     = $orkAdmin
            || (bool) Ork3::$Lib->authorization->HasAuthority($uid, AUTH_KINGDOM, $kingdomId, AUTH_EDIT);
        $knight      = $this->isResidentKnight($uid, $kingdomId);
        return [
            'CanView'     => $canManage || $canAppoint || $officer || $knight,
            'CanManage'   => $canManage,
            'CanAppoint'  => $canAppoint,
            'CanDeputize' => $canAppoint || $office === 'gmok',
            'IsKnight'    => $knight,
            'IsOfficer'   => $officer,
            'IsOrkAdmin'  => $orkAdmin,
        ];
    }

    // -----------------------------------------------------------------------
    // Order maps
    // -----------------------------------------------------------------------

    /**
     * Master award_id => the knighthood it leads to, derived from LADDER_ORDER and
     * Award::GetLadderMasterMap(): 1,2,3 => 17; 4,5,6 => 19; 12 => 20; 240 => 18; 244 => 245.
     *
     * @return array<int,int>
     */
    public static function masterOrderMap(): array
    {
        $map    = [];
        $ladder = Award::GetLadderMasterMap();
        foreach (self::LADDER_ORDER as $ladderId => $orderId) {
            foreach ((array) ($ladder[$ladderId]['MasterAwardIds'] ?? []) as $masterId) {
                $map[(int) $masterId] = (int) $orderId;
            }
        }
        return $map;
    }

    /**
     * The kingdoms a Circle covers: the kingdom, plus its principalities when asked.
     * The Circle's own "Include principalities" setting decides; the kingdom's
     * separate statistics setting plays no part.
     *
     * @return int[]
     */
    public function kingdomFamily(int $kingdomId, bool $includePrincipalities = true): array
    {
        if (!$includePrincipalities) {
            return [$kingdomId];
        }
        return array_values(array_unique(array_map('intval', Ork3::$Lib->kingdom->GetFamilyKingdomIds($kingdomId))));
    }

    // -----------------------------------------------------------------------
    // Config
    // -----------------------------------------------------------------------

    /** The kingdom's rules: DEFAULTS overlaid with its stored row. Plain keys of DEFAULTS, ints for flags. */
    public function config(int $kingdomId): array
    {
        $config = self::DEFAULTS;
        if (!valid_id($kingdomId)) {
            return $config;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT * FROM ' . DB_PREFIX . 'knight_circle_config WHERE kingdom_id = ' . (int) $kingdomId . ' LIMIT 1'
        );
        if ($rs && $rs->Next()) {
            foreach (self::DEFAULTS as $key => $default) {
                $v = $rs->$key;
                if ($v !== null) {
                    $config[$key] = is_int($default) ? (int) $v : (string) $v;
                }
            }
        }
        return $config;
    }

    /**
     * Validate and normalise config input over $base (default DEFAULTS). Pure.
     * Unknown keys are ignored. Enums are whitelisted, numbers range-checked,
     * flags coerced, the caveat trimmed and capped.
     *
     * @return array{ok: bool, config: array, error: string}
     */
    public static function normalizeConfig(array $input, ?array $base = null): array
    {
        $config = array_merge(self::DEFAULTS, $base ?? []);
        $config = array_intersect_key($config, self::DEFAULTS);

        foreach (self::ENUMS as $key => $allowed) {
            if (array_key_exists($key, $input)) {
                $v = is_scalar($input[$key]) ? strtolower(trim((string) $input[$key])) : '';
                if (!in_array($v, $allowed, true)) {
                    return ['ok' => false, 'config' => $config, 'error' => 'Invalid value for ' . $key . '.'];
                }
                $config[$key] = $v;
            }
        }
        foreach (self::RANGES as $key => [$min, $max, $label]) {
            if (array_key_exists($key, $input)) {
                $raw = $input[$key];
                if (!is_scalar($raw) || !preg_match('/^\s*-?\d+\s*$/', (string) $raw)) {
                    return ['ok' => false, 'config' => $config, 'error' => $label . ' must be a whole number.'];
                }
                $n = (int) trim((string) $raw);
                if ($n < $min || $n > $max) {
                    return ['ok' => false, 'config' => $config, 'error' => $label . ' must be between ' . $min . ' and ' . $max . '.'];
                }
                $config[$key] = $n;
            }
        }
        foreach (self::BOOL_KEYS as $key) {
            if (array_key_exists($key, $input)) {
                $config[$key] = in_array(strtolower(trim((string) (is_scalar($input[$key]) ? $input[$key] : ''))), ['1', 'true', 'yes', 'on'], true) ? 1 : 0;
            }
        }
        if (array_key_exists('caveat', $input)) {
            $config['caveat'] = is_scalar($input['caveat']) ? mb_substr(trim((string) $input['caveat']), 0, self::CAVEAT_MAX) : '';
        }
        return ['ok' => true, 'config' => $config, 'error' => ''];
    }

    /** Save a kingdom's rules. Circle admin (GMoK, deputy) or ORK admin. Audited; busts the roster cache. */
    public function saveConfig(int $uid, int $kingdomId, array $fields): array
    {
        if (!$this->kingdomExists($kingdomId)) {
            return $this->fail('That Kingdom does not exist.');
        }
        if (!$this->isCircleAdmin($uid, $kingdomId)) {
            return $this->denied('Only the Circle of Knights officers can change its settings.');
        }
        $prior = $this->config($kingdomId);
        $norm  = self::normalizeConfig($fields, $prior);
        if (!$norm['ok']) {
            return $this->fail($norm['error']);
        }
        $c = $norm['config'];
        $values  = [];
        $updates = [];
        foreach (self::DEFAULTS as $key => $default) {
            $values[]  = is_int($default) ? (int) $c[$key] : "'" . $this->esc($c[$key]) . "'";
            $updates[] = $key . ' = VALUES(' . $key . ')';
        }
        $this->db->Clear();
        $ok = $this->db->ExecuteChecked(
            'INSERT INTO ' . DB_PREFIX . 'knight_circle_config (kingdom_id, ' . implode(', ', array_keys(self::DEFAULTS)) . ', updated_by, updated_at)
             VALUES (' . (int) $kingdomId . ', ' . implode(', ', $values) . ', ' . (int) $uid . ', NOW())
             ON DUPLICATE KEY UPDATE ' . implode(', ', $updates) . ', updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)'
        );
        if ($ok === false) {
            return $this->fail('Could not save the settings.');
        }
        $this->bustRoster($kingdomId);
        $this->audit('saveConfig', ['KingdomId' => $kingdomId, 'by_whom_id' => $uid], 'Kingdom', $kingdomId, $prior, $c);
        return ['Status' => 0, 'Config' => $c];
    }

    // -----------------------------------------------------------------------
    // Circle officers (GMoK and deputies)
    // -----------------------------------------------------------------------

    /**
     * The kingdoms $uid is sitting Monarch or Prime Minister of whose Circle has no
     * GMoK named, for the My Amtgard to-do. Principalities are left out: the
     * kingdom's Circle covers them. Someone who could not name a GMoK is not asked to.
     *
     * @return list<array{KingdomId:int,KingdomName:string}>
     */
    public function kingdomsWithoutGmok(int $uid): array
    {
        if ($uid <= 0) {
            return [];
        }
        $out = [];
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT DISTINCT k.kingdom_id, k.name FROM ' . DB_PREFIX . 'officer o
             JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = o.kingdom_id
             LEFT JOIN ' . DB_PREFIX . "knight_circle_admin a ON a.kingdom_id = k.kingdom_id AND a.role = 'gmok'
             WHERE o.mundane_id = " . $uid . " AND o.park_id = 0 AND o.role IN ('Monarch', 'Prime Minister')
               AND k.active = 'Active' AND k.parent_kingdom_id = 0 AND a.circle_admin_id IS NULL
             ORDER BY k.name"
        );
        if ($rs) {
            while ($rs->Next()) {
                $out[] = ['KingdomId' => (int) $rs->kingdom_id, 'KingdomName' => (string) $rs->name];
            }
        }
        return array_values(array_filter($out, fn ($k) => $this->canAppoint($uid, $k['KingdomId'])));
    }

    /**
     * The kingdom's GMoK and deputies. Anyone who may view the Circle.
     * Rows: CircleAdminId, MundaneId, Persona, Role, Lapsed ('' or why the office is
     * not in force), AddedBy, AddedAt. GMoK first.
     */
    public function admins(int $uid, int $kingdomId): array
    {
        if (!valid_id($kingdomId)) {
            return $this->fail('That Kingdom does not exist.');
        }
        if (!$this->access($uid, $kingdomId)['CanView']) {
            return $this->denied('You cannot see this Kingdom\'s Circle of Knights.');
        }
        return ['Status' => 0, 'Admins' => $this->adminRows($kingdomId)];
    }

    /** Name (or replace) the kingdom's Guildmaster of Knights. Kingdom CREATE or ORK admin. Target must hold a knighthood unless the caller is an ORK admin. */
    public function setGmok(int $uid, int $kingdomId, int $mundaneId): array
    {
        $gate = $this->appointGate($uid, $kingdomId, $mundaneId);
        if ($gate !== null) {
            return $gate;
        }
        $bar = $this->officeBar($kingdomId, $mundaneId);
        if ($bar !== null) {
            return $this->fail($bar);
        }
        if (!$this->isOrkAdmin($uid) && !$this->holdsKnighthood($mundaneId)) {
            return $this->fail('The Guildmaster of Knights must hold a knighthood.');
        }
        // Both statements or neither; the lock keeps two appointments at once from leaving two GMoKs.
        $this->db->BeginTrans();
        $this->db->Clear();
        $this->db->DataSet('SELECT circle_admin_id FROM ' . DB_PREFIX . 'knight_circle_admin WHERE kingdom_id = ' . (int) $kingdomId . ' FOR UPDATE');
        $prior = $this->adminRows($kingdomId);
        $this->db->Clear();
        $ok = $this->db->ExecuteChecked(
            'DELETE FROM ' . DB_PREFIX . "knight_circle_admin WHERE kingdom_id = " . (int) $kingdomId
            . " AND role = 'gmok' AND mundane_id <> " . (int) $mundaneId
        );
        if ($ok === false) {
            $this->db->RollbackTrans();
            return $this->fail('Could not replace the Guildmaster of Knights.');
        }
        $this->db->Clear();
        $ok = $this->db->ExecuteChecked(
            'INSERT INTO ' . DB_PREFIX . 'knight_circle_admin (kingdom_id, mundane_id, role, added_by, added_at)
             VALUES (' . (int) $kingdomId . ', ' . (int) $mundaneId . ", 'gmok', " . (int) $uid . ", NOW())
             ON DUPLICATE KEY UPDATE role = 'gmok'"
        );
        if ($ok === false) {
            $this->db->RollbackTrans();
            return $this->fail('Could not name the Guildmaster of Knights.');
        }
        if (!$this->db->CommitTrans()) {
            return $this->fail('Could not name the Guildmaster of Knights.');
        }
        $post = $this->adminRows($kingdomId);
        $this->audit('setGmok', ['KingdomId' => $kingdomId, 'MundaneId' => $mundaneId, 'by_whom_id' => $uid], 'Kingdom', $kingdomId, $prior, $post);
        return ['Status' => 0, 'Admins' => $post];
    }

    /** Add a deputy. Kingdom CREATE, ORK admin, or the kingdom's GMoK. A GMoK stays a GMoK; an existing deputy is a no-op. */
    public function addDeputy(int $uid, int $kingdomId, int $mundaneId): array
    {
        $gate = $this->appointGate($uid, $kingdomId, $mundaneId, true);
        if ($gate !== null) {
            return $gate;
        }
        $bar = $this->officeBar($kingdomId, $mundaneId);
        if ($bar !== null) {
            return $this->fail($bar);
        }
        $prior = $this->adminRows($kingdomId);
        $this->db->Clear();
        $ok = $this->db->ExecuteChecked(
            'INSERT IGNORE INTO ' . DB_PREFIX . 'knight_circle_admin (kingdom_id, mundane_id, role, added_by, added_at)
             VALUES (' . (int) $kingdomId . ', ' . (int) $mundaneId . ", 'deputy', " . (int) $uid . ', NOW())'
        );
        if ($ok === false) {
            return $this->fail('Could not add the deputy.');
        }
        $post = $this->adminRows($kingdomId);
        if ($post !== $prior) {
            $this->audit('addDeputy', ['KingdomId' => $kingdomId, 'MundaneId' => $mundaneId, 'by_whom_id' => $uid], 'Kingdom', $kingdomId, $prior, $post);
        }
        return ['Status' => 0, 'Admins' => $post];
    }

    /**
     * Remove the GMoK or a deputy by row id. Kingdom CREATE or ORK admin may remove
     * either; the kingdom's GMoK may remove deputy rows only. Idempotent.
     */
    public function removeAdmin(int $uid, int $kingdomId, int $circleAdminId): array
    {
        if (!valid_id($kingdomId)) {
            return $this->fail('That Kingdom does not exist.');
        }
        $canAppoint = $this->canAppoint($uid, $kingdomId);
        if (!$canAppoint && !$this->isGmok($uid, $kingdomId)) {
            return $this->denied('Only the Guildmaster of Knights, Kingdom officers with CREATE authority, or an ORK admin can remove Circle officers.');
        }
        $prior = $this->adminRows($kingdomId);
        $found = null;
        foreach ($prior as $row) {
            if ($row['CircleAdminId'] === $circleAdminId) {
                $found = $row;
            }
        }
        if ($found === null) {
            return ['Status' => 0, 'Admins' => $prior];
        }
        if ($found['Role'] !== 'deputy' && !$canAppoint) {
            return $this->denied('Only Kingdom officers with CREATE authority, or an ORK admin, can remove the Guildmaster of Knights.');
        }
        $this->db->Clear();
        $ok = $this->db->ExecuteChecked(
            'DELETE FROM ' . DB_PREFIX . 'knight_circle_admin WHERE circle_admin_id = ' . (int) $circleAdminId
            . ' AND kingdom_id = ' . (int) $kingdomId
        );
        if ($ok === false) {
            return $this->fail('Could not remove the Circle officer.');
        }
        $post = $this->adminRows($kingdomId);
        $this->audit('removeAdmin', ['KingdomId' => $kingdomId, 'CircleAdminId' => $circleAdminId, 'by_whom_id' => $uid], 'Kingdom', $kingdomId, $prior, $post);
        return ['Status' => 0, 'Admins' => $post];
    }

    // -----------------------------------------------------------------------
    // Roster
    // -----------------------------------------------------------------------

    /**
     * The Circle's roster. Anyone who may view it.
     *
     * Knights: active, unsuspended, non-Legend holders of a live knighthood whose home kingdom is
     * in the Circle's family (Resident true), plus non-resident knights with in-scope
     * sign-ins in the window (Resident false). Each row:
     *   MundaneId, Persona, ParkName, HomeKingdomId, Resident, Orders [{AwardId, Name}],
     *   SignIns, DuesPaid, DuesUntil, Waivered, KnightMonths (null when no dated
     *   knighthood), Eligible, Reasons [string].
     * Summary: ByOrder, all five orders with Count and Eligible.
     */
    public function roster(int $uid, int $kingdomId): array
    {
        if (!$this->kingdomExists($kingdomId)) {
            return $this->fail('That Kingdom does not exist.');
        }
        if (!$this->access($uid, $kingdomId)['CanView']) {
            return $this->denied('You cannot see this Kingdom\'s Circle of Knights.');
        }
        $config = $this->config($kingdomId);
        $full   = $this->rosterData($kingdomId, $config);

        $byOrder = array_fill_keys(array_keys(self::ORDERS), ['Count' => 0, 'Eligible' => 0]);
        foreach ($full['Knights'] as $k) {
            foreach ($k['Orders'] as $o) {
                $byOrder[$o['AwardId']]['Count']++;
                $byOrder[$o['AwardId']]['Eligible'] += $k['Eligible'] ? 1 : 0;
            }
        }
        return [
            'Status'      => 0,
            'Knights'     => $full['Knights'],
            'Summary'     => ['ByOrder' => $byOrder],
            'Config'      => $config,
            'WindowStart' => $full['WindowStart'],
        ];
    }

    /**
     * Pure eligibility rules. $facts: SignIns (int), DuesPaid, Waivered, Resident
     * (bools), KnightMonths (int|null; null = no dated knighthood, so the minimum is not
     * held against them), VotingOk (bool|null; null = no kingdom voting rules apply).
     * $config: the normalised config.
     *
     * @return array{Eligible: bool, Reasons: string[]}
     */
    public static function evaluateEligibility(array $facts, array $config): array
    {
        $config  = array_merge(self::DEFAULTS, $config);
        $reasons = [];

        $signins = (int) ($facts['SignIns'] ?? 0);
        $min     = (int) $config['min_signins'];
        if ($signins < $min) {
            $unit = ['count' => 'sign-in', 'days' => 'day', 'weeks' => 'week'][$config['signin_mode']] ?? 'sign-in';
            $reasons[] = 'Only ' . $signins . ' of ' . $min . ' required ' . $unit . ($min === 1 ? '' : 's')
                . ' in the last ' . (int) $config['window_months'] . ' month' . ((int) $config['window_months'] === 1 ? '' : 's') . '.';
        }
        if (!empty($config['require_dues']) && empty($facts['DuesPaid'])) {
            $reasons[] = 'Dues are not paid.';
        }
        if (!empty($config['require_waiver']) && empty($facts['Waivered'])) {
            $reasons[] = 'No waiver on file.';
        }
        if (!empty($config['require_residence']) && empty($facts['Resident'])) {
            $reasons[] = 'Not a resident of this Kingdom.';
        }
        $minMonths = (int) $config['min_knight_months'];
        if ($minMonths > 0 && isset($facts['KnightMonths']) && $facts['KnightMonths'] !== null && (int) $facts['KnightMonths'] < $minMonths) {
            $reasons[] = 'Knighted only ' . (int) $facts['KnightMonths'] . ' of ' . $minMonths . ' required months ago.';
        }
        if (!empty($config['use_kingdom_voting_rules']) && array_key_exists('VotingOk', $facts) && $facts['VotingOk'] === false) {
            $reasons[] = 'Not eligible to vote under the Kingdom\'s voting rules.';
        }
        return ['Eligible' => $reasons === [], 'Reasons' => $reasons];
    }

    /** Drop the cached roster (settings changed, or something that feeds it did). */
    public function bustRoster(int $kingdomId): void
    {
        Ork3::$Lib->ghettocache->bust(self::CACHE_CALL, $this->cacheKey($kingdomId));
    }

    /**
     * Drop every cached roster $mundaneId can be on, after their awards changed: their home
     * kingdom's and those they signed in with in the longest window, plus the parent kingdoms.
     */
    public function bustRostersFor(int $mundaneId): void
    {
        if ($mundaneId <= 0) {
            return;
        }
        $since = $this->windowStart(['window_months' => self::RANGES['window_months'][1], 'signin_mode' => 'weeks']);
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT k.kingdom_id, k.parent_kingdom_id
             FROM ' . DB_PREFIX . 'kingdom k
             JOIN (SELECT m.kingdom_id FROM ' . DB_PREFIX . 'mundane m WHERE m.mundane_id = ' . $mundaneId . '
                   UNION
                   SELECT COALESCE(p.kingdom_id, a.kingdom_id) FROM ' . DB_PREFIX . 'attendance a
                   LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = a.park_id
                   WHERE a.mundane_id = ' . $mundaneId . " AND a.date >= '" . $this->esc($since) . "') x ON x.kingdom_id = k.kingdom_id"
        );
        $kingdomIds = [];
        if ($rs) {
            while ($rs->Next()) {
                $kingdomIds[] = (int) $rs->kingdom_id;
                $kingdomIds[] = (int) $rs->parent_kingdom_id;
            }
        }
        foreach (array_unique(array_filter($kingdomIds)) as $kid) {
            $this->bustRoster($kid);
        }
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    private function cacheKey(int $kingdomId): string
    {
        return Ork3::$Lib->ghettocache->key(['KingdomId' => $kingdomId]);
    }

    /** The whole (unfiltered) roster for a kingdom under $config, cached. */
    private function rosterData(int $kingdomId, array $config): array
    {
        $key = $this->cacheKey($kingdomId);
        if (($cached = Ork3::$Lib->ghettocache->get(self::CACHE_CALL, $key, self::CACHE_TTL)) !== false && is_array($cached)) {
            return $cached;
        }
        return Ork3::$Lib->ghettocache->cache(self::CACHE_CALL, $key, $this->buildRoster($kingdomId, $config));
    }

    private function windowStart(array $config): string
    {
        $ts = strtotime('-' . (int) $config['window_months'] . ' months');
        if ($config['signin_mode'] === 'weeks') {
            // Snap back to the Monday that starts that week so the whole first week counts.
            $ts -= ((int) date('N', $ts) - 1) * 86400;
        }
        return date('Y-m-d', $ts);
    }

    /**
     * SQL for players' live knighthoods, one row per player and order: mundane_id, order_id,
     * awards_id (the earliest entered) and since (the earliest real date, or NULL).
     * $extraWhere: further conditions on the ork_awards row, alias ma.
     */
    public static function holdingsSql(string $extraWhere = ''): string
    {
        return 'SELECT ma.mundane_id, COALESCE(alias.award_id, ka.award_id) AS order_id, MIN(ma.awards_id) AS awards_id,
                       MIN(CASE WHEN ma.date >= \'1900-01-01\' THEN ma.date END) AS since
                FROM ' . DB_PREFIX . 'awards ma
                JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = ma.kingdomaward_id
                LEFT JOIN ' . DB_PREFIX . 'award alias ON alias.award_id = ma.alias_award_id
                WHERE COALESCE(alias.award_id, ka.award_id) IN (' . implode(',', array_keys(self::ORDERS)) . ')
                  AND (ma.revoked = 0 OR ma.revoked IS NULL)' . $extraWhere . '
                GROUP BY ma.mundane_id, COALESCE(alias.award_id, ka.award_id)';
    }

    /**
     * The attendance and dues scoping the roster's facts are counted under, for a
     * kingdom and config. Kingdom scope is by PARK membership plus kingdom-only
     * events (park_id = 0); online attendance follows the kingdom's own setting
     * unless the Circle overrides it, as GetVotingEligible does.
     *
     * @return array{family:int[], fam:string, start:string, inScope:string, attScope:string, expr:string, onlineJoin:string, online:string, duesLive:string}
     */
    private function factScope(int $kingdomId, array $config): array
    {
        $family = $this->kingdomFamily($kingdomId, (bool) $config['include_principalities']);
        $fam    = implode(',', array_map('intval', $family));

        $famParks = 'SELECT park_id FROM ' . DB_PREFIX . 'park WHERE kingdom_id IN (' . $fam . ')';
        $inScope  = '(a.park_id IN (' . $famParks . ') OR (a.park_id = 0 AND a.kingdom_id IN (' . $fam . ')))';

        $excludeOnline = $config['online_mode'] === 'exclude'
            || ($config['online_mode'] === 'kingdom_setting' && !Ork3::$Lib->kingdom->CountsOnlineAttendance($kingdomId));

        $duesPark = $config['dues_scope'] === 'anywhere' ? '' : ' AND d.park_id IN (' . $famParks . ')';

        return [
            'family'   => $family,
            'fam'      => $fam,
            'start'    => $this->windowStart($config),
            'inScope'  => $inScope,
            'attScope' => $config['signin_scope'] === 'anywhere' ? '1 = 1' : $inScope,
            'expr'     => ['count' => 'COUNT(*)', 'days' => 'COUNT(DISTINCT a.date)',
                           'weeks' => 'COUNT(DISTINCT YEARWEEK(a.date, 3))'][$config['signin_mode']],
            // As GetVotingEligible: rows from before the online flag are known by their event or park name.
            'onlineJoin' => $excludeOnline ? ' LEFT JOIN ' . DB_PREFIX . 'event _oe ON _oe.event_id = a.event_id AND a.event_id != 0
                             LEFT JOIN ' . DB_PREFIX . 'park _op ON _op.park_id = a.park_id' : '',
            'online'   => $excludeOnline ? " AND a.online = 0 AND (_oe.name IS NULL OR _oe.name NOT LIKE '%Online%') AND (_op.name IS NULL OR _op.name NOT LIKE '%Online%')" : '',
            'duesLive' => 'd.mundane_id = m.mundane_id' . $duesPark . ' AND d.revoked != 1 AND (d.dues_until >= CURDATE() OR d.dues_for_life = 1)',
        ];
    }

    /** The fact columns over mundane alias m and attendance aggregate att: signins, in_fam, dues_paid, dues_until, waivered. */
    private function factColumnsSql(array $scope): string
    {
        return 'm.waivered,
                COALESCE(att.cnt, 0) AS signins, COALESCE(att.in_fam, 0) AS in_fam,
                CASE WHEN EXISTS (SELECT 1 FROM ' . DB_PREFIX . 'dues d WHERE ' . $scope['duesLive'] . ') THEN 1 ELSE 0 END AS dues_paid,
                (SELECT CASE WHEN MAX(d.dues_for_life) = 1 THEN \'9999-12-31\' ELSE MAX(d.dues_until) END
                   FROM ' . DB_PREFIX . 'dues d WHERE ' . $scope['duesLive'] . ') AS dues_until';
    }

    /** LEFT JOIN of the in-window, in-scope sign-in aggregate (alias att) for the players $playersSql selects (a mundane_id column). */
    private function attendanceJoinSql(array $scope, string $playersSql): string
    {
        return 'LEFT JOIN (SELECT a.mundane_id, ' . $scope['expr'] . ' AS cnt, MAX(CASE WHEN ' . $scope['inScope'] . ' THEN 1 ELSE 0 END) AS in_fam
                             FROM ' . DB_PREFIX . 'attendance a
                             JOIN (' . $playersSql . ') hk ON hk.mundane_id = a.mundane_id' . $scope['onlineJoin'] . '
                            WHERE ' . $scope['attScope'] . ' AND a.date >= \'' . $this->esc($scope['start']) . '\'' . $scope['online'] . '
                            GROUP BY a.mundane_id) att ON att.mundane_id = m.mundane_id';
    }

    /**
     * One player's standing facts under this kingdom's Circle rules, counted exactly
     * as the roster counts them (no eligibility verdict). Null when the player does
     * not exist.
     *
     * @return array{SignIns:int, WindowMonths:int, SignInMode:string, SignInScope:string, MinSignIns:int, DuesPaid:bool, DuesUntil:?string, Waivered:bool, Resident:bool}|null
     */
    public function playerFacts(int $kingdomId, int $mundaneId, ?array $config = null): ?array
    {
        if (!valid_id($kingdomId) || !valid_id($mundaneId)) {
            return null;
        }
        $config = $config ?? $this->config($kingdomId);
        $scope  = $this->factScope($kingdomId, $config);
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT m.mundane_id, m.kingdom_id AS home_kingdom_id, ' . $this->factColumnsSql($scope) . '
             FROM ' . DB_PREFIX . 'mundane m
             ' . $this->attendanceJoinSql($scope, 'SELECT ' . (int) $mundaneId . ' AS mundane_id') . '
             WHERE m.mundane_id = ' . (int) $mundaneId . ' LIMIT 1'
        );
        if (!$rs || !$rs->Next()) {
            return null;
        }
        return [
            'SignIns'      => (int) $rs->signins,
            'WindowMonths' => (int) $config['window_months'],
            'SignInMode'   => (string) $config['signin_mode'],
            'SignInScope'  => (string) $config['signin_scope'],
            'MinSignIns'   => (int) $config['min_signins'],
            'DuesPaid'     => (int) $rs->dues_paid === 1,
            'DuesUntil'    => $rs->dues_until ? (string) $rs->dues_until : null,
            'Waivered'     => (int) $rs->waivered === 1,
            'Resident'     => in_array((int) $rs->home_kingdom_id, $scope['family'], true),
        ];
    }

    private function buildRoster(int $kingdomId, array $config): array
    {
        $scope  = $this->factScope($kingdomId, $config);
        $family = $scope['family'];
        $fam    = $scope['fam'];
        $start  = $scope['start'];

        $sql = 'SELECT m.mundane_id, m.persona, p.name AS park_name, m.kingdom_id AS home_kingdom_id,
                       h.orders, h.since, TIMESTAMPDIFF(MONTH, h.since, CURDATE()) AS knight_months,
                       ' . $this->factColumnsSql($scope) . '
                FROM ' . DB_PREFIX . 'mundane m
                JOIN (SELECT x.mundane_id, GROUP_CONCAT(x.order_id ORDER BY x.order_id) AS orders, MIN(x.since) AS since
                        FROM (' . self::holdingsSql() . ') x GROUP BY x.mundane_id) h ON h.mundane_id = m.mundane_id
                LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = m.park_id
                ' . $this->attendanceJoinSql($scope, 'SELECT DISTINCT y.mundane_id FROM (' . self::holdingsSql() . ') y') . '
                WHERE ' . self::goodStandingSql() . '
                  AND (m.kingdom_id IN (' . $fam . ') OR COALESCE(att.in_fam, 0) = 1)
                ORDER BY m.persona, m.mundane_id';

        $knights = [];
        $this->db->Clear();
        $rs = $this->db->DataSet($sql);
        if ($rs) {
            while ($rs->Next()) {
                $orders = [];
                foreach (array_filter(explode(',', (string) $rs->orders), 'strlen') as $oid) {
                    $oid = (int) $oid;
                    if (isset(self::ORDER_NAMES[$oid])) {
                        $orders[] = ['AwardId' => $oid, 'Name' => self::ORDER_NAMES[$oid]];
                    }
                }
                $knights[(int) $rs->mundane_id] = [
                    'MundaneId'     => (int) $rs->mundane_id,
                    'Persona'       => (string) $rs->persona,
                    'ParkName'      => (string) $rs->park_name,
                    'HomeKingdomId' => (int) $rs->home_kingdom_id,
                    'Resident'      => in_array((int) $rs->home_kingdom_id, $family, true),
                    'Orders'        => $orders,
                    'SignIns'       => (int) $rs->signins,
                    'DuesPaid'      => (int) $rs->dues_paid === 1,
                    'DuesUntil'     => $rs->dues_until ? (string) $rs->dues_until : null,
                    'Waivered'      => (int) $rs->waivered === 1,
                    'KnightMonths'  => ($rs->since && $rs->knight_months !== null) ? (int) $rs->knight_months : null,
                ];
            }
        }

        // Optional AND with the kingdom's own voting rules (only for kingdoms that have stored rules).
        // The report leaves out some players (a home park that is not Active, for one): a resident of a
        // kingdom with rules whom it does not list is not eligible under them.
        $votingOk    = [];
        $votingRules = [];
        if (!empty($config['use_kingdom_voting_rules'])) {
            foreach ($family as $k) {
                $rules = VotingRules::rulesForKingdom((int) $k);
                if ($rules === null) {
                    continue;
                }
                $votingRules[(int) $k] = true;
                $res = Ork3::$Lib->report->GetVotingEligible(['KingdomId' => (int) $k]);
                $threshold = (int) ($rules['ActiveKnightThreshold'] ?? 0);
                foreach ((array) ($res['Players'] ?? []) as $pl) {
                    $ok = $threshold > 0 ? !empty($pl['ActiveKnight']) : !empty($pl['VotingEligible']);
                    $votingOk[(int) $pl['MundaneId']] = $ok;
                }
            }
        }

        $out = [];
        foreach ($knights as $id => $k) {
            $facts = [
                'SignIns' => $k['SignIns'], 'DuesPaid' => $k['DuesPaid'], 'Waivered' => $k['Waivered'],
                'Resident' => $k['Resident'], 'KnightMonths' => $k['KnightMonths'],
                'VotingOk' => isset($votingRules[$k['HomeKingdomId']]) ? ($votingOk[$id] ?? false) : null,
            ];
            $eval = self::evaluateEligibility($facts, $config);
            $k['Eligible'] = $eval['Eligible'];
            $k['Reasons']  = $eval['Reasons'];
            $out[] = $k;
        }
        return ['Knights' => $out, 'WindowStart' => $start];
    }

    /** $deputy: the appointment is a deputy, which the kingdom's GMoK may also make. */
    private function appointGate(int $uid, int $kingdomId, int $mundaneId, bool $deputy = false): ?array
    {
        if (!$this->kingdomExists($kingdomId)) {
            return $this->fail('That Kingdom does not exist.');
        }
        if ($deputy ? !$this->canDeputize($uid, $kingdomId) : !$this->canAppoint($uid, $kingdomId)) {
            return $this->denied($deputy
                ? 'Only the Guildmaster of Knights, Kingdom officers with CREATE authority, or an ORK admin can add deputies.'
                : 'Only Kingdom officers with CREATE authority, or an ORK admin, can appoint the Guildmaster of Knights.');
        }
        if (!valid_id($mundaneId)) {
            return $this->fail('Choose a player.');
        }
        if (Legend::isLegend($mundaneId)) {
            return $this->denied(Legend::REFUSED);
        }
        return null;
    }

    /** Why this player may not hold a Circle office in the kingdom, or null when they may. */
    private function officeBar(int $kingdomId, int $mundaneId): ?string
    {
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT m.kingdom_id, ' . self::notSuspendedSql() . ' AS clear_now FROM ' . DB_PREFIX . 'mundane m
             WHERE m.mundane_id = ' . (int) $mundaneId . ' AND m.active = 1 AND m.is_legend = 0 LIMIT 1'
        );
        if (!$rs || !$rs->Next()) {
            return 'That player does not exist or is not active.';
        }
        if ((int) $rs->clear_now !== 1) {
            return 'That player is currently suspended or banned.';
        }
        return in_array((int) $rs->kingdom_id, $this->kingdomFamily($kingdomId), true) ? null : 'That player does not live in this Kingdom.';
    }

    private function holdsKnighthood(int $mundaneId): bool
    {
        $this->db->Clear();
        $rs = $this->db->DataSet('SELECT 1 AS ok FROM (' . self::holdingsSql(' AND ma.mundane_id = ' . $mundaneId) . ') z LIMIT 1');
        return (bool) ($rs && $rs->Next());
    }

    private function kingdomExists(int $kingdomId): bool
    {
        if (!valid_id($kingdomId)) {
            return false;
        }
        $this->db->Clear();
        $rs = $this->db->DataSet('SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = ' . (int) $kingdomId . ' LIMIT 1');
        return (bool) ($rs && $rs->Next());
    }

    /** @return array<int,array{CircleAdminId:int,MundaneId:int,Persona:string,Role:string,Lapsed:string,AddedBy:int,AddedAt:string}> */
    private function adminRows(int $kingdomId): array
    {
        $rows   = [];
        $family = $this->kingdomFamily($kingdomId);
        $this->db->Clear();
        $rs = $this->db->DataSet(
            'SELECT a.circle_admin_id, a.mundane_id, m.persona, a.role, a.added_by, a.added_at,
                    m.active, m.is_legend, m.kingdom_id AS home_kingdom_id, ' . self::notSuspendedSql() . ' AS clear_now
             FROM ' . DB_PREFIX . 'knight_circle_admin a
             LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = a.mundane_id
             WHERE a.kingdom_id = ' . (int) $kingdomId . "
             ORDER BY (a.role = 'gmok') DESC, m.persona, a.circle_admin_id"
        );
        if ($rs) {
            while ($rs->Next()) {
                $lapsed = '';
                if ((int) $rs->is_legend === 1 || (int) $rs->active !== 1) {
                    $lapsed = 'not an active player';
                } elseif ((int) $rs->clear_now !== 1) {
                    $lapsed = 'suspended or banned';
                } elseif (!in_array((int) $rs->home_kingdom_id, $family, true)) {
                    $lapsed = 'lives in another kingdom';
                }
                $rows[] = [
                    'CircleAdminId' => (int) $rs->circle_admin_id,
                    'MundaneId'     => (int) $rs->mundane_id,
                    'Persona'       => (string) $rs->persona,
                    'Role'          => (string) $rs->role,
                    'Lapsed'        => $lapsed,
                    'AddedBy'       => (int) $rs->added_by,
                    'AddedAt'       => (string) $rs->added_at,
                ];
            }
        }
        return $rows;
    }

    /** The danger audit, as BonusCredit does it: a failed audit must not undo or break the write. */
    private function audit(string $action, array $params, string $entity, int $entityId, $prior, $post): void
    {
        if (!isset(Ork3::$Lib->dangeraudit)) {
            return;
        }
        try {
            Ork3::$Lib->dangeraudit->audit(__CLASS__ . '::' . $action, $params, $entity, $entityId, $prior, $post);
        } catch (Throwable $e) {
            // The write already happened.
        }
    }

    private function esc($v)
    {
        return str_replace(["'", '\\'], ["''", '\\\\'], (string) $v);
    }

    private function fail(string $error): array
    {
        return ['Status' => 1, 'Error' => $error];
    }

    private function denied(string $error): array
    {
        return ['Status' => 3, 'Error' => $error];
    }
}
