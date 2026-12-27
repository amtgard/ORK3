<?php

/**
 * Kingdom queries for API v2 (orkservice/Api/src/V2/Resources/KingdomsResource.php). New SQL for the Kingdoms
 * family lives here, never in the API layer: bound parameters or (int) casts only (gate 5), public methods have an
 * underscore in their name, the constructor does no I/O.
 */
class ApiDataKingdoms extends Ork3
{
    /** Hard cap on one list response; the production catalogue is far below it (kingdoms: tens, awards per kingdom: low hundreds). */
    public const MAX_ROWS = 1000;

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Kingdoms and principalities for GET /kingdoms, ordered by name. `Kingdom::GetKingdoms` is active-only, has no
     * name filter and runs one configuration read per kingdom, so it cannot serve this route.
     *
     * @param string|null $q   case-insensitive substring of the name or abbreviation (LIKE wildcards in it are literal)
     * @param bool|null   $active true = active only, false = retired only, null = both
     * @return list<array<string,mixed>> at most MAX_ROWS rows: kingdom_id, name, abbreviation, parent_kingdom_id, active
     */
    public function kingdom_list(?string $q, ?bool $active): array
    {
        $this->db->Clear();
        $where = [];
        if ($q !== null && $q !== '') {
            // A named placeholder may appear once per statement (native prepares), hence q1 and q2.
            $this->db->q1 = '%' . addcslashes($q, '\\%_') . '%';
            $this->db->q2 = '%' . addcslashes($q, '\\%_') . '%';
            $where[] = '(name LIKE :q1 OR abbreviation LIKE :q2)';
        }
        if ($active !== null) {
            $this->db->st = $active ? 'Active' : 'Retired';
            $where[] = 'active = :st';
        }
        $rs = $this->db->DataSet(
            'SELECT kingdom_id, name, abbreviation, parent_kingdom_id, active FROM ' . DB_PREFIX . 'kingdom'
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where))
            . ' ORDER BY name ASC, kingdom_id ASC LIMIT ' . (int)self::MAX_ROWS
        );
        return $this->rows($rs, 'kingdom_list');
    }

    /**
     * One kingdom's row for GET /kingdoms/{kingdom_id} (the columns GetKingdomShortInfo reads, without the banner
     * columns, which belong to the image routes), or null when there is none.
     *
     * @return array<string,mixed>|null
     */
    public function kingdom_row(int $kingdom_id): ?array
    {
        $this->db->Clear();
        $this->db->kid = $kingdom_id;
        $rs = $this->db->DataSet(
            'SELECT kingdom_id, name, abbreviation, parent_kingdom_id, active, description, url, has_heraldry'
            . ' FROM ' . DB_PREFIX . 'kingdom WHERE kingdom_id = :kid'
        );
        $rows = $this->rows($rs, 'kingdom_row');
        return $rows[0] ?? null;
    }

    /**
     * The configuration rows of one kingdom whose key is in $keys (the public allow-list). Values are the stored JSON
     * text. A kingdom has a few dozen rows, so the allow-list is applied here after a bound read of its rows, which
     * keeps the SQL free of caller-shaped placeholders.
     *
     * @param list<string> $keys exact key names
     * @return array<string,string> key => stored value text
     */
    public function public_configuration(int $kingdom_id, array $keys): array
    {
        $allowed = array_flip(array_map('strval', $keys));
        $out = [];
        foreach ($this->full_configuration($kingdom_id) as $row) {
            if (isset($allowed[$row['key']])) {
                $out[$row['key']] = $row['value'];
            }
        }
        return $out;
    }

    /**
     * Every configuration row of one kingdom (the officer view), ordered by key. Reads only; no row id is returned.
     *
     * @return list<array{key:string,var_type:string,value:string,user_setting:int,allowed_values:string}>
     */
    public function full_configuration(int $kingdom_id): array
    {
        $this->db->Clear();
        $this->db->kid = $kingdom_id;
        $rs = $this->db->DataSet(
            'SELECT `key`, var_type, `value`, user_setting, allowed_values FROM ' . DB_PREFIX
            . "configuration WHERE type = 'Kingdom' AND id = :kid ORDER BY `key` ASC LIMIT " . (int)self::MAX_ROWS
        );
        $out = [];
        foreach ($this->rows($rs, 'full_configuration') as $row) {
            $out[] = [
                'key' => (string)$row['key'],
                'var_type' => (string)$row['var_type'],
                'value' => (string)$row['value'],
                'user_setting' => (int)$row['user_setting'],
                'allowed_values' => (string)$row['allowed_values'],
            ];
        }
        return $out;
    }

    /**
     * One kingdom's award catalogue for GET /kingdoms/{kingdom_id}/awards, plain awards first, then titles by class,
     * then ladders, each by name (the website's order). Replaces `Kingdom::GetAwardList`, whose ladder and title filters overwrite each other.
     *
     * A ladder is the canonical `Award::sqlEffectiveIsLadder('ka', 'a')`: the greatest of `ka.is_ladder`,
     * `a.is_ladder` and the pseudo-ladder set (the same rule as the award picker). The ladder filter runs here, after
     * the read; a kingdom has about 150 awards and the read is capped at MAX_ROWS. `$kingdom_award_id` narrows the read
     * to one award (the write routes' read-back).
     *
     * @return list<array<string,mixed>> kingdom_award_id, name, award_id, award_name, reign_limit, month_limit,
     *         is_ladder (bool), is_title (bool), title_class, officer_role, peerage
     */
    public function kingdom_award_list(int $kingdom_id, ?bool $is_ladder, ?bool $is_title, ?int $kingdom_award_id = null): array
    {
        $this->db->Clear();
        $this->db->kid = $kingdom_id;
        $title = '';
        if ($kingdom_award_id !== null) {
            // W-06 read-back of one award, through the same query and mapping as the list.
            $this->db->kaid = $kingdom_award_id;
            $title = ' AND ka.kingdomaward_id = :kaid';
        }
        if ($is_title !== null) {
            $this->db->tt = $is_title ? 1 : 0;
            $title .= ' AND ka.is_title = :tt';
        }
        $ladder_sql = $this->ladder_sql();
        $rs = $this->db->DataSet(
            'SELECT ka.kingdomaward_id, ka.name, ka.reign_limit, ka.month_limit, ka.is_title, ka.title_class,'
            . ' a.award_id, a.name AS award_name, ' . $ladder_sql . ' AS effective_ladder, a.officer_role, a.peerage'
            . ' FROM ' . DB_PREFIX . 'kingdomaward ka'
            . ' LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id'
            . ' WHERE ka.kingdom_id = :kid' . $title
            . ' ORDER BY ' . $ladder_sql . ' ASC, ka.is_title ASC, ka.title_class DESC, ka.name ASC, ka.kingdomaward_id ASC'
            . ' LIMIT ' . (int)self::MAX_ROWS
        );
        $out = [];
        foreach ($this->rows($rs, 'kingdom_award_list') as $row) {
            $ladder = (int)$row['effective_ladder'] === 1;
            if ($is_ladder !== null && $ladder !== $is_ladder) {
                continue;
            }
            $out[] = [
                'kingdom_award_id' => (int)$row['kingdomaward_id'],
                'name' => (string)$row['name'],
                'award_id' => $row['award_id'] === null ? null : (int)$row['award_id'],
                'award_name' => $row['award_name'] === null ? null : (string)$row['award_name'],
                'reign_limit' => (int)$row['reign_limit'],
                'month_limit' => (int)$row['month_limit'],
                'is_ladder' => $ladder,
                'is_title' => (int)$row['is_title'] === 1,
                'title_class' => (int)$row['title_class'],
                'officer_role' => in_array($row['officer_role'], [null, '', 'none'], true) ? null : (string)$row['officer_role'],
                'peerage' => in_array($row['peerage'], [null, '', 'None'], true) ? null : (string)$row['peerage'],
            ];
        }
        return $out;
    }

    // ---- writes (W-06). Every method below that calls a domain class returns the standard FLAT shape
    // ['Status' => int, 'Error' => string, 'Detail' => mixed] (0 ok; -1 not found; 3 conflict; 4 invalid; 5 not
    // authorized), so the handler unwraps it with DomainResult::flat()->orThrow() (P3-06).

    /** Configuration keys a PATCH may write (P3-28a). `AccountPointers` (the treasury map) is never one. `OrgUnitTerm` is absent: no code reads it. */
    public const WRITABLE_CONFIGURATION = [
        'AveragePeriod', 'AttendanceWeeklyMinimum', 'AttendanceDailyMinimum', 'AttendanceCreditMinimum', 'MonthlyCreditMaximum',
        'DuesPeriod', 'DuesAmount', 'KingdomDuesTake', 'AtlasColor', 'AwardRecsPublic', 'IncludePrincipalityInStatistics',
        'CountOnlineAttendance', 'QualTestReeveEnabled', 'QualTestCorporaEnabled',
    ];

    private const FLAG_KEYS = ['AwardRecsPublic', 'IncludePrincipalityInStatistics', 'CountOnlineAttendance', 'QualTestReeveEnabled', 'QualTestCorporaEnabled'];
    private const PERIOD_KEYS = ['AveragePeriod', 'DuesPeriod'];
    private const NULLABLE_NUMBER_KEYS = ['AttendanceWeeklyMinimum', 'AttendanceDailyMinimum', 'AttendanceCreditMinimum', 'MonthlyCreditMaximum'];

    /** True when any kingdom (active or retired) names this one as its parent. */
    public function has_principalities(int $kingdom_id): bool
    {
        $this->db->Clear();
        $this->db->kid = $kingdom_id;
        $rs = $this->db->DataSet('SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE parent_kingdom_id = :kid LIMIT 1');
        return $this->rows($rs, 'has_principalities') !== [];
    }

    /** True when a kingdom other than `$exclude_kingdom_id` already has this name (the column's collation decides the case rule). */
    public function name_taken(string $name, int $exclude_kingdom_id = 0): bool
    {
        $this->db->Clear();
        $this->db->nm = $name;
        $this->db->ex = $exclude_kingdom_id;
        $rs = $this->db->DataSet('SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE name = :nm AND kingdom_id <> :ex LIMIT 1');
        return $this->rows($rs, 'name_taken') !== [];
    }

    /** True when a kingdom other than `$exclude_kingdom_id` already has this abbreviation. */
    public function abbreviation_taken(string $abbreviation, int $exclude_kingdom_id = 0): bool
    {
        $this->db->Clear();
        $this->db->ab = $abbreviation;
        $this->db->ex = $exclude_kingdom_id;
        $rs = $this->db->DataSet('SELECT kingdom_id FROM ' . DB_PREFIX . 'kingdom WHERE abbreviation = :ab AND kingdom_id <> :ex LIMIT 1');
        return $this->rows($rs, 'abbreviation_taken') !== [];
    }

    /**
     * PATCH /kingdoms/{id}/configuration (P3-09, P3-28a): writes each key through `Common::update_config` (or
     * `add_config` when the kingdom has no row for it yet), addressed by kingdom and key, never by a client row id.
     * Each write is audited by Common (`audit_config`). Then it busts only this kingdom's GhettoCache keys. It never
     * reaches `SetKingdomDetails(KingdomConfiguration)` and never flushes memcached: the rate limiter shares that store.
     *
     * Values are the API shape: AveragePeriod/DuesPeriod `['type' => 'month'|'week', 'period' => int]`, the three
     * attendance minimums and the credit maximum an int or null, DuesAmount/KingdomDuesTake a number, AtlasColor six hex
     * digits, the flags 0 or 1. They are stored the way the website stores them: JSON-quoted strings (`"1"`, `"6"`).
     * All values are checked before the first write.
     *
     * @param array<string,mixed> $key_values key name => value
     * @return array{Status:int,Error:string,Detail:string}
     */
    public function set_configuration(int $kingdom_id, array $key_values, int $actor): array
    {
        if ($key_values === []) {
            return $this->fail(4, 'No configuration key was sent.');
        }
        $stored = [];
        foreach ($key_values as $key => $value) {
            $key = (string)$key;
            if (!in_array($key, self::WRITABLE_CONFIGURATION, true)) {
                return $this->fail(4, 'Configuration key ' . $key . ' cannot be written.');
            }
            $encoded = $this->configuration_value($key, $value);
            if ($encoded === false) {
                return $this->fail(4, 'Invalid value for ' . $key . '.');
            }
            $stored[$key] = $encoded;
        }
        if (!$this->may_edit_kingdom($actor, $kingdom_id)) {
            return $this->fail(5, 'Not authorized.');
        }
        $common = new Common();
        foreach ($stored as $key => $value) {
            $id = $this->configuration_id($kingdom_id, $key);
            if ($id > 0) {
                if ($common->update_config($actor, $id, CFG_KINGDOM, $kingdom_id, $key, $value) === false) {
                    return $this->fail(4, 'The value of ' . $key . ' is not allowed.');
                }
            } else {
                $common->add_config($actor, CFG_KINGDOM, 'fixed', $kingdom_id, $key, $value);
                $this->set_variable_type($kingdom_id, $key);
            }
        }
        $this->bust_kingdom_caches($kingdom_id);
        return ['Status' => 0, 'Error' => '', 'Detail' => ''];
    }

    /** The stored (pre-JSON) form of an API value, or false when it is not valid for the key. null is a valid stored value only for the nullable keys. */
    private function configuration_value(string $key, mixed $value): mixed
    {
        if (in_array($key, self::PERIOD_KEYS, true)) {
            if (!is_array($value) || !in_array($value['type'] ?? null, ['month', 'week'], true) || !is_int($value['period'] ?? null)
                    || $value['period'] < 1 || $value['period'] > 52) {
                return false;
            }
            return ['Type' => $value['type'], 'Period' => (string)$value['period']];
        }
        if (in_array($key, self::FLAG_KEYS, true)) {
            return ($value === 0 || $value === 1) ? (string)$value : false;
        }
        if (in_array($key, self::NULLABLE_NUMBER_KEYS, true)) {
            if ($value === null) {
                return null;
            }
            return (is_int($value) && $value >= 0 && $value <= 1000000) ? (string)$value : false;
        }
        if ($key === 'AtlasColor') {
            return (is_string($value) && preg_match('/^[0-9a-fA-F]{6}$/D', $value) === 1) ? strtoupper($value) : false;
        }
        // DuesAmount, KingdomDuesTake
        return ((is_int($value) || is_float($value)) && $value >= 0 && $value <= 1000000) ? (string)$value : false;
    }

    /**
     * `Common::add_config` stores its `$type` argument (`Kingdom`) in `var_type`, an enum that has no such member, so the
     * column is left blank. A row this API adds gets the kind the setting really has.
     */
    private function set_variable_type(int $kingdom_id, string $key): void
    {
        $id = $this->configuration_id($kingdom_id, $key);
        if ($id <= 0) {
            return;
        }
        $kind = in_array($key, self::NULLABLE_NUMBER_KEYS, true) || in_array($key, ['DuesAmount', 'KingdomDuesTake'], true) ? 'number' : ($key === 'AtlasColor' ? 'color' : 'fixed');
        $this->db->Clear();
        $this->db->vt = $kind;
        $this->db->cid = $id;
        $this->db->Execute('UPDATE ' . DB_PREFIX . 'configuration SET var_type = :vt WHERE configuration_id = :cid');
    }

    /** The configuration row of one kingdom and key, 0 when there is none. */
    private function configuration_id(int $kingdom_id, string $key): int
    {
        $this->db->Clear();
        $this->db->kid = $kingdom_id;
        $this->db->k = $key;
        $rs = $this->db->DataSet(
            'SELECT configuration_id FROM ' . DB_PREFIX . "configuration WHERE type = 'Kingdom' AND id = :kid AND `key` = :k ORDER BY configuration_id ASC LIMIT 1"
        );
        $rows = $this->rows($rs, 'configuration_id');
        return $rows === [] ? 0 : (int)$rows[0]['configuration_id'];
    }

    /**
     * PUT /kingdoms/{id}/recommendation-visibility (P3-28c): `KingdomProfile::SetAwardRecsPublic` has no authorization
     * and no audit of its own, so this wrapper re-checks edit authority over the kingdom (the route's policy is the first
     * gate) and busts only this kingdom's keys.
     *
     * @return array{Status:int,Error:string,Detail:string}
     */
    public function set_recommendation_visibility(int $kingdom_id, bool $public, int $actor): array
    {
        if (!$this->may_edit_kingdom($actor, $kingdom_id)) {
            return $this->fail(5, 'Not authorized.');
        }
        (new KingdomProfile())->SetAwardRecsPublic($kingdom_id, $public);
        $this->bust_kingdom_caches($kingdom_id);
        return ['Status' => 0, 'Error' => '', 'Detail' => ''];
    }

    /** The GhettoCache keys that depend on one kingdom's configuration; nothing else is touched. */
    private function bust_kingdom_caches(int $kingdom_id): void
    {
        $cache = Ork3::$Lib->ghettocache;
        Ork3::$Lib->report->bustKingdomParkAverageCaches($kingdom_id);
        $key = $cache->key(['KingdomId' => $kingdom_id]);
        $cache->bust('KingdomProfile.GetKingdomPlayersRoster', $key);
        $cache->bust('KingdomProfile.player_count', $key);
    }

    private function may_edit_kingdom(int $actor, int $kingdom_id): bool
    {
        return $actor > 0 && Ork3::$Lib->authorization->HasAuthority($actor, AUTH_KINGDOM, $kingdom_id, AUTH_EDIT);
    }

    /**
     * PUT /kingdoms/{id}/officers/{role} (P3-28b): seats a player, with the checks the domain skips (the player exists,
     * is not a Legend and belongs to this kingdom or one of its principalities) and the read-back the domain lacks (it answers `[]` on success, and
     * does nothing when the seat has no row). `$office` is the domain name (`Prime Minister`).
     *
     * @return array{Status:int,Error:string,Detail:string}
     */
    public function set_officer(int $kingdom_id, string $office, int $player_id, string $token): array
    {
        $player = (new ApiFacts())->player_scope($player_id);
        if ($player === null) {
            return $this->fail(4, 'That player does not exist.');
        }
        if ($player['is_legend']) {
            return $this->fail(4, 'A Legend cannot hold an office.');
        }
        $kingdom = new Kingdom();
        if (!in_array($player['kingdom_id'], $kingdom->GetFamilyKingdomIds($kingdom_id), true)) {
            return $this->fail(4, 'The new officer must be a member of this kingdom or one of its principalities.');
        }
        $r = $kingdom->SetOfficer(['Token' => $token, 'KingdomId' => $kingdom_id, 'MundaneId' => $player_id, 'Role' => $office]);
        if (is_array($r) && isset($r['Status']) && !is_array($r['Status']) && (int)$r['Status'] !== 0) {
            return $this->fail((int)$r['Status'], (string)($r['Detail'] ?? $r['Error'] ?? ''));
        }
        $row = $this->officer_row($kingdom_id, $office);
        if ($row === null || (int)$row['MundaneId'] !== $player_id) {
            return $this->fail(3, 'The seat could not be assigned.');
        }
        return ['Status' => 0, 'Error' => '', 'Detail' => ''];
    }

    /**
     * DELETE /kingdoms/{id}/officers/{role}: vacates a seat (`[]` on success from the domain). Vacating an empty seat succeeds.
     *
     * @return array{Status:int,Error:string,Detail:string}
     */
    public function vacate_officer(int $kingdom_id, string $office, string $token): array
    {
        $r = (new Kingdom())->VacateOfficer(['Token' => $token, 'KingdomId' => $kingdom_id, 'Role' => $office]);
        if (is_array($r) && isset($r['Status']) && !is_array($r['Status']) && (int)$r['Status'] !== 0) {
            return $this->fail((int)$r['Status'], (string)($r['Detail'] ?? $r['Error'] ?? ''));
        }
        $row = $this->officer_row($kingdom_id, $office);
        if ($row !== null && (int)$row['MundaneId'] > 0) {
            return $this->fail(3, 'The seat could not be vacated.');
        }
        return ['Status' => 0, 'Error' => '', 'Detail' => ''];
    }

    /**
     * The holder of one kingdom office as the domain's officer row keys (OfficerRole, MundaneId, Persona, GivenName,
     * Surname), a vacant seat included (MundaneId 0), or null when the kingdom has no such seat. A bound read,
     * never the domain getter, so it is never stale.
     *
     * @return array<string,mixed>|null
     */
    public function officer_row(int $kingdom_id, string $office): ?array
    {
        $this->db->Clear();
        $this->db->kid = $kingdom_id;
        $this->db->role = $office;
        $rs = $this->db->DataSet(
            'SELECT o.role, o.mundane_id, m.persona, m.given_name, m.surname FROM ' . DB_PREFIX . 'officer o'
            . ' LEFT JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = o.mundane_id'
            . ' WHERE o.kingdom_id = :kid AND o.park_id = 0 AND o.system = 0 AND o.role = :role LIMIT 1'
        );
        $rows = $this->rows($rs, 'officer_row');
        if ($rows === []) {
            return null;
        }
        $r = $rows[0];
        return [
            'OfficerRole' => (string)$r['role'],
            'MundaneId' => (int)$r['mundane_id'],
            'Persona' => (string)($r['persona'] ?? ''),
            'GivenName' => $r['given_name'],
            'Surname' => $r['surname'],
        ];
    }

    /** True when `ork_award` has this award definition. */
    public function award_exists(int $award_id): bool
    {
        $this->db->Clear();
        $this->db->aid = $award_id;
        $rs = $this->db->DataSet('SELECT award_id FROM ' . DB_PREFIX . 'award WHERE award_id = :aid LIMIT 1');
        return $this->rows($rs, 'award_exists') !== [];
    }

    /** True when the kingdom already has an award under this name (other than `$exclude_kingdom_award_id`). */
    public function kingdom_award_name_taken(int $kingdom_id, string $name, int $exclude_kingdom_award_id = 0): bool
    {
        $this->db->Clear();
        $this->db->kid = $kingdom_id;
        $this->db->nm = $name;
        $this->db->ex = $exclude_kingdom_award_id;
        $rs = $this->db->DataSet(
            'SELECT kingdomaward_id FROM ' . DB_PREFIX . 'kingdomaward WHERE kingdom_id = :kid AND name = :nm AND kingdomaward_id <> :ex LIMIT 1'
        );
        return $this->rows($rs, 'kingdom_award_name_taken') !== [];
    }

    /**
     * How many rows point at one kingdom award: player awards, recommendations and court awards. `Kingdom::RemoveAward`
     * hard-deletes with no foreign key, so a referenced award must not be deleted (P3-28d).
     *
     * @return array{awards:int,recommendations:int,court_awards:int}
     */
    public function kingdom_award_references(int $kingdom_award_id): array
    {
        $out = [];
        foreach (['awards' => 'awards', 'recommendations' => 'recommendations', 'court_awards' => 'court_award'] as $name => $table) {
            $this->db->Clear();
            $this->db->kaid = $kingdom_award_id;
            $rs = $this->db->DataSet('SELECT COUNT(*) AS n FROM ' . DB_PREFIX . $table . ' WHERE kingdomaward_id = :kaid');
            $rows = $this->rows($rs, 'kingdom_award_references');
            $out[$name] = (int)($rows[0]['n'] ?? 0);
        }
        return $out;
    }

    /**
     * POST /kingdoms/{id}/awards: `Kingdom::CreateAward` answers null on success and has no read-back, so the new id is
     * read back by the kingdom, name and award (the caller has checked the name is free, so that read is unambiguous).
     * The new id is in `Detail`.
     *
     * The existence check of the award definition and the insert run under the award catalogue lock that
     * `ApiDataAwardCatalog::delete_award` takes, so a definition removed in the same moment cannot be left with a new
     * kingdom award pointing at it (wave 3D review minor 2). `MissingAward` when the definition is gone under the lock
     * (the caller answers 422 `body.award_id`); `Busy` when the lock is not granted in time (503 `busy`).
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function create_kingdom_award(int $kingdom_id, int $award_id, string $name, int $reign_limit, int $month_limit, bool $is_title, int $title_class, string $token): array
    {
        $locks = new ApiNamedLock();
        $lock = ApiNamedLock::lock_name('awardcatalog');
        if (!$locks->acquire_lock($lock, 5)) {
            return ['Status' => 1, 'Error' => '', 'Detail' => 'The award catalogue is being changed.', 'Busy' => true];
        }
        try {
            if (!$this->award_exists($award_id)) {
                return ['Status' => 4, 'Error' => '', 'Detail' => 'That award definition does not exist.', 'MissingAward' => true];
            }
            return $this->create_kingdom_award_locked_($kingdom_id, $award_id, $name, $reign_limit, $month_limit, $is_title, $title_class, $token);
        } finally {
            $locks->release_all([$lock]);
        }
    }

    /** `create_kingdom_award` with the catalogue lock held. @return array{Status:int,Error:string,Detail:mixed} */
    private function create_kingdom_award_locked_(int $kingdom_id, int $award_id, string $name, int $reign_limit, int $month_limit, bool $is_title, int $title_class, string $token): array
    {
        $r = (new Kingdom())->CreateAward([
            'Token' => $token, 'KingdomId' => $kingdom_id, 'AwardId' => $award_id, 'Name' => $name,
            'ReignLimit' => $reign_limit, 'MonthLimit' => $month_limit, 'IsTitle' => $is_title ? 1 : 0, 'TitleClass' => $title_class,
        ]);
        if (is_array($r) && isset($r['Status']) && !is_array($r['Status']) && (int)$r['Status'] !== 0) {
            return $this->fail((int)$r['Status'], (string)($r['Detail'] ?? $r['Error'] ?? ''));
        }
        $this->db->Clear();
        $this->db->kid = $kingdom_id;
        $this->db->nm = $name;
        $this->db->aid = $award_id;
        $rs = $this->db->DataSet(
            'SELECT kingdomaward_id FROM ' . DB_PREFIX . 'kingdomaward WHERE kingdom_id = :kid AND name = :nm AND award_id = :aid ORDER BY kingdomaward_id DESC LIMIT 1'
        );
        $rows = $this->rows($rs, 'create_kingdom_award');
        if ($rows === []) {
            return $this->fail(5, 'Not authorized.'); // CreateAward answers null for success, and NoAuthorization otherwise: no row means refused
        }
        return ['Status' => 0, 'Error' => '', 'Detail' => (int)$rows[0]['kingdomaward_id']];
    }

    /**
     * PATCH /kingdoms/{id}/awards/{kingdom_award_id}: `Kingdom::EditAward` overwrites name, limits, title flag and class,
     * so this reads the row (bound), overlays only the sent keys and calls the domain once (P3-11). `$changes` keys:
     * name, reign_limit, month_limit, is_title, title_class.
     *
     * @param array<string,mixed> $changes
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function update_kingdom_award(int $kingdom_id, int $kingdom_award_id, array $changes, string $token): array
    {
        $current = $this->kingdom_award_list($kingdom_id, null, null, $kingdom_award_id)[0] ?? null;
        if ($current === null) {
            return $this->fail(-1, 'Award not found.');
        }
        $r = (new Kingdom())->EditAward([
            'Token' => $token,
            'KingdomId' => $kingdom_id,
            'KingdomAwardId' => $kingdom_award_id,
            'Name' => (string)($changes['name'] ?? $current['name']),
            'ReignLimit' => (int)($changes['reign_limit'] ?? $current['reign_limit']),
            'MonthLimit' => (int)($changes['month_limit'] ?? $current['month_limit']),
            'IsTitle' => (bool)($changes['is_title'] ?? $current['is_title']) ? 1 : 0,
            'TitleClass' => (int)($changes['title_class'] ?? $current['title_class']),
        ]);
        return $this->flat($r);
    }

    /**
     * PUT /kingdoms/{id}/park-titles: makes the kingdom's titles exactly `$titles` through the one domain call
     * (`Kingdom::SetKingdomParkTitles`, which blanks nothing here because every field is sent). An item with a
     * `park_title_id` edits that title (it must belong to this kingdom), an item without one adds a title, and a
     * current title that is not sent is removed unless a park holds it (409). Titles that did not change are not written.
     *
     * @param list<array{park_title_id?:int|null,title:string,class:int,minimum_attendance:int,minimum_cutoff:int,period:string,period_length:int}> $titles
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    public function replace_park_titles(int $kingdom_id, array $titles, string $token): array
    {
        $current = [];
        foreach ($this->park_title_rows($kingdom_id) as $row) {
            $current[(int)$row['parktitle_id']] = $row;
        }
        $sent = [];
        $actions = [];
        foreach ($titles as $i => $t) {
            $id = $t['park_title_id'] ?? null;
            $fields = [
                'Title' => (string)$t['title'], 'Class' => (int)$t['class'], 'MinimumAttendance' => (int)$t['minimum_attendance'],
                'MinimumCutoff' => (int)$t['minimum_cutoff'], 'Period' => (string)$t['period'], 'PeriodLength' => (int)$t['period_length'],
            ];
            if ($id === null) {
                $actions[] = ['Action' => CFG_ADD, 'ParkTitleId' => 0] + $fields;
                continue;
            }
            $id = (int)$id;
            if (!isset($current[$id])) {
                return $this->fail(4, 'park_titles[' . $i . '] is not a park title of this kingdom.');
            }
            if (isset($sent[$id])) {
                return $this->fail(4, 'park_titles repeats park title ' . $id . '.');
            }
            $sent[$id] = true;
            $row = $current[$id];
            $same = (string)$row['title'] === $fields['Title'] && (int)$row['class'] === $fields['Class']
                && (int)$row['minimumattendance'] === $fields['MinimumAttendance'] && (int)$row['minimumcutoff'] === $fields['MinimumCutoff']
                && (string)$row['period'] === $fields['Period'] && (int)$row['period_length'] === $fields['PeriodLength'];
            if (!$same) {
                $actions[] = ['Action' => CFG_EDIT, 'ParkTitleId' => $id] + $fields;
            }
        }
        foreach (array_keys($current) as $id) {
            if (!isset($sent[$id])) {
                if ($this->park_title_in_use($id)) {
                    return $this->fail(3, 'Park title ' . $id . ' is held by a park and cannot be removed.');
                }
                $actions[] = ['Action' => CFG_REMOVE, 'ParkTitleId' => $id];
            }
        }
        if ($actions === []) {
            return ['Status' => 0, 'Error' => '', 'Detail' => ''];
        }
        return $this->flat((new Kingdom())->SetKingdomParkTitles(['Token' => $token, 'KingdomId' => $kingdom_id, 'ParkTitles' => $actions]));
    }

    /** @return list<array<string,mixed>> the kingdom's park titles, raw columns */
    private function park_title_rows(int $kingdom_id): array
    {
        $this->db->Clear();
        $this->db->kid = $kingdom_id;
        $rs = $this->db->DataSet(
            'SELECT parktitle_id, title, class, minimumattendance, minimumcutoff, period, period_length FROM ' . DB_PREFIX
            . 'parktitle WHERE kingdom_id = :kid ORDER BY parktitle_id ASC LIMIT ' . (int)self::MAX_ROWS
        );
        return $this->rows($rs, 'park_title_rows');
    }

    private function park_title_in_use(int $parktitle_id): bool
    {
        $this->db->Clear();
        $this->db->pt = $parktitle_id;
        $rs = $this->db->DataSet('SELECT park_id FROM ' . DB_PREFIX . 'park WHERE parktitle_id = :pt LIMIT 1');
        return $this->rows($rs, 'park_title_in_use') !== [];
    }

    /** @return array{Status:int,Error:string,Detail:mixed} */
    private function fail(int $status, string $detail): array
    {
        return ['Status' => $status, 'Error' => '', 'Detail' => $detail];
    }

    /**
     * A domain answer in the standard flat shape. `SetKingdomParkTitles` nests a refusal (`Status` is itself a status
     * array) and the others return a plain flat status; both come out flat.
     *
     * @return array{Status:int,Error:string,Detail:mixed}
     */
    private function flat(mixed $r): array
    {
        if (!is_array($r) || !isset($r['Status'])) {
            return $this->fail(1, '');
        }
        $s = is_array($r['Status']) ? $r['Status'] : $r;
        return ['Status' => (int)($s['Status'] ?? 1), 'Error' => (string)($s['Error'] ?? ''), 'Detail' => $s['Detail'] ?? ''];
    }

    /** The effective-ladder SQL fragment (Award::sqlEffectiveIsLadder: literals and intval() ids only) for aliases ka and a. */
    private function ladder_sql(): string
    {
        // sql-gate: ok - Award::sqlEffectiveIsLadder() returns literals and intval() ids only
        return \Award::sqlEffectiveIsLadder('ka', 'a');
    }

    /** @return list<array<string,mixed>> */
    private function rows($rs, string $method): array
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataKingdoms::' . $method . ' failed: SQLSTATE ' . $err[1]);
        }
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = $rs->CurrentFieldSet();
        }
        return $rows;
    }
}
