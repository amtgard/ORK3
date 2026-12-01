<?php

/**
 * Report queries for API v2 (R-13, orkservice/Api/src/V2/Resources/Reports*Resource.php). New SQL for the aggregate
 * reports B lives here, never in the API layer: bound parameters or (int) casts only (gate 5), public methods have an
 * underscore in their name, the constructor does no I/O.
 */
class ApiDataReports extends Ork3
{
    /** Scope columns each heraldry type can be filtered by. */
    private const HERALDRY_SCOPES = ['player' => ['kingdom_id', 'park_id'], 'park' => ['kingdom_id', 'park_id'], 'kingdom' => ['kingdom_id'], 'unit' => [], 'event' => ['kingdom_id', 'park_id']];

    public function __construct()
    {
        parent::__construct();
    }

    /** Which scope columns a heraldry type can be filtered by. @return list<string> */
    public function heraldry_scopes(string $type): array
    {
        return self::HERALDRY_SCOPES[$type] ?? [];
    }

    /**
     * The heraldry report (replaces Report::HeraldryReport, which turns its Type into a table name, lists draft
     * events and runs one query per player). $type is one of player, park, kingdom, unit, event; $show is
     * `with` (has heraldry), `all` or `missing`. Players: not suspended. Parks: not retired. Events: published
     * only (P2-28). Ordered by name then id, at most $limit rows.
     *
     * @return list<array{id:int,name:string,has_heraldry:bool,heraldry_url:?string}>
     */
    public function heraldry_rows(string $type, string $show, int $kingdom_id, int $park_id, int $limit): array
    {
        if (!isset(self::HERALDRY_SCOPES[$type])) {
            throw new \InvalidArgumentException('heraldry type');
        }
        switch ($type) {
            case 'player':
                $cols = 'm.mundane_id AS id, m.persona AS name, m.has_heraldry AS has_heraldry';
                $from = DB_PREFIX . 'mundane m';
                $extra = 'm.suspended = 0';
                $order = 'm.persona, m.mundane_id';
                $kind = 'Player';
                break;
            case 'park':
                $cols = 'm.park_id AS id, m.name AS name, m.has_heraldry AS has_heraldry';
                $from = DB_PREFIX . 'park m';
                $extra = "m.active <> 'Retired'";
                $order = 'm.name, m.park_id';
                $kind = 'Park';
                break;
            case 'kingdom':
                $cols = 'm.kingdom_id AS id, m.name AS name, m.has_heraldry AS has_heraldry';
                $from = DB_PREFIX . 'kingdom m';
                $extra = '1 = 1';
                $order = 'm.name, m.kingdom_id';
                $kind = 'Kingdom';
                break;
            case 'unit':
                $cols = 'm.unit_id AS id, m.name AS name, m.has_heraldry AS has_heraldry';
                $from = DB_PREFIX . 'unit m';
                $extra = '1 = 1';
                $order = 'm.name, m.unit_id';
                $kind = 'Unit';
                break;
            default:
                $cols = 'm.event_id AS id, m.name AS name, m.has_heraldry AS has_heraldry';
                $from = DB_PREFIX . 'event m';
                $extra = "COALESCE(m.status, 'published') = 'published'";
                $order = 'm.name, m.event_id';
                $kind = 'Event';
                break;
        }
        $scopes = self::HERALDRY_SCOPES[$type];
        $limit = max(1, min(5000, $limit));
        $where = [$extra];
        $this->db->Clear();
        if ($show === 'with') {
            $where[] = 'm.has_heraldry = 1';
        } elseif ($show === 'missing') {
            $where[] = 'm.has_heraldry = 0';
        }
        if ($kingdom_id > 0 && in_array('kingdom_id', $scopes, true)) {
            $this->db->kid = $kingdom_id;
            $where[] = 'm.kingdom_id = :kid';
        }
        if ($park_id > 0 && in_array('park_id', $scopes, true)) {
            $this->db->pid = $park_id;
            $where[] = 'm.park_id = :pid';
        }
        $rs = $this->db->DataSet(
            'SELECT ' . $cols . ' FROM ' . $from . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY ' . $order . ' LIMIT ' . (int)$limit
        );
        $this->assertOk($rs, 'heraldry_rows');
        $rows = [];
        while ($rs && $rs->Next()) {
            $has = (int)$rs->has_heraldry === 1;
            $url = null;
            if ($has) {
                $u = Ork3::$Lib->heraldry->GetHeraldryUrl(['Type' => $kind, 'Id' => (int)$rs->id]);
                $url = is_array($u) && trim((string)($u['Url'] ?? '')) !== '' ? (string)$u['Url'] : null;
            }
            $rows[] = ['id' => (int)$rs->id, 'name' => (string)$rs->name, 'has_heraldry' => $has, 'heraldry_url' => $url];
        }

        return $rows;
    }

    /**
     * One keyset page of the Player Awards report (replaces Report::PlayerAwards, which is unbounded and builds its
     * SQL from the request). Award records of active players (and Legends) that are knighthoods, masterhoods,
     * ladder awards at or above $ladder_min, or titles, as chosen in $include (keys knights, masters, ladder,
     * titles), of one kingdom (and its counted principalities) or one park (the park wins), not revoked.
     * Ordered by award record id, $after being the last id of the previous page; fetches $limit + 1 rows.
     * A title is the kingdom's own flag (ka.is_title, authoritative since 2026-06-03), or the alias award's.
     *
     * @param array{knights:bool,masters:bool,ladder:bool,titles:bool} $include
     * @return array{items:list<array<string,mixed>>,next:?array{id:int}}
     */
    public function player_awards_page(int $kingdom_id, int $park_id, array $include, int $ladder_min, int $limit, ?int $after): array
    {
        $limit = max(1, min(200, $limit));
        $or = ['0 = 1'];
        // Resolved before any parameter is bound: the Kingdom lookup runs its own query on the shared connection and clears it.
        $list = $park_id <= 0 && $kingdom_id > 0 ? $this->family_id_list($kingdom_id) : '';
        $this->db->Clear();
        if (!empty($include['knights'])) {
            $or[] = "COALESCE(alias.peerage, a.peerage) = 'Knight'";
        }
        if (!empty($include['masters'])) {
            $or[] = "COALESCE(alias.peerage, a.peerage) = 'Master'";
        }
        if (!empty($include['ladder'])) {
            $this->db->lmin = $ladder_min;
            $or[] = '(COALESCE(alias.is_ladder, ' . $this->ladder_sql() . ') = 1 AND ma.rank >= :lmin)';
        }
        if (!empty($include['titles'])) {
            $or[] = 'COALESCE(alias.is_title, ka.is_title) = 1';
        }
        $where = ['(' . implode(' OR ', $or) . ')', '(m.active = 1 OR m.is_legend = 1)', '(ma.revoked = 0 OR ma.revoked IS NULL)'];
        if ($park_id > 0) {
            $this->db->pid = $park_id;
            $where[] = 'm.park_id = :pid';
        } elseif ($kingdom_id > 0) {
            $where[] = 'm.kingdom_id IN (' . $list . ')';
        }
        if ($after !== null) {
            $this->db->aft = $after;
            $where[] = 'ma.awards_id > :aft';
        }
        // sql-gate: ok - $list is a comma list of integers built by intval(); the ladder fragment is Award::sqlEffectiveIsLadder(), literals and intval ids only
        $sql = 'SELECT ma.awards_id, ma.date, ma.rank, m.mundane_id, m.persona, m.suspended, m.is_legend,'
            . ' p.park_id, p.name AS park_name, k.kingdom_id, k.name AS kingdom_name,'
            . ' COALESCE(alias.peerage, a.peerage) AS peerage,'
            . " COALESCE(NULLIF(ma.custom_name, ''), ka.name, alias.name, a.name) AS award_name,"
            . ' bwm.mundane_id AS by_whom_id, bwm.persona AS by_whom_persona'
            . ' FROM ' . DB_PREFIX . 'awards ma'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdomaward ka ON ka.kingdomaward_id = ma.kingdomaward_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'award a ON a.award_id = ka.award_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'award alias ON alias.award_id = ma.alias_award_id'
            . ' JOIN ' . DB_PREFIX . 'mundane m ON m.mundane_id = ma.mundane_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'mundane bwm ON bwm.mundane_id = ma.by_whom_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'park p ON p.park_id = m.park_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = m.kingdom_id'
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY ma.awards_id LIMIT ' . (int)($limit + 1);
        $rs = $this->db->DataSet($sql);
        $this->assertOk($rs, 'player_awards_page');
        $items = [];
        while ($rs && $rs->Next()) {
            $items[] = [
                'awards_id' => (int)$rs->awards_id, 'date' => (string)$rs->date, 'rank' => (int)$rs->rank,
                'player_id' => (int)$rs->mundane_id, 'persona' => (string)$rs->persona,
                'suspended' => (int)$rs->suspended === 1, 'is_legend' => (int)$rs->is_legend === 1,
                'park_id' => (int)$rs->park_id, 'park_name' => $rs->park_name === null ? null : (string)$rs->park_name,
                'kingdom_id' => (int)$rs->kingdom_id, 'kingdom_name' => $rs->kingdom_name === null ? null : (string)$rs->kingdom_name,
                'peerage' => $rs->peerage === null ? null : (string)$rs->peerage, 'award_name' => (string)$rs->award_name,
                'entered_by_id' => (int)$rs->by_whom_id, 'entered_by' => $rs->by_whom_persona === null ? null : (string)$rs->by_whom_persona,
            ];
        }
        $next = null;
        if (count($items) > $limit) {
            $items = array_slice($items, 0, $limit);
            $next = ['id' => (int)$items[$limit - 1]['awards_id']];
        }

        return ['items' => $items, 'next' => $next];
    }

    /**
     * Tournaments for the Tournaments report (replaces Report::TournamentReport, whose filters mix AND and OR
     * without grouping, read some filters from the wrong request key and listed the names of draft events).
     * Each given filter narrows: the kingdom or park of the tournament or of its event, the event, or one
     * occurrence. A tournament of a draft event (P2-28) is listed without its event. Newest first, at most $limit.
     *
     * @return list<array<string,mixed>>
     */
    public function tournament_rows(int $kingdom_id, int $park_id, int $event_id, int $occurrence_id, int $limit): array
    {
        $limit = max(1, min(200, $limit));
        $where = ['1 = 1'];
        $this->db->Clear();
        if ($kingdom_id > 0) {
            $this->db->kid = $kingdom_id;
            $this->db->kid2 = $kingdom_id;
            $where[] = '(t.kingdom_id = :kid OR e.kingdom_id = :kid2)';
        }
        if ($park_id > 0) {
            $this->db->pid = $park_id;
            $this->db->pid2 = $park_id;
            $where[] = '(t.park_id = :pid OR e.park_id = :pid2)';
        }
        if ($event_id > 0) {
            $this->db->eid = $event_id;
            $where[] = 'e.event_id = :eid';
        }
        if ($occurrence_id > 0) {
            $this->db->oid = $occurrence_id;
            $where[] = 'd.event_calendardetail_id = :oid';
        }
        $rs = $this->db->DataSet(
            'SELECT t.tournament_id, t.name, t.description, t.url, t.date_time, t.kingdom_id, k.name AS kingdom_name,'
            . ' t.park_id, pk.name AS park_name, t.event_calendardetail_id AS occurrence_id,'
            . " CASE WHEN COALESCE(e.status, 'published') = 'published' THEN e.name ELSE NULL END AS event_name"
            . ' FROM ' . DB_PREFIX . 'tournament t'
            . ' LEFT JOIN ' . DB_PREFIX . 'event_calendardetail d ON d.event_calendardetail_id = t.event_calendardetail_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'event e ON e.event_id = d.event_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'kingdom k ON k.kingdom_id = t.kingdom_id'
            . ' LEFT JOIN ' . DB_PREFIX . 'park pk ON pk.park_id = t.park_id'
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY t.date_time DESC, t.tournament_id DESC LIMIT ' . (int)$limit
        );
        $this->assertOk($rs, 'tournament_rows');
        $rows = [];
        while ($rs && $rs->Next()) {
            $rows[] = [
                'tournament_id' => (int)$rs->tournament_id, 'name' => (string)$rs->name, 'description' => (string)$rs->description,
                'url' => (string)$rs->url, 'date_time' => (string)$rs->date_time,
                'kingdom_id' => (int)$rs->kingdom_id, 'kingdom_name' => $rs->kingdom_name === null ? null : (string)$rs->kingdom_name,
                'park_id' => (int)$rs->park_id, 'park_name' => $rs->park_name === null ? null : (string)$rs->park_name,
                'occurrence_id' => (int)$rs->occurrence_id, 'event_name' => $rs->event_name === null ? null : (string)$rs->event_name,
            ];
        }

        return $rows;
    }

    /** The effective-ladder SQL fragment (Award::sqlEffectiveIsLadder: literals and intval() ids only) for aliases ka and a. */
    private function ladder_sql(): string
    {
        // sql-gate: ok - Award::sqlEffectiveIsLadder() returns literals and intval() ids only
        return Award::sqlEffectiveIsLadder('ka', 'a');
    }

    /** Comma list of the kingdom's counted family ids (the kingdom and the principalities that count), integers only. */
    private function family_id_list(int $kingdom_id): string
    {
        $kids = array_values(array_unique(array_filter(array_map('intval', Ork3::$Lib->kingdom->GetStatsKingdomIds($kingdom_id)), static fn (int $i): bool => $i > 0)));
        // sql-gate: ok - a comma list of integers built by intval() on the line above
        return implode(',', $kids === [] ? [0] : $kids);
    }

    /** A failed query never returns false (db->query() contract): read the SQLSTATE and throw. */
    private function assertOk($rs, string $what): void
    {
        $err = is_object($rs) && isset($rs->__ERROR[0]) ? $rs->__ERROR[0] : null;
        if (is_array($err) && ($err[1] ?? '00000') !== '00000') {
            throw new \RuntimeException('ApiDataReports::' . $what . ' failed: SQLSTATE ' . $err[1]);
        }
    }
}
